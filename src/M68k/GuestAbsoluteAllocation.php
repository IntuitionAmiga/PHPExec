<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal AllocAbs' free-chunk scan and local updates to a MemHeader. */
final class GuestAbsoluteAllocation
{
    public const int CALL_PC = 0xDA0;
    public const int PERMIT_PC = 0xDA6;
    private const int SAVE_REGISTERS = 0xDA8;
    private const int BEGIN_CHECK = 0xDAC;
    private const int READ_FREE = 0xDAE;
    private const int CHECK_FREE = 0xDB2;
    private const int READ_LINK = 0xDB4;
    private const int CHECK_LINK = 0xDB6;
    private const int READ_CHUNK_SIZE = 0xDB8;
    private const int CHECK_CHUNK = 0xDBC;
    private const int UPDATE_FREE = 0xDBE;
    private const int CHECK_TAIL = 0xDC2;
    private const int READ_NEXT = 0xDC4;
    private const int CHECK_HEAD = 0xDC6;
    private const int COPY_NEXT = 0xDC8;
    private const int LINK_NEW_TAIL = 0xDCA;
    private const int WRITE_TAIL_SIZE = 0xDCC;
    private const int CHECK_HEAD_AFTER_SPLIT = 0xDD0;
    private const int REPLACE_CHUNK = 0xDD2;
    private const int SET_RESULT = 0xDD4;
    private const int WRITE_HEAD_SIZE = 0xDD6;
    private const int SET_RESULT_AFTER_SPLIT = 0xDDA;
    public const int CLAIM_SYSTEM_PC = 0xDDE;
    public const int RESTORE_PC = 0xDE0;
    private const int INTERNAL_FRAME_SIZE = 24;

    /** @var array<int, int> Unrounded reservation sizes keyed by the caller's return slot. */
    private array $requestLengths = [];

    public function __construct(private readonly Memory $memory) {}

    public function rememberLength(int $returnSlot, int $length): void
    {
        $this->requestLengths[$returnSlot] = $length;
    }

    public function reservationLength(int $stack, int $span): int
    {
        // AddMemList can take ownership of the original request. A handler can change the live span.
        $length = $this->requestLengths[($stack + self::INTERNAL_FRAME_SIZE) & 0xFFFFFFFF] ?? $span;

        return (($length + 7) & 0xFFFFFFF8) === $span ? $length : $span;
    }

    public function forgetLength(int $returnSlot): void
    {
        unset($this->requestLengths[$returnSlot]);
    }

    public static function install(Memory $memory): void
    {
        // Execute accesses individually so an exception can resume with the live scan or split registers.
        $operations = [
            self::CALL_PC => [0x4EB9, 0, self::SAVE_REGISTERS, 0x4E75],
            self::SAVE_REGISTERS => [0x48E7, 0x3830],
            self::READ_FREE => [0xB0A8, GuestMemoryHeader::FREE],
            self::READ_LINK => [0x2612],
            self::READ_CHUNK_SIZE => [0x2829, GuestMemoryHeader::CHUNK_BYTES],
            self::UPDATE_FREE => [0x91A8, GuestMemoryHeader::FREE],
            self::READ_NEXT => [0x2051],
            self::COPY_NEXT => [0x2091],
            self::LINK_NEW_TAIL => [0x2288],
            self::WRITE_TAIL_SIZE => [0x2144, GuestMemoryHeader::CHUNK_BYTES],
            self::REPLACE_CHUNK => [0x2488],
            self::WRITE_HEAD_SIZE => [0x2343, GuestMemoryHeader::CHUNK_BYTES],
            self::RESTORE_PC => [0x4CDF, 0x0C1C, 0x4E75],
        ];
        foreach ($operations as $address => $words) {
            $memory->write($address, pack('n*', ...$words));
        }
    }

    public static function contains(int $pc): bool
    {
        return $pc === self::CALL_PC
            || ($pc >= self::SAVE_REGISTERS && $pc < self::CLAIM_SYSTEM_PC)
            || ($pc >= self::RESTORE_PC && $pc < self::RESTORE_PC + 6);
    }

    /** @param array<string, int> $registers */
    public function resume(int $pc, array &$registers): void
    {
        match ($pc) {
            self::BEGIN_CHECK => $this->beginCheck($registers),
            self::CHECK_FREE => $this->checkCapacity($registers),
            self::CHECK_LINK => $this->checkLink($registers),
            self::CHECK_CHUNK => $this->checkChunk($registers),
            self::CHECK_TAIL => $this->splitTail($registers),
            self::CHECK_HEAD, self::CHECK_HEAD_AFTER_SPLIT => $this->splitHead($registers),
            self::SET_RESULT, self::SET_RESULT_AFTER_SPLIT => self::finish($registers, $registers['a3'] ?? 0),
            default => null,
        };
    }

    /** @param array<string, int> $registers */
    public static function finish(array &$registers, int $address): void
    {
        $registers['d0'] = $address;
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | self::testFlags($address);
        $registers['pc'] = self::RESTORE_PC;
    }

    /** @param array<string, int> $registers */
    private function beginCheck(array &$registers): void
    {
        $registers['d0'] = $size = $registers['d1'] ?? 0;
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | self::testFlags($size);
        $registers['pc'] = self::READ_FREE;
    }

    /** @param array<string, int> $registers */
    private function checkCapacity(array &$registers): void
    {
        if ((($registers['ccr'] ?? 0) & 5) === 0) {
            self::finish($registers, 0);

            return;
        }
        $registers['a3'] = $requested = $registers['a1'] ?? 0;
        $registers['d2'] = self::add($registers, $requested, $registers['d0'] ?? 0);
        $registers['a2'] = (($registers['a0'] ?? 0) + GuestMemoryHeader::FIRST_CHUNK) & 0xFFFFFFFF;
        $registers['pc'] = self::READ_LINK;
    }

    /** @param array<string, int> $registers */
    private function checkLink(array &$registers): void
    {
        if ((($registers['ccr'] ?? 0) & 4) !== 0) {
            self::finish($registers, 0);

            return;
        }
        $registers['a1'] = $registers['d3'] ?? 0;
        $registers['pc'] = self::READ_CHUNK_SIZE;
    }

    /** @param array<string, int> $registers */
    private function checkChunk(array &$registers): void
    {
        $start = $registers['d3'] ?? 0;
        $end = self::add($registers, $start, $registers['d4'] ?? 0);
        $registers['d4'] = $end;
        $wantedEnd = $registers['d2'] ?? 0;
        self::subtract($registers, $end, $wantedEnd);
        if ($end < $wantedEnd) {
            $registers['a2'] = $registers['a1'] ?? 0;
            $registers['pc'] = self::READ_LINK;

            return;
        }
        $wantedStart = $registers['a3'] ?? 0;
        self::subtract($registers, $start, $wantedStart);
        if ($start > $wantedStart) {
            self::finish($registers, 0);

            return;
        }
        if ($this->memory->isSystemHeader($registers['a0'] ?? 0)) {
            $registers['pc'] = self::CLAIM_SYSTEM_PC;

            return;
        }
        $this->writeSelectedChunk($registers);
    }

    /** @param array<string, int> $registers */
    public function writeSelectedChunk(array &$registers): void
    {
        $registers['pc'] = self::UPDATE_FREE;
    }

    /** @param array<string, int> $registers */
    private function splitTail(array &$registers): void
    {
        $wanted = $registers['a3'] ?? 0;
        $registers['d4'] = $bytes = self::subtract($registers, $registers['d4'] ?? 0, $registers['d2'] ?? 0, extend: true);
        if ($bytes === 0) {
            $registers['pc'] = self::READ_NEXT;

            return;
        }
        $registers['a0'] = ($wanted + ($registers['d0'] ?? 0)) & 0xFFFFFFFF;
        $registers['pc'] = self::COPY_NEXT;
    }

    /** @param array<string, int> $registers */
    private function splitHead(array &$registers): void
    {
        $start = $registers['d3'] ?? 0;
        $requested = $registers['a3'] ?? 0;
        $distance = self::subtract($registers, $start, $requested);
        if ($distance === 0) {
            $registers['pc'] = self::REPLACE_CHUNK;

            return;
        }
        $registers['d3'] = self::subtract($registers, 0, $distance, extend: true);
        $registers['pc'] = self::WRITE_HEAD_SIZE;
    }

    /** @param array<string, int> $registers */
    private static function add(array &$registers, int $value, int $operand): int
    {
        $sum = $value + $operand;
        $result = $sum & 0xFFFFFFFF;
        $overflow = (~($value ^ $operand) & ($value ^ $result) & 0x80000000) !== 0;
        $registers['ccr'] = self::testFlags($result) | ($sum > 0xFFFFFFFF ? 0x11 : 0) | ($overflow ? 2 : 0);

        return $result;
    }

    /** @param array<string, int> $registers */
    private static function subtract(array &$registers, int $value, int $operand, bool $extend = false): int
    {
        $difference = ($value - $operand) & 0xFFFFFFFF;
        $overflow = (($value ^ $operand) & ($value ^ $difference) & 0x80000000) !== 0;
        $keepExtend = $extend ? ($value < $operand ? 0x10 : 0) : (($registers['ccr'] ?? 0) & 0x10);
        $registers['ccr'] = $keepExtend | self::testFlags($difference) | ($value < $operand ? 1 : 0) | ($overflow ? 2 : 0);

        return $difference;
    }

    private static function testFlags(int $value): int
    {
        return $value === 0 ? 4 : (($value & 0x80000000) !== 0 ? 8 : 0);
    }
}

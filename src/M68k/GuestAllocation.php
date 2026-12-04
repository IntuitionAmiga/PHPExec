<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Allocate's resumable first-fit scan and chunk split. */
final class GuestAllocation
{
    public const int ENTRY_PC = 0xE60;
    private const int CHECK_FREE = 0xE64;
    public const int INTERNAL_ENTRY_PC = 0xE66;
    private const int ROUND_SIZE = 0xE68;
    private const int READ_FIRST = 0xE6A;
    private const int CHECK_FIRST = 0xE6C;
    private const int COMPARE_FIRST = 0xE6E;
    private const int SELECT_FIRST = 0xE72;
    private const int READ_SECOND = 0xE74;
    private const int CHECK_SECOND = 0xE76;
    private const int COMPARE_SECOND = 0xE78;
    private const int SELECT_SECOND = 0xE7C;
    private const int SAVE_A3 = 0xE7E;
    private const int SELECT_TAIL = 0xE80;
    private const int LINK_TAIL = 0xE82;
    private const int COPY_LINK = 0xE84;
    private const int READ_SIZE = 0xE86;
    private const int CALCULATE_REMAINDER = 0xE8A;
    private const int WRITE_SIZE = 0xE8C;
    private const int SUBTRACT_FREE = 0xE8E;
    private const int RESTORE_A3 = 0xE92;
    private const int RESULT = 0xE94;
    private const int RESTORE_A2 = 0xE96;
    private const int RETURN_PC = 0xE98;
    private const int UNLINK_EXACT = 0xE9A;
    private const int SUBTRACT_EXACT = 0xE9C;
    private const int RESTORE_EXACT = 0xEA0;
    private const int RESULT_EXACT = 0xEA2;
    private const int RETURN_EXACT = 0xEA4;
    private const int RESTORE_FAILURE = 0xEA6;
    private const int FAIL = 0xEA8;
    private const int RETURN_FAILURE = 0xEAA;
    public const int CLAIM_SYSTEM_PC = 0xEAC;

    /** @var array<int, int> Original lengths keyed by the caller return slot. */
    private array $lengths = [];

    public function __construct(private readonly Memory $memory) {}

    public static function install(Memory $memory): void
    {
        $operations = [
            self::ENTRY_PC => [0xB0A8, GuestMemoryHeader::FREE],
            self::INTERNAL_ENTRY_PC => [0x2F0A],
            self::READ_FIRST => [0x2252],
            self::COMPARE_FIRST => [0xB0A9, GuestMemoryHeader::CHUNK_BYTES],
            self::READ_SECOND => [0x2451],
            self::COMPARE_SECOND => [0xB0AA, GuestMemoryHeader::CHUNK_BYTES],
            self::SAVE_A3 => [0x2F0B],
            self::LINK_TAIL => [0x248B],
            self::COPY_LINK => [0x26D1],
            self::READ_SIZE => [0x2229, GuestMemoryHeader::CHUNK_BYTES],
            self::CALCULATE_REMAINDER => [0x9280],
            self::WRITE_SIZE => [0x2681],
            self::SUBTRACT_FREE => [0x91A8, GuestMemoryHeader::FREE],
            self::RESTORE_A3 => [0x265F],
            self::RESTORE_A2 => [0x245F, 0x4E75],
            self::UNLINK_EXACT => [0x2491],
            self::SUBTRACT_EXACT => [0x91A8, GuestMemoryHeader::FREE],
            self::RESTORE_EXACT => [0x245F],
            self::RETURN_EXACT => [0x4E75],
            self::RESTORE_FAILURE => [0x245F],
            self::RETURN_FAILURE => [0x4E75],
        ];
        foreach ($operations as $address => $words) {
            $memory->write($address, pack('n*', ...$words));
        }
    }

    public static function contains(int $pc): bool
    {
        return $pc >= self::ENTRY_PC && $pc < self::CLAIM_SYSTEM_PC;
    }

    /** @param array<string, int> $registers */
    public function start(array &$registers): void
    {
        $registers['pc'] = self::ENTRY_PC;
    }

    public function originalLength(int $stack, int $span): int
    {
        $length = $this->lengths[($stack + 4) & 0xFFFFFFFF] ?? $span;

        return (($length + 7) & 0xFFFFFFF8) === $span ? $length : $span;
    }

    /** @param array<string, int> $registers */
    public function resume(int $pc, array &$registers): void
    {
        switch ($pc) {
            case self::CHECK_FREE:
                if ((($registers['ccr'] ?? 0) & 5) === 0) {
                    $this->fail($registers, self::RETURN_FAILURE);
                    break;
                }
                $length = $registers['d0'] ?? 0;
                self::moveFlags($registers, $length);
                $registers['pc'] = $length === 0 ? self::RETURN_FAILURE : self::INTERNAL_ENTRY_PC;
                break;
            case self::ROUND_SIZE:
                $length = $registers['d0'] ?? 0;
                $returnSlot = (($registers['a7'] ?? 0) + 4) & 0xFFFFFFFF;
                $this->lengths[$returnSlot] = $length;
                $sum = $length + 7;
                $registers['d0'] = $span = $sum & 0xFFFFFFF8;
                $registers['ccr'] = $sum > 0xFFFFFFFF ? 0x10 : 0;
                self::moveFlags($registers, $span & 0xFFFF, 0x8000);
                $registers['a2'] = (($registers['a0'] ?? 0) + GuestMemoryHeader::FIRST_CHUNK) & 0xFFFFFFFF;
                $registers['pc'] = self::READ_FIRST;
                break;
            case self::CHECK_FIRST:
            case self::CHECK_SECOND:
                $cursor = $registers[$pc === self::CHECK_FIRST ? 'a1' : 'a2'] ?? 0;
                $registers['d1'] = $cursor;
                self::moveFlags($registers, $cursor);
                $registers['pc'] = $cursor === 0 ? self::RESTORE_FAILURE
                    : ($pc === self::CHECK_FIRST ? self::COMPARE_FIRST : self::COMPARE_SECOND);
                break;
            case self::SELECT_FIRST:
            case self::SELECT_SECOND:
                $flags = $registers['ccr'] ?? 0;
                if (($flags & 5) === 0) {
                    $registers['pc'] = $pc === self::SELECT_FIRST ? self::READ_SECOND : self::READ_FIRST;
                    break;
                }
                if ($pc === self::SELECT_SECOND) {
                    [$registers['a1'], $registers['a2']] = [$registers['a2'] ?? 0, $registers['a1'] ?? 0];
                }
                if ($this->memory->isSystemHeader($registers['a0'] ?? 0)) {
                    $registers['pc'] = self::CLAIM_SYSTEM_PC;
                } else {
                    $this->writeSelectedChunk($registers);
                }
                break;
            case self::SELECT_TAIL:
                $registers['a3'] = (($registers['a1'] ?? 0) + ($registers['d0'] ?? 0)) & 0xFFFFFFFF;
                $registers['pc'] = self::LINK_TAIL;
                break;
            case self::RESULT:
                $this->finish($registers);
                break;
            case self::RESULT_EXACT:
                $this->finish($registers, self::RETURN_EXACT);
                break;
            case self::FAIL:
                $this->fail($registers, self::RETURN_FAILURE);
                break;
            case self::RETURN_PC:
            case self::RETURN_EXACT:
            case self::RETURN_FAILURE:
                unset($this->lengths[$registers['a7'] ?? 0]);
                break;
        }
    }

    /** @param array<string, int> $registers */
    public function writeSelectedChunk(array &$registers): void
    {
        $registers['pc'] = (($registers['ccr'] ?? 0) & 4) !== 0 ? self::UNLINK_EXACT : self::SAVE_A3;
    }

    /** @param array<string, int> $registers */
    private function finish(array &$registers, int $return = self::RESTORE_A2): void
    {
        $registers['d0'] = $registers['a1'] ?? 0;
        self::moveFlags($registers, $registers['d0']);
        $registers['pc'] = $return;
    }

    /** @param array<string, int> $registers */
    public function fail(array &$registers, int $return = self::RESTORE_A2): void
    {
        $registers['d0'] = 0;
        self::moveFlags($registers, 0);
        $registers['pc'] = $return;
    }

    /** @param array<string, int> $registers */
    private static function moveFlags(array &$registers, int $value, int $sign = 0x80000000): void
    {
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | ($value === 0 ? 4 : (($value & $sign) !== 0 ? 8 : 0));
    }
}

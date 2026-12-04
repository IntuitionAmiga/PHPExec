<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Deallocate's resumable free-list walk and chunk updates. */
final class GuestDeallocation
{
    public const int ENTRY_PC = 0xE00;
    private const int SAVE_REGISTERS = 0xE02;
    private const int ROUND_RANGE = 0xE06;
    private const int READ_FIRST = 0xE08;
    private const int CHECK_FIRST = 0xE0A;
    private const int READ_LINK = 0xE0C;
    private const int CHECK_LINK = 0xE0E;
    private const int READ_PREDECESSOR_SIZE = 0xE10;
    private const int CHECK_PREDECESSOR = 0xE14;
    private const int COPY_LINK = 0xE16;
    private const int LINK_NEW_CHUNK = 0xE18;
    private const int WRITE_SIZE = 0xE1A;
    private const int START_TAIL_CHECK = 0xE1E;
    private const int GROW_PREDECESSOR = 0xE20;
    private const int USE_PREDECESSOR = 0xE24;
    private const int TEST_TAIL = 0xE26;
    private const int CHECK_TAIL = 0xE28;
    private const int READ_NEW_SIZE = 0xE2A;
    private const int CALCULATE_NEW_END = 0xE2E;
    private const int COMPARE_SUCCESSOR = 0xE30;
    private const int CHECK_SUCCESSOR = 0xE32;
    private const int LOAD_SUCCESSOR = 0xE34;
    private const int COPY_SUCCESSOR_LINK = 0xE36;
    private const int READ_SUCCESSOR_SIZE = 0xE38;
    private const int ADD_SUCCESSOR_SIZE = 0xE3C;
    private const int ADD_FREE_BYTES = 0xE40;
    public const int RESTORE_PC = 0xE44;
    public const int RETURN_PC = 0xE48;
    private const int RESTORE_BEFORE_REPEATED_FREE = 0xE4A;
    public const int REPEATED_ALERT_PC = 0xE4E;
    public const int CORRUPT_ALERT_PC = 0xE50;
    public const int SYSTEM_INSERT_PC = 0xE54;
    public const int SYSTEM_JOIN_PC = 0xE58;
    public const int SYSTEM_FINISH_PC = 0xE5A;
    public const int SAVED_BYTES = 8;

    /** @var array<int, array<int, int>> Original RAM words before a possible successor overlap. */
    private array $modified = [];

    /** @var array<int, array{int, int}> System releases awaiting a guest-visible merge. */
    private array $pendingSystemRanges = [];

    public function __construct(private readonly Memory $memory) {}

    public static function install(Memory $memory): void
    {
        // Each transfer makes its own progress and can raise a guest bus error independently.
        $operations = [
            self::SAVE_REGISTERS => [0x48E7, 0x1020],
            self::READ_FIRST => [0x2612],
            self::READ_LINK => [0x2612],
            self::READ_PREDECESSOR_SIZE => [0x262A, GuestMemoryHeader::CHUNK_BYTES],
            self::COPY_LINK => [0x2292],
            self::LINK_NEW_CHUNK => [0x2489],
            self::WRITE_SIZE => [0x2340, GuestMemoryHeader::CHUNK_BYTES],
            self::GROW_PREDECESSOR => [0xD1AA, GuestMemoryHeader::CHUNK_BYTES],
            self::TEST_TAIL => [0x4A91],
            self::READ_NEW_SIZE => [0x2629, GuestMemoryHeader::CHUNK_BYTES],
            self::COMPARE_SUCCESSOR => [0xB691],
            self::LOAD_SUCCESSOR => [0x2451],
            self::COPY_SUCCESSOR_LINK => [0x2292],
            self::READ_SUCCESSOR_SIZE => [0x262A, GuestMemoryHeader::CHUNK_BYTES],
            self::ADD_SUCCESSOR_SIZE => [0xD7A9, GuestMemoryHeader::CHUNK_BYTES],
            self::ADD_FREE_BYTES => [0xD1A8, GuestMemoryHeader::FREE],
            self::RESTORE_PC => [0x4CDF, 0x0408, 0x4E75],
            self::RESTORE_BEFORE_REPEATED_FREE => [0x4CDF, 0x0408],
        ];
        foreach ($operations as $address => $words) {
            $memory->write($address, pack('n*', ...$words));
        }
    }

    public static function contains(int $pc): bool
    {
        return $pc >= self::ENTRY_PC && $pc < self::REPEATED_ALERT_PC;
    }

    /** @param array<string, int> $registers */
    public function resume(int $pc, array &$registers): void
    {
        match ($pc) {
            self::ENTRY_PC => $this->start($registers),
            self::ROUND_RANGE => $this->roundRange($registers),
            self::CHECK_FIRST => $this->checkFirst($registers),
            self::CHECK_LINK => $this->checkLink($registers),
            self::CHECK_PREDECESSOR => $this->checkPredecessor($registers),
            self::COPY_LINK => $this->rememberWord($registers, $registers['a1'] ?? 0),
            self::LINK_NEW_CHUNK => $this->rememberWord($registers, $registers['a2'] ?? 0),
            self::WRITE_SIZE => $this->rememberWord($registers, ($registers['a1'] ?? 0) + GuestMemoryHeader::CHUNK_BYTES),
            self::GROW_PREDECESSOR => $this->rememberWord($registers, ($registers['a2'] ?? 0) + GuestMemoryHeader::CHUNK_BYTES),
            self::START_TAIL_CHECK => $registers['pc'] = self::TEST_TAIL,
            self::USE_PREDECESSOR => $this->usePredecessor($registers),
            self::CHECK_TAIL => $this->checkTail($registers),
            self::CALCULATE_NEW_END => $this->calculateNewEnd($registers),
            self::CHECK_SUCCESSOR => $this->checkSuccessor($registers),
            self::COPY_SUCCESSOR_LINK => $this->rememberMergeWord($registers, $registers['a1'] ?? 0),
            self::ADD_SUCCESSOR_SIZE => $this->rememberMergeWord($registers, ($registers['a1'] ?? 0) + GuestMemoryHeader::CHUNK_BYTES),
            self::ADD_FREE_BYTES => $this->rememberMergeWord($registers, ($registers['a0'] ?? 0) + GuestMemoryHeader::FREE),
            self::RESTORE_PC => $this->finishRange($registers),
            default => null,
        };
    }

    /** @param array<string, int> $registers */
    public function start(array &$registers): void
    {
        $length = $registers['d0'] ?? 0;
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | self::testFlags($length);
        $registers['pc'] = $length === 0 ? self::RETURN_PC : self::SAVE_REGISTERS;
    }

    /** @param array<string, int> $registers */
    private function roundRange(array &$registers): void
    {
        $stack = $registers['a7'] ?? 0;
        unset($this->modified[$stack], $this->pendingSystemRanges[$stack]);
        $address = $registers['a1'] ?? 0;
        $offset = $address & 7;
        $length = (($registers['d0'] ?? 0) + $offset) & 0xFFFFFFFF;
        $biased = $length + 7;
        $registers['a1'] = $address & 0xFFFFFFF8;
        $registers['d1'] = $offset;
        $registers['d3'] = 0xFFFFFFF8;
        $registers['d0'] = $size = $biased & 0xFFFFFFF8;
        $registers['ccr'] = ($biased > 0xFFFFFFFF ? 0x10 : 0) | self::testFlags($size);
        $registers['a2'] = (($registers['a0'] ?? 0) + GuestMemoryHeader::FIRST_CHUNK) & 0xFFFFFFFF;
        $registers['pc'] = $size === 0 ? self::RESTORE_PC : self::READ_FIRST;
    }

    /** @param array<string, int> $registers */
    private function checkFirst(array &$registers): void
    {
        if ((($registers['ccr'] ?? 0) & 4) !== 0) {
            $this->planChange($registers, join: false);

            return;
        }
        $this->checkLink($registers);
    }

    /** @param array<string, int> $registers */
    private function checkLink(array &$registers): void
    {
        $chunk = $registers['d3'] ?? 0;
        $address = $registers['a1'] ?? 0;
        if ((($registers['ccr'] ?? 0) & 4) === 0) {
            self::compare($registers, $address, $chunk);
            if ($chunk === $address) {
                $registers['pc'] = self::RESTORE_BEFORE_REPEATED_FREE;

                return;
            }
            if ($chunk < $address) {
                $registers['a2'] = $chunk;
                $registers['pc'] = self::READ_LINK;

                return;
            }
        }
        $head = self::add($registers, $registers['a0'] ?? 0, GuestMemoryHeader::FIRST_CHUNK);
        $registers['d1'] = $head;
        $previous = $registers['a2'] ?? 0;
        self::compare($registers, $head, $previous);
        if ($head === $previous) {
            $this->planChange($registers, join: false);

            return;
        }
        $registers['pc'] = self::READ_PREDECESSOR_SIZE;
    }

    /** @param array<string, int> $registers */
    private function checkPredecessor(array &$registers): void
    {
        $previousEnd = self::add($registers, $registers['a2'] ?? 0, $registers['d3'] ?? 0);
        $registers['d3'] = $previousEnd;
        $address = $registers['a1'] ?? 0;
        self::compare($registers, $previousEnd, $address);
        if ($previousEnd > $address) {
            $registers['pc'] = self::CORRUPT_ALERT_PC;

            return;
        }
        $this->planChange($registers, $previousEnd === $address);
    }

    /** @param array<string, int> $registers */
    private function planChange(array &$registers, bool $join): void
    {
        if ($this->memory->isSystemHeader($registers['a0'] ?? 0)) {
            $registers['pc'] = $join ? self::SYSTEM_JOIN_PC : self::SYSTEM_INSERT_PC;

            return;
        }
        self::updateChunks($registers, $join);
    }

    /** @param array<string, int> $registers */
    private static function updateChunks(array &$registers, bool $join): void
    {
        $registers['pc'] = $join ? self::GROW_PREDECESSOR : self::COPY_LINK;
    }

    /** @param array<string, int> $registers */
    public function stageSystemRange(array &$registers, int $address, int $size, bool $join): void
    {
        $this->pendingSystemRanges[$registers['a7'] ?? 0] = [$address, $size];
        self::updateChunks($registers, $join);
    }

    /** @return array{int, int}|null */
    public function takeSystemRange(int $stack): ?array
    {
        $range = $this->pendingSystemRanges[$stack] ?? null;
        unset($this->pendingSystemRanges[$stack]);

        return $range;
    }

    /** @param array<string, int> $registers */
    private function usePredecessor(array &$registers): void
    {
        $registers['a1'] = $registers['a2'] ?? 0;
        $registers['pc'] = self::TEST_TAIL;
    }

    /** @param array<string, int> $registers */
    private function checkTail(array &$registers): void
    {
        if ((($registers['ccr'] ?? 0) & 4) === 0) {
            $registers['pc'] = self::READ_NEW_SIZE;

            return;
        }
        $registers['pc'] = self::ADD_FREE_BYTES;
    }

    /** @param array<string, int> $registers */
    private function calculateNewEnd(array &$registers): void
    {
        $registers['d3'] = self::add($registers, $registers['a1'] ?? 0, $registers['d3'] ?? 0);
        $registers['pc'] = self::COMPARE_SUCCESSOR;
    }

    /** @param array<string, int> $registers */
    private function checkSuccessor(array &$registers): void
    {
        $flags = $registers['ccr'] ?? 0;
        if (($flags & 5) === 0) {
            $registers['pc'] = self::CORRUPT_ALERT_PC;

            return;
        }
        $stack = $registers['a7'] ?? 0;
        if (!isset($this->pendingSystemRanges[$stack])) {
            unset($this->modified[$stack]);
        }
        $registers['pc'] = ($flags & 4) !== 0 ? self::LOAD_SUCCESSOR : self::ADD_FREE_BYTES;
    }

    /** @param array<string, int> $registers */
    private function finishRange(array &$registers): void
    {
        $stack = $registers['a7'] ?? 0;
        if (isset($this->pendingSystemRanges[$stack])) {
            $registers['pc'] = self::SYSTEM_FINISH_PC;

            return;
        }
        unset($this->modified[$stack]);
    }

    /** @param array<string, int> $registers */
    private function rememberMergeWord(array $registers, int $address): void
    {
        if (isset($this->pendingSystemRanges[$registers['a7'] ?? 0])) {
            $this->rememberWord($registers, $address);
        }
    }

    /** @param array<string, int> $registers */
    private function rememberWord(array $registers, int $address): void
    {
        $address &= 0xFFFFFFFF;
        if ($this->memory->isRamRange($address, 4)) {
            $this->modified[$registers['a7'] ?? 0][$address] ??= $this->memory->readLong($address);
        }
    }

    /** @return array<int, array{int, int}> Original and current words at a returning fatal Alert. */
    public function takeChanges(int $stack): array
    {
        $changes = [];
        foreach ($this->modified[$stack] ?? [] as $address => $before) {
            $changes[$address] = [$before, $this->memory->readLong($address)];
        }
        unset($this->modified[$stack]);

        return $changes;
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
    private static function compare(array &$registers, int $value, int $operand): void
    {
        $difference = ($value - $operand) & 0xFFFFFFFF;
        $overflow = (($value ^ $operand) & ($value ^ $difference) & 0x80000000) !== 0;
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | self::testFlags($difference)
            | ($value < $operand ? 1 : 0) | ($overflow ? 2 : 0);
    }

    private static function testFlags(int $value): int
    {
        return $value === 0 ? 4 : (($value & 0x80000000) !== 0 ? 8 : 0);
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest list, resident and current-task name searches with resumable reads. */
final class GuestNameSearch
{
    private const int SAVE_A2 = 0xC40;
    private const int PREPARE = 0xC42;
    private const int READ_HEAD = 0xC44;
    private const int CHECK_HEAD = 0xC46;
    private const int READ_SUCCESSOR = 0xC48;
    private const int CHECK_TAIL = 0xC4A;
    private const int TEST_NAME = 0xC4C;
    private const int CHECK_NAME = 0xC50;
    private const int LOAD_NAME = 0xC52;
    private const int START_COMPARISON = 0xC56;
    private const int COMPARE_BYTES = 0xC58;
    private const int CHECK_MATCH = 0xC5A;
    private const int TEST_TERMINATOR = 0xC5C;
    private const int CHECK_END = 0xC60;
    private const int EXIT_SEARCH = 0xC62;
    private const int RESTORE_A2 = 0xC64;
    private const int RETURN_PC = 0xC66;
    private const int SELECT_NODE = 0xC68;
    private const int MATCH_LIST_NODE = 0xC6A;

    private const int SAVE_RESIDENT_REGISTERS = 0xC80;
    private const int LOAD_RESIDENT_TABLE = 0xC84;
    private const int SAVE_RESIDENT_QUERY = 0xC88;
    private const int READ_RESIDENT_TAG = 0xC8A;
    private const int SELECT_RESIDENT_TAG = 0xC8C;
    private const int LOAD_RESIDENT_NAME = 0xC8E;
    private const int COMPARE_RESIDENT_BYTES = 0xC92;
    private const int CHECK_RESIDENT_MATCH = 0xC94;
    private const int TEST_RESIDENT_TERMINATOR = 0xC96;
    private const int CHECK_RESIDENT_END = 0xC9A;
    private const int RESTORE_RESIDENT_REGISTERS = 0xC9C;
    private const int RESIDENT_RETURN_PC = 0xCA0;
    private const int RESIDENT_TABLE_OFFSET = 0x12C;

    public const int READ_CURRENT_TASK = 0xCC0;
    private const int LOAD_CURRENT_TASK_NAME = 0xCC4;
    private const int LOAD_TASK_QUERY = 0xCC8;
    private const int COMPARE_TASK_BYTES = 0xCCA;
    private const int CHECK_TASK_MATCH = 0xCCC;
    private const int TEST_TASK_TERMINATOR = 0xCCE;
    private const int CHECK_TASK_END = 0xCD2;
    private const int MATCH_CURRENT_TASK = 0xCD4;
    public const int CURRENT_TASK_ENABLE_PC = 0xCD8;
    private const int READ_TASK_IDENTITY = 0xCDA;
    private const int RETURN_TASK_IDENTITY = 0xCDE;
    private const int CURRENT_TASK_OFFSET = GuestExec::THIS_TASK - GuestExec::SYS_BASE;

    public function __construct(private readonly Memory $memory) {}

    public static function install(Memory $memory): void
    {
        // The interpreter replays a faulting access with the live registers from RTE.
        $operations = [
            self::SAVE_A2 => [0x2F0A, 0x4E71],
            self::READ_HEAD => [0x2012, 0x4E71],
            self::READ_SUCCESSOR => [0x2012, 0x4E71],
            self::TEST_NAME => [0x4AAA, 10, 0x4E71],
            self::LOAD_NAME => [0x206A, 10, 0x4E71],
            self::COMPARE_BYTES => [0xB308, 0x4E71],
            self::TEST_TERMINATOR => [0x4A28, 0xFFFF, 0x4E71],
            self::EXIT_SEARCH => [0x4E71],
            self::RESTORE_A2 => [0x245F, 0x4E75],
            self::SAVE_RESIDENT_REGISTERS => [0x48E7, 0x0030],
            self::LOAD_RESIDENT_TABLE => [0x246E, self::RESIDENT_TABLE_OFFSET, 0x4E71],
            self::READ_RESIDENT_TAG => [0x201A, 0x4E71],
            self::LOAD_RESIDENT_NAME => [0x2269, 14],
            self::COMPARE_RESIDENT_BYTES => [0xB308, 0x4E71],
            self::TEST_RESIDENT_TERMINATOR => [0x4A28, 0xFFFF, 0x4E71],
            self::RESTORE_RESIDENT_REGISTERS => [0x4CDF, 0x0C00, 0x4E75],
            self::READ_CURRENT_TASK => [0x206E, self::CURRENT_TASK_OFFSET],
            self::LOAD_CURRENT_TASK_NAME => [0x2068, 10],
            self::LOAD_TASK_QUERY => [0x2257],
            self::COMPARE_TASK_BYTES => [0xB308, 0x4E71],
            self::TEST_TASK_TERMINATOR => [0x4A28, 0xFFFF, 0x4E71],
            self::MATCH_CURRENT_TASK => [0x202E, self::CURRENT_TASK_OFFSET],
            self::READ_TASK_IDENTITY => [0x202E, self::CURRENT_TASK_OFFSET, 0x4E75],
        ];
        foreach ($operations as $address => $words) {
            $memory->write($address, pack('n*', ...$words));
        }
    }

    public static function contains(int $pc): bool
    {
        return ($pc >= self::SAVE_A2 && $pc <= self::RETURN_PC)
            || ($pc >= self::SAVE_RESIDENT_REGISTERS && $pc <= self::RESIDENT_RETURN_PC)
            || ($pc >= self::READ_CURRENT_TASK && $pc < self::CURRENT_TASK_ENABLE_PC)
            || ($pc >= self::READ_TASK_IDENTITY && $pc <= self::RETURN_TASK_IDENTITY);
    }

    /** @param array<string, int> $registers */
    public function startList(array &$registers): void
    {
        $this->search($registers, self::SAVE_A2);
    }

    /** @param array<string, int> $registers */
    public function startResident(array &$registers): void
    {
        $this->search($registers, self::SAVE_RESIDENT_REGISTERS);
    }

    /** @param array<string, int> $registers */
    public function readTaskIdentity(array &$registers): void
    {
        $registers['d0'] = 0;
        $this->setTestFlags($registers, 0, 0x80000000);
        try {
            $registers['d0'] = $this->currentTask($registers);
        } catch (BusFault) {
            $registers['pc'] = self::READ_TASK_IDENTITY;

            return;
        }
        $this->setTestFlags($registers, $registers['d0'], 0x80000000);
    }

    /** @param array<string, int> $registers */
    public function resume(int $pc, array &$registers): void
    {
        match ($pc) {
            self::PREPARE, self::CHECK_HEAD, self::CHECK_TAIL, self::CHECK_NAME,
            self::START_COMPARISON, self::CHECK_MATCH, self::CHECK_END, self::EXIT_SEARCH,
            self::SAVE_RESIDENT_QUERY, self::SELECT_RESIDENT_TAG, self::CHECK_RESIDENT_MATCH,
            self::CHECK_RESIDENT_END, self::CHECK_TASK_MATCH, self::CHECK_TASK_END => $this->search($registers, $pc),
            default => null,
        };
    }

    /** @param array<string, int> $registers */
    private function search(array &$registers, int $step): void
    {
        $seen = [];
        [$compare, $checkMatch, $terminator, $checkEnd, $noMatch, $match] = match (true) {
            $step >= self::READ_CURRENT_TASK => [
                self::COMPARE_TASK_BYTES, self::CHECK_TASK_MATCH, self::TEST_TASK_TERMINATOR, self::CHECK_TASK_END,
                self::CURRENT_TASK_ENABLE_PC, self::MATCH_CURRENT_TASK,
            ],
            $step >= self::SAVE_RESIDENT_REGISTERS => [
                self::COMPARE_RESIDENT_BYTES, self::CHECK_RESIDENT_MATCH, self::TEST_RESIDENT_TERMINATOR,
                self::CHECK_RESIDENT_END, self::READ_RESIDENT_TAG, self::RESTORE_RESIDENT_REGISTERS,
            ],
            default => [
                self::COMPARE_BYTES, self::CHECK_MATCH, self::TEST_TERMINATOR, self::CHECK_END,
                self::SELECT_NODE, self::MATCH_LIST_NODE,
            ],
        };
        try {
            // The same stages handle normal reads and continue after a retried guest instruction.
            while (true) {
                switch ($step) {
                    case self::SAVE_A2:
                        $stack = (($registers['a7'] ?? 0) - 4) & 0xFFFFFFFF;
                        $this->memory->writeLong($stack, $registers['a2'] ?? 0);
                        $registers['a7'] = $stack;
                        $step = self::PREPARE;
                        break;

                    case self::PREPARE:
                        $registers['a2'] = $registers['a0'] ?? 0;
                        $registers['d1'] = $registers['a1'] ?? 0;
                        $this->setTestFlags($registers, $registers['d1'], 0x80000000);
                        $step = self::READ_HEAD;
                        break;

                    case self::READ_HEAD:
                    case self::READ_SUCCESSOR:
                        $next = $this->memory->readLong($registers['a2'] ?? 0);
                        $registers['d0'] = $next;
                        $this->setTestFlags($registers, $next, 0x80000000);
                        $step = $step === self::READ_HEAD ? self::CHECK_HEAD : self::CHECK_TAIL;
                        break;

                    case self::CHECK_HEAD:
                        $step = $this->zero($registers) ? self::EXIT_SEARCH : self::SELECT_NODE;
                        break;

                    case self::SELECT_NODE:
                        $node = $registers['d0'] ?? 0;
                        $registers['a2'] = $node;
                        if (isset($seen[$node])) {
                            // Keep scanning at a guest instruction boundary.
                            // A guest handler or another task can change the links.
                            $registers['pc'] = self::READ_SUCCESSOR;

                            return;
                        }
                        $seen[$node] = true;
                        $step = self::READ_SUCCESSOR;
                        break;

                    case self::CHECK_TAIL:
                        $step = $this->zero($registers) ? self::EXIT_SEARCH : self::TEST_NAME;
                        break;

                    case self::TEST_NAME:
                        $value = $this->memory->readLong((($registers['a2'] ?? 0) + 10) & 0xFFFFFFFF);
                        $this->setTestFlags($registers, $value, 0x80000000);
                        $step = self::CHECK_NAME;
                        break;

                    case self::CHECK_NAME:
                        $step = $this->zero($registers) ? self::SELECT_NODE : self::LOAD_NAME;
                        break;

                    case self::LOAD_NAME:
                        $registers['a0'] = $this->memory->readLong((($registers['a2'] ?? 0) + 10) & 0xFFFFFFFF);
                        $step = self::START_COMPARISON;
                        break;

                    case self::START_COMPARISON:
                        $registers['a1'] = $registers['d1'] ?? 0;
                        $step = self::COMPARE_BYTES;
                        break;

                    case self::COMPARE_BYTES:
                    case self::COMPARE_RESIDENT_BYTES:
                    case self::COMPARE_TASK_BYTES:
                        $this->compareBytes($registers);
                        $step = $checkMatch;
                        break;

                    case self::CHECK_MATCH:
                    case self::CHECK_RESIDENT_MATCH:
                    case self::CHECK_TASK_MATCH:
                        $step = $this->zero($registers) ? $terminator : $noMatch;
                        break;

                    case self::TEST_TERMINATOR:
                    case self::TEST_RESIDENT_TERMINATOR:
                    case self::TEST_TASK_TERMINATOR:
                        $value = $this->memory->readByte((($registers['a0'] ?? 0) - 1) & 0xFFFFFFFF);
                        $this->setTestFlags($registers, $value, 0x80);
                        $step = $checkEnd;
                        break;

                    case self::CHECK_END:
                    case self::CHECK_RESIDENT_END:
                    case self::CHECK_TASK_END:
                        $step = $this->zero($registers) ? $match : $compare;
                        break;

                    case self::MATCH_LIST_NODE:
                        $registers['d0'] = $registers['a2'] ?? 0;
                        $this->setTestFlags($registers, $registers['d0'], 0x80000000);
                        $step = self::EXIT_SEARCH;
                        break;

                    case self::EXIT_SEARCH:
                        $registers['a1'] = $registers['d1'] ?? 0;
                        $step = self::RESTORE_A2;
                        break;

                    case self::RESTORE_A2:
                        $stack = $registers['a7'] ?? 0;
                        $registers['a2'] = $this->memory->readLong($stack);
                        $registers['a7'] = ($stack + 4) & 0xFFFFFFFF;
                        $registers['pc'] = self::RETURN_PC;

                        return;

                    case self::SAVE_RESIDENT_REGISTERS:
                        $stack = $registers['a7'] ?? 0;
                        $this->memory->writeLong(($stack - 4) & 0xFFFFFFFF, $registers['a3'] ?? 0);
                        $this->memory->writeLong(($stack - 8) & 0xFFFFFFFF, $registers['a2'] ?? 0);
                        $registers['a7'] = ($stack - 8) & 0xFFFFFFFF;
                        $step = self::LOAD_RESIDENT_TABLE;
                        break;

                    case self::LOAD_RESIDENT_TABLE:
                        $base = $registers['a6'] ?? GuestExec::SYS_BASE;
                        $registers['a2'] = $this->memory->readLong(($base + self::RESIDENT_TABLE_OFFSET) & 0xFFFFFFFF);
                        $step = self::SAVE_RESIDENT_QUERY;
                        break;

                    case self::SAVE_RESIDENT_QUERY:
                        $registers['a3'] = $registers['a1'] ?? 0;
                        $step = self::READ_RESIDENT_TAG;
                        break;

                    case self::READ_RESIDENT_TAG:
                        $cell = $registers['a2'] ?? 0;
                        if (isset($seen[$cell])) {
                            // Let the guest read the repeated cell so tracing
                            // and scheduling can observe changes to the table.
                            $registers['pc'] = self::READ_RESIDENT_TAG;

                            return;
                        }
                        $seen[$cell] = true;
                        $value = $this->memory->readLong($cell);
                        $registers['d0'] = $value;
                        $registers['a2'] = ($cell + 4) & 0xFFFFFFFF;
                        $this->setTestFlags($registers, $value, 0x80000000);
                        $step = self::SELECT_RESIDENT_TAG;
                        break;

                    case self::SELECT_RESIDENT_TAG:
                        $tag = $registers['d0'] ?? 0;
                        $flags = $registers['ccr'] ?? 0;
                        $negative = ($flags & 8) !== 0;
                        $overflow = ($flags & 2) !== 0;
                        if ($this->zero($registers)) {
                            $step = self::RESTORE_RESIDENT_REGISTERS;
                        } elseif ($negative !== $overflow) {
                            $registers['a2'] = $registers['d0'] = $tag & 0x7FFFFFFF;
                            $registers['ccr'] = ($flags & ~4) | (($tag & 0x80000000) === 0 ? 4 : 0);
                            $step = self::READ_RESIDENT_TAG;
                        } else {
                            $registers['a0'] = $registers['a3'] ?? 0;
                            $registers['a1'] = $tag;
                            $step = self::LOAD_RESIDENT_NAME;
                        }
                        break;

                    case self::LOAD_RESIDENT_NAME:
                        $registers['a1'] = $this->memory->readLong((($registers['a1'] ?? 0) + 14) & 0xFFFFFFFF);
                        $step = self::COMPARE_RESIDENT_BYTES;
                        break;

                    case self::RESTORE_RESIDENT_REGISTERS:
                        $stack = $registers['a7'] ?? 0;
                        $a2 = $this->memory->readLong($stack);
                        $a3 = $this->memory->readLong(($stack + 4) & 0xFFFFFFFF);
                        $registers['a2'] = $a2;
                        $registers['a3'] = $a3;
                        $registers['a7'] = ($stack + 8) & 0xFFFFFFFF;
                        $registers['pc'] = self::RESIDENT_RETURN_PC;

                        return;

                    case self::READ_CURRENT_TASK:
                        $registers['a0'] = $this->currentTask($registers);
                        $step = self::LOAD_CURRENT_TASK_NAME;
                        break;

                    case self::LOAD_CURRENT_TASK_NAME:
                        $registers['a0'] = $this->memory->readLong((($registers['a0'] ?? 0) + 10) & 0xFFFFFFFF);
                        $step = self::LOAD_TASK_QUERY;
                        break;

                    case self::LOAD_TASK_QUERY:
                        $registers['a1'] = $this->memory->readLong($registers['a7'] ?? 0);
                        $step = self::COMPARE_TASK_BYTES;
                        break;

                    case self::MATCH_CURRENT_TASK:
                        $registers['d0'] = $this->currentTask($registers);
                        $this->setTestFlags($registers, $registers['d0'], 0x80000000);
                        $step = self::CURRENT_TASK_ENABLE_PC;
                        break;

                    case self::CURRENT_TASK_ENABLE_PC:
                        $registers['pc'] = self::CURRENT_TASK_ENABLE_PC;

                        return;

                    default:
                        throw new \LogicException('Invalid guest name search stage');
                }
            }
        } catch (BusFault) {
            $registers['pc'] = $step;
        }
    }

    /** @param array<string, int> $registers */
    private function currentTask(array $registers): int
    {
        $base = $registers['a6'] ?? GuestExec::SYS_BASE;

        return $this->memory->readLong(($base + self::CURRENT_TASK_OFFSET) & 0xFFFFFFFF);
    }

    /** @param array<string, int> $registers */
    private function compareBytes(array &$registers): void
    {
        $candidate = $registers['a0'] ?? 0;
        $query = $registers['a1'] ?? 0;
        $left = $this->memory->readByte($candidate);
        $right = $this->memory->readByte($query);
        $registers['a0'] = ($candidate + 1) & 0xFFFFFFFF;
        $registers['a1'] = ($query + 1) & 0xFFFFFFFF;
        $difference = ($right - $left) & 0xFF;
        $this->setTestFlags($registers, $difference, 0x80);
        $overflow = (($right ^ $left) & ($right ^ $difference) & 0x80) !== 0;
        $registers['ccr'] = ($registers['ccr'] ?? 0) | ($overflow ? 2 : 0) | ($right < $left ? 1 : 0);
    }

    /** @param array<string, int> $registers */
    private function setTestFlags(array &$registers, int $value, int $sign): void
    {
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | ($value === 0 ? 4 : (($value & $sign) !== 0 ? 8 : 0));
    }

    /** @param array<string, int> $registers */
    private function zero(array $registers): bool
    {
        return (($registers['ccr'] ?? 0) & 4) !== 0;
    }
}

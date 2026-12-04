<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal AvailMem scans with guest-visible partial results and resumable reads. */
final class GuestMemoryAvailability
{
    private const int SETUP_SCAN = 0x6F2;
    private const int BEGIN_SCAN = 0x6FC;
    public const int ENTRY_PC = 0xD00;
    private const int READ_HEADER_LINK = 0xD08;
    private const int TEST_SUCCESSOR = 0xD0A;
    private const int CHECK_SUCCESSOR = 0xD0C;
    private const int READ_ATTRIBUTES = 0xD10;
    private const int SELECT_MODE = 0xD14;
    private const int ADD_FREE = 0xD16;
    private const int NEXT_HEADER = 0xD1A;
    private const int ADD_UPPER = 0xD1C;
    private const int SUBTRACT_LOWER = 0xD20;
    private const int ADD_TOTAL = 0xD24;
    private const int READ_FIRST_CHUNK = 0xD26;
    private const int CHECK_FIRST_CHUNK = 0xD2A;
    private const int READ_CHUNK_SIZE = 0xD2C;
    private const int UPDATE_CHUNK_TOTAL = 0xD30;
    private const int READ_CHUNK_LINK = 0xD32;
    private const int CHECK_CHUNK_LINK = 0xD34;
    private const int COMPARE_FREE = 0xD36;
    private const int CHECK_FREE = 0xD3A;
    private const int PERMIT_PC = 0xD3C;
    private const int RESULT_PC = 0xD40;
    private const int RESTORE_REGISTERS = 0xD42;
    private const int RETURN_PC = 0xD46;
    private const int SAVE_ALERT_ARG = 0xD48;
    private const int PREPARE_ALERT_ARG = 0xD4A;
    private const int CALL_ALERT = 0xD4C;
    private const int RESTORE_ALERT_ARG = 0xD50;
    private const int RESUME_FROM_ALERT = 0xD52;
    private const int MEMORY_INSANE = 0x0100000C;

    public function __construct(private readonly Memory $memory) {}

    public static function install(Memory $memory, int $listOffset, int $nestOffset, int $permit): void
    {
        // The CPU replays individual operations; PHP chooses the next scan step.
        $operations = [
            self::ENTRY_PC => [0x48E7, 0x3000, 0x4EF8, self::SETUP_SCAN],
            self::SETUP_SCAN => [0x7400, 0x43EE, $listOffset, 0x522E, $nestOffset, 0x4E71],
            self::READ_HEADER_LINK => [0x2251],
            self::TEST_SUCCESSOR => [0x4A91, 0x4E71],
            self::READ_ATTRIBUTES => [0x3029, GuestMemoryHeader::ATTRIBUTES, 0x4E71],
            self::ADD_FREE => [0xD4A9, GuestMemoryHeader::FREE, 0x4E71],
            self::ADD_UPPER => [0xD0A9, GuestMemoryHeader::UPPER],
            self::SUBTRACT_LOWER => [0x90A9, GuestMemoryHeader::LOWER, 0x4E71],
            self::READ_FIRST_CHUNK => [0x2029, GuestMemoryHeader::FIRST_CHUNK, 0x4E71],
            self::READ_CHUNK_SIZE => [0x2028, GuestMemoryHeader::CHUNK_BYTES, 0x4E71],
            self::READ_CHUNK_LINK => [0x2010, 0x4E71],
            self::COMPARE_FREE => [0xB6A9, GuestMemoryHeader::FREE, 0x4E71],
            self::PERMIT_PC => [0x4EB8, $permit],
            self::RESULT_PC => [0x2002],
            self::RESTORE_REGISTERS => [0x4CDF, 0x000C, 0x4E75],
            self::SAVE_ALERT_ARG => [0x2F07],
            self::CALL_ALERT => [0x4EAE, 0x10000 - GuestExec::ALERT_OFFSET],
            self::RESTORE_ALERT_ARG => [0x2E1F, 0x4E71],
        ];
        foreach ($operations as $address => $words) {
            $memory->write($address, pack('n*', ...$words));
        }
    }

    public static function contains(int $pc): bool
    {
        return ($pc >= self::SETUP_SCAN && $pc <= self::BEGIN_SCAN)
            || ($pc >= self::ENTRY_PC && $pc < self::READ_HEADER_LINK)
            || ($pc >= self::READ_HEADER_LINK && $pc <= self::CHECK_FREE)
            || ($pc >= self::PERMIT_PC && $pc <= self::RETURN_PC)
            || ($pc >= self::SAVE_ALERT_ARG && $pc <= self::RESUME_FROM_ALERT);
    }

    /** @param array<string, int> $registers */
    public function resume(int $pc, array &$registers): void
    {
        match ($pc) {
            self::CHECK_SUCCESSOR, self::SELECT_MODE, self::ADD_TOTAL, self::CHECK_FIRST_CHUNK,
            self::UPDATE_CHUNK_TOTAL, self::CHECK_CHUNK_LINK, self::CHECK_FREE => $this->scan($registers, $pc),
            self::BEGIN_SCAN, self::NEXT_HEADER, self::RESUME_FROM_ALERT => $this->scan($registers),
            self::PREPARE_ALERT_ARG => $this->prepareAlert($registers),
            default => null,
        };
    }

    /** @param array<string, int> $registers */
    private function scan(array &$registers, int $step = self::READ_HEADER_LINK): void
    {
        $links = 0;
        try {
            while (true) {
                $header = $registers['a1'] ?? 0;
                switch ($step) {
                    case self::READ_HEADER_LINK:
                        if (++$links > 256) {
                            break 2;
                        }
                        $registers['a1'] = $this->memory->readLong($header);
                        $step = self::TEST_SUCCESSOR;
                        break;
                    case self::TEST_SUCCESSOR:
                        $this->test($registers, $this->memory->readLong($header));
                        $step = self::CHECK_SUCCESSOR;
                        break;
                    case self::CHECK_SUCCESSOR:
                        $step = $this->isZero($registers) ? self::PERMIT_PC : self::READ_ATTRIBUTES;
                        break;
                    case self::READ_ATTRIBUTES:
                        $attributes = $this->memory->readWord(($header + GuestMemoryHeader::ATTRIBUTES) & 0xFFFFFFFF);
                        $registers['d0'] = (($registers['d0'] ?? 0) & 0xFFFF0000) | $attributes;
                        $step = self::SELECT_MODE;
                        break;
                    case self::SELECT_MODE:
                        $step = $this->selectMode($registers);
                        break;
                    case self::ADD_FREE:
                        $this->add($registers, 'd2', $this->readField($header, GuestMemoryHeader::FREE));
                        $step = self::READ_HEADER_LINK;
                        break;
                    case self::ADD_UPPER:
                        $this->add($registers, 'd0', $this->readField($header, GuestMemoryHeader::UPPER));
                        $step = self::SUBTRACT_LOWER;
                        break;
                    case self::SUBTRACT_LOWER:
                        $operand = $this->readField($header, GuestMemoryHeader::LOWER);
                        $size = $registers['d0'] ?? 0;
                        $this->compare($registers, $size, $operand);
                        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x0F) | ($size < $operand ? 0x10 : 0);
                        $registers['d0'] = ($size - $operand) & 0xFFFFFFFF;
                        $step = self::ADD_TOTAL;
                        break;
                    case self::ADD_TOTAL:
                        $bytes = $registers['d0'] ?? 0;
                        $donated = $this->memory->donatedBytesFrom($header);
                        if ($donated !== 0 && $this->memory->hasDefaultSystemBounds()) {
                            $bytes = ($bytes - $donated) & 0xFFFFFFFF;
                        }
                        $this->add($registers, 'd2', $bytes);
                        $step = self::READ_HEADER_LINK;
                        break;
                    case self::READ_FIRST_CHUNK:
                        $registers['d0'] = $this->readField($header, GuestMemoryHeader::FIRST_CHUNK);
                        $this->test($registers, $registers['d0']);
                        $step = self::CHECK_FIRST_CHUNK;
                        break;
                    case self::CHECK_FIRST_CHUNK:
                        if ($this->isZero($registers)) {
                            $step = self::READ_HEADER_LINK;
                            break;
                        }
                        $registers['d3'] = 0;
                        $this->test($registers, 0);
                        $registers['a0'] = $registers['d0'] ?? 0;
                        $step = self::READ_CHUNK_SIZE;
                        break;
                    case self::READ_CHUNK_SIZE:
                        if (++$links > 256) {
                            break 2;
                        }
                        $registers['d0'] = $this->readField($registers['a0'] ?? 0, GuestMemoryHeader::CHUNK_BYTES);
                        $this->test($registers, $registers['d0']);
                        $step = self::UPDATE_CHUNK_TOTAL;
                        break;
                    case self::UPDATE_CHUNK_TOTAL:
                        $bytes = $registers['d0'] ?? 0;
                        $this->add($registers, 'd3', $bytes);
                        $largest = $registers['d2'] ?? 0;
                        $this->compare($registers, $largest, $bytes);
                        if (($bytes ^ 0x80000000) > ($largest ^ 0x80000000)) {
                            $registers['d2'] = $bytes;
                            $this->test($registers, $bytes);
                        }
                        $step = self::READ_CHUNK_LINK;
                        break;
                    case self::READ_CHUNK_LINK:
                        $registers['d0'] = $this->memory->readLong($registers['a0'] ?? 0);
                        $this->test($registers, $registers['d0']);
                        $step = self::CHECK_CHUNK_LINK;
                        break;
                    case self::CHECK_CHUNK_LINK:
                        if ($this->isZero($registers)) {
                            $step = self::COMPARE_FREE;
                        } else {
                            $registers['a0'] = $registers['d0'] ?? 0;
                            $step = self::READ_CHUNK_SIZE;
                        }
                        break;
                    case self::COMPARE_FREE:
                        $this->compare($registers, $registers['d3'] ?? 0, $this->readField($header, GuestMemoryHeader::FREE));
                        $step = self::CHECK_FREE;
                        break;
                    case self::CHECK_FREE:
                        $step = $this->isZero($registers) ? self::READ_HEADER_LINK : self::SAVE_ALERT_ARG;
                        break;
                    case self::SAVE_ALERT_ARG:
                    case self::PERMIT_PC:
                        break 2;
                }
            }
        } catch (BusFault) {
            // Leave all completed operations in the live registers before replaying the read.
        }
        $registers['pc'] = $step;
    }

    private function readField(int $address, int $offset): int
    {
        return $this->memory->readLong(($address + $offset) & 0xFFFFFFFF);
    }

    /** @param array<string, int> $registers */
    private function prepareAlert(array &$registers): void
    {
        $registers['d7'] = self::MEMORY_INSANE;
        $this->test($registers, self::MEMORY_INSANE);
        $registers['pc'] = self::CALL_ALERT;
    }

    /** @param array<string, int> $registers */
    private function selectMode(array &$registers): int
    {
        $flags = $registers['d1'] ?? 0;
        $requirements = $flags & 0xFFFF;
        $attributes = $registers['d0'] ?? 0;
        $matched = $attributes & $requirements;
        $registers['d0'] = ($attributes & 0xFFFF0000) | $matched;
        if ($matched !== $requirements) {
            $difference = ($matched - $requirements) & 0xFFFF;
            $this->test($registers, $difference, 0x8000);
            $overflow = (($matched ^ $requirements) & ($matched ^ $difference) & 0x8000) !== 0;
            $registers['ccr'] = ($registers['ccr'] ?? 0) | 1 | ($overflow ? 2 : 0);

            return self::READ_HEADER_LINK;
        }
        $registers['ccr'] = ($registers['ccr'] ?? 0) & 0x10;
        if (($flags & 0x20000) !== 0) {
            return self::READ_FIRST_CHUNK;
        }
        if (($flags & 0x80000) !== 0) {
            $registers['d0'] = GuestMemoryHeader::SIZE;

            return self::ADD_UPPER;
        }
        $registers['ccr'] |= 4;

        return self::ADD_FREE;
    }

    /** @param array<string, int> $registers */
    private function add(array &$registers, string $destination, int $operand): void
    {
        $value = $registers[$destination] ?? 0;
        $sum = $value + $operand;
        $result = $sum & 0xFFFFFFFF;
        $registers[$destination] = $result;
        $this->test($registers, $result);
        $overflow = (~($value ^ $operand) & ($value ^ $result) & 0x80000000) !== 0;
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x0C) | ($sum > 0xFFFFFFFF ? 0x11 : 0) | ($overflow ? 2 : 0);
    }

    /** @param array<string, int> $registers */
    private function compare(array &$registers, int $value, int $operand): void
    {
        $difference = ($value - $operand) & 0xFFFFFFFF;
        $overflow = (($value ^ $operand) & ($value ^ $difference) & 0x80000000) !== 0;
        $this->test($registers, $difference);
        $registers['ccr'] = ($registers['ccr'] ?? 0) | ($value < $operand ? 1 : 0) | ($overflow ? 2 : 0);
    }

    /** @param array<string, int> $registers */
    private function test(array &$registers, int $value, int $sign = 0x80000000): void
    {
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | ($value === 0 ? 4 : (($value & $sign) !== 0 ? 8 : 0));
    }

    /** @param array<string, int> $registers */
    private function isZero(array $registers): bool
    {
        return (($registers['ccr'] ?? 0) & 4) !== 0;
    }
}

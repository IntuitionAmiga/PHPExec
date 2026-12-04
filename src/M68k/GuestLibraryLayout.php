<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Library jump tables and structure initialisers in guest memory. */
final class GuestLibraryLayout
{
    // The byte commands and reserved commands can leave a dispatch displacement in D1.
    private const int BYTE_COPY_DISPLACEMENT = 0xFFD6;
    private const int BYTE_REPEAT_DISPLACEMENT_HIGH = 0xFF00;
    private const int RESERVED_DISPLACEMENT = 0xFFFE;

    public function __construct(private readonly Memory $memory) {}

    public function makeFunctions(int $base, int $table, int $relativeTo): int
    {
        $vector = $base;
        $length = 0;
        foreach ($this->functionTargets($table, $relativeTo) as $target) {
            $this->memory->writeLong(($vector - 4) & 0xFFFFFFFF, $target);
            $vector = ($vector - 6) & 0xFFFFFFFF;
            $this->memory->writeWord($vector, 0x4EF9);
            $length += 6;
        }

        return $length;
    }

    /** @return \Generator<int, int> */
    public function functionTargets(int $table, int $relativeTo): \Generator
    {
        $relative = $relativeTo !== 0;
        $terminator = $relative ? 0xFFFF : 0xFFFFFFFF;
        $width = $relative ? 2 : 4;
        while (true) {
            $entry = $relative ? $this->memory->readWord($table) : $this->memory->readLong($table);
            if ($entry === $terminator) {
                return;
            }
            yield $relative ? ($relativeTo + ($entry < 0x8000 ? $entry : $entry - 0x10000)) & 0xFFFFFFFF : $entry;
            $table = ($table + $width) & 0xFFFFFFFF;
        }
    }

    /**
     * exec.library InitStruct().
     *
     * @return array{a0: int, a1: int, d0: int, d1: int, ccr: int}
     */
    public function initStruct(int $table, int $base, int $size, int $d1 = 0): array
    {
        $clear = $size & 0xFFFE;
        if ($clear !== 0) {
            $this->memory->write($base, str_repeat("\0", $clear));
        }
        $destination = $base;
        $d0High = $size & 0xFFFF0000;
        $extend = ($size & 1) !== 0;
        while (true) {
            $command = $this->memory->readByte($table);
            $table = ($table + 1) & 0xFFFFFFFF;
            $countField = $command & 15;
            if ($command === 0) {
                break;
            }
            $mode = $command >> 6;
            if ($mode >= 2) {
                if ($mode === 3) {
                    $d1 = $this->memory->readLong(($table - 1) & 0xFFFFFFFF) & 0xFFFFFF;
                    $table = ($table + 3) & 0xFFFFFFFF;
                } else {
                    $d1 = $this->memory->readByte($table);
                    $table = ($table + 1) & 0xFFFFFFFF;
                }
                $destination = ($base + $d1) & 0xFFFFFFFF;
            }

            $width = match (($command >> 4) & 3) {
                0 => 4,
                1 => 2,
                2 => 1,
                default => 0,
            };
            $extend = ($command & 4) !== 0;
            if ($width === 0) {
                $d1 = ($d1 & 0xFFFF0000) | self::RESERVED_DISPLACEMENT;
                break;
            }
            if ($width !== 1) {
                $extend = $table === 0xFFFFFFFF;
                $table = ($table + 1) & 0xFFFFFFFE;
                $d1 = $table;
            }
            $count = $countField + 1;
            if ($mode === 1) {
                $d1 = match ($width) {
                    4 => $this->memory->readLong($table),
                    2 => ($d1 & 0xFFFF0000) | $this->memory->readWord($table),
                    1 => ($d1 & 0xFFFF0000) | self::BYTE_REPEAT_DISPLACEMENT_HIGH | $this->memory->readByte($table),
                };
                $table = ($table + $width) & 0xFFFFFFFF;
                $bytes = substr(pack('N', $d1), -$width);
                for ($item = 0; $item < $count; ++$item) {
                    $this->memory->write($destination, $bytes);
                    $destination = ($destination + $width) & 0xFFFFFFFF;
                }
                continue;
            }

            // Literal longwords are copied as words. The forward order matters when ranges overlap.
            $unit = min($width, 2);
            for ($remaining = $width * $count; $remaining > 0; $remaining -= $unit) {
                $this->memory->write($destination, $this->memory->read($table, $unit));
                $table = ($table + $unit) & 0xFFFFFFFF;
                $destination = ($destination + $unit) & 0xFFFFFFFF;
            }
            if ($width === 1) {
                $extend = $table === 0xFFFFFFFF;
                $table = ($table + 1) & 0xFFFFFFFE;
                $d0High = $table & 0xFFFF0000;
                $d1 = ($d1 & 0xFFFF0000) | self::BYTE_COPY_DISPLACEMENT;
            }
        }

        return [
            'a0' => $destination,
            'a1' => $table,
            'd0' => $d0High | $countField,
            'd1' => $d1,
            'ccr' => ($extend ? 0x10 : 0) | ($countField === 0 ? 4 : 0),
        ];
    }
}

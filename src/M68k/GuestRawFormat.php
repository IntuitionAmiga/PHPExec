<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for exec.library RawDoFmt(). */
final class GuestRawFormat
{
    public const int START = 0x1200;
    public const int SELECT = self::START + 0x66;

    /** @param array<string, int> $registers */
    public static function select(Memory $memory, array &$registers): void
    {
        $offset = match (chr(($registers['d0'] ?? 0) & 0xFF)) {
            'c' => 0x6E,
            'd', 'D' => 0x76,
            'x', 'X' => 0x80,
            'u', 'U' => 0x8A,
            's' => 0x94,
            'b' => 0xA0,
            default => 0x68,
        };
        // A recognised code matched its comparison. Other bytes take the literal path.
        if ($offset !== 0x68) {
            $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | 4;
        }
        $registers['pc'] = $memory->bridgeCodeAddress(self::START + $offset);
    }

    public static function code(): string
    {
        return pack(
            'n*',
            // Establish the saved register frame, scratch string and data-stream cursor.
            0x48E7, 0x3E3C, 0x4E56, 0xFFF0, 0x2F09, 0x2848,
            // Fetch each format byte. Send literal and terminating bytes through the live A2.
            0x101C, 0x670A, 0x0C00, 37, 0x6710, 0x4E92, 0x60F2,
            0x4E92, 0x2017, 0x4E5E, 0x4CDF, 0x3C7C, 0x4E75,
            // Parse justification, padding, width, limit and the longword flag.
            0x4BEE, 0xFFF0, 0x4243,
            0x0C14, 45, 0x6606, 0x528C, 0x08C3, 0,
            0x0C14, 48, 0x6604, 0x08C3, 1,
            0x6100, 0x0106, 0x3C00, 0x7A00, 0x0C14, 46, 0x6608,
            0x528C, 0x6100, 0x00F6, 0x3A00,
            0x0C14, 108, 0x6606, 0x528C, 0x08C3, 2,
            0x101C, 0x4E71, // Select a conversion from the live format byte.
            0x0C00, 99, 0x60A8, // Other conversion codes are literal bytes, including NUL.
            // Read the argument before converting a character, signed, hex or unsigned value.
            0x6100, 0x00B8, 0x1AC4, 0x6048,
            0x6100, 0x00B0, 0x6100, 0x00F4, 0x603E,
            0x6100, 0x00A6, 0x6100, 0x011C, 0x6034,
            0x6100, 0x009C, 0x6100, 0x00EA, 0x602A,
            // Read a C string pointer or BCPL pointer and determine the length in guest memory.
            0x6100, 0x00A6, 0x6700, 0xFF72, 0x2A44, 0x6024,
            0x6100, 0x009A, 0x6700, 0xFF66, 0xE58C, 0x2A44,
            0x7400, 0x141D, 0x6700, 0xFF5A, 0x4A35, 0x20FF,
            0x6618, 0x5342, 0x6014,
            0x4215, 0x4BEE, 0xFFF0, // Finish the numeric scratch string.
            0x204D, 0x74FF, 0x4A18, 0x6704, 0x51CA, 0xFFFA, 0x4682,
            // Apply the 16-bit limit and field width, then emit the field with live loop counters.
            0x4A45, 0x6704, 0xB445, 0x6202, 0x3A02,
            0x9C45, 0x6A02, 0x4246, 0x0803, 0, 0x6608, 0x6118, 0x6004,
            0x101D, 0x4E92, 0x51CD, 0xFFFA, 0x0803, 0,
            0x6700, 0xFF12, 0x6104, 0x6000, 0xFF0C,
            // Keep the padding subroutine frame visible to the callback.
            0x143C, 32, 0x0803, 1, 0x6716, 0x0C15, 45, 0x6606,
            0x101D, 0x5345, 0x4E92, 0x143C, 48, 0x6004, 0x1002,
            0x4E92, 0x51CE, 0xFFFA, 0x4E75,
            // Update the actual cursor slot after a successful word or longword fetch.
            0x0803, 2, 0x660E, 0x226F, 4, 0x3819, 0x2F49, 4, 0x48C4, 0x4E75,
            0x226F, 4, 0x2819, 0x2F49, 4, 0x4A84, 0x4E75,
            // Accumulate ASCII digits in a 32-bit register.
            0x7000, 0x7400, 0x1414, 0x0C02, 48, 0x6518, 0x0C02, 57, 0x6212,
            0x528C, 0xE388, 0x2200, 0xE588, 0xD081, 0x0402, 48, 0xD082,
            0x60E0, 0x4E75,
            // Emit the sign and decimal places, skipping leading zeroes.
            0x4A84, 0x6A06, 0x1AFC, 45, 0x4484, 0x7030, 0x41FA, 0x005A,
            0x2218, 0x6716, 0x7430, 0xB881, 0x6506, 0x9881, 0x5282, 0x60F6,
            0xB480, 0x67EC, 0x7000, 0x1AC2, 0x60E6, 0x7030, 0xD800, 0x1AC4, 0x4E75,
            // Rotate the selected word or longword to emit hexadecimal nibbles.
            0x4A84, 0x67F4, 0x4241, 0x7407, 0x0803, 2, 0x6604, 0x7403, 0x4844,
            0xE99C, 0x1004, 0x0200, 15, 0x6604, 0x4A41, 0x6710, 0x72FF,
            0x0C00, 10, 0x6502, 0x5E00, 0x0600, 48, 0x1AC0, 0x51CA, 0xFFE0, 0x4E75,
        ) . pack('N*', 1_000_000_000, 100_000_000, 10_000_000, 1_000_000, 100_000, 10_000, 1_000, 100, 10, 0);
    }
}

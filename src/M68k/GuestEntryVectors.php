<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for the exec.library memory-entry vectors. */
final class GuestEntryVectors
{
    public const int ALLOCATE = 0x500;
    public const int FREE = 0x5A0;

    public static function append(string $code): string
    {
        $code .= str_repeat("\x4A\xFC", intdiv(self::ALLOCATE - strlen($code), 2));
        $code .= pack(
            'n*',
            0x48E7, 0x3038, // Save D2/D3/A2-A4.
            0x2448, 0x7600,
            0x362A, 14,    // Read the template count.
            0x2003, 0xE788,
            0x0680, 0, 16, // Header plus eight bytes per entry.
            0x7201, 0x4841, // MEMF_CLEAR.
            0x4EAE, (-198) & 0xFFFF,
            0x2640, 0x2840, 0x4A80,
            0x660A,
            0x08C0, 31,    // Mark allocation failure in the returned requirements.
            0x4CDF, 0x1C0C,
            0x4E75,
            0x3743, 14,
            0x4A83, 0x672A, // Preserve support for an empty template.
            0x45EA, 16, 0x47EB, 16,
            0x7400, 0x2212, 0x202A, 4,
            0x2740, 4,     // Record length and skip allocation when zero.
            0x6708,
            0x4EAE, (-198) & 0xFFFF, 0x4A80,
            0x6710,        // Start rollback if a member fails.
            0x2680,
            0x508A, 0x508B, 0x5242, 0x5383,
            0x66E0, 0x200C, 0x60C4,
            0x5342, 0x6B0E, // Free completed members in reverse order.
            0x518B, 0x2253, 0x202B, 4,
            0x4EAE, (-210) & 0xFFFF,
            0x60EE,
            0x7000, 0x302C, 14, 0xE788, 0x0680, 0, 16,
            0x224C, 0x4EAE, (-210) & 0xFFFF,
            0x2012, 0x6096, // Reload the failed member's requirements.
        );
        $code .= str_repeat("\x4A\xFC", intdiv(self::FREE - strlen($code), 2));
        $code .= pack(
            'n*',
            0x48E7, 0x2030, // Save D2/A2-A3.
            0x2448, 0x47EA, 16,
            0x342A, 14,    // Use the low word as the member countdown.
            0x600E,
            0x2253, 0x202B, 4,
            0x6704, 0x4EAE, (-210) & 0xFFFF,
            0x508B, 0x51CA, 0xFFF0,
            0x7000, 0x302A, 14, 0xE788, 0x0680, 0, 16,
            0x224A, 0x4EAE, (-210) & 0xFFFF,
            0x4CDF, 0x0C04, 0x4E75,
        );

        return $code;
    }
}

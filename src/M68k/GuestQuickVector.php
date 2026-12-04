<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for the quick-interrupt profile's vector allocator. */
final class GuestQuickVector
{
    public const int START = 0xA00;
    public const int PUBLISHED = self::START + 52;

    public static function code(int $attentionOffset, int $unusedVector): string
    {
        return pack(
            'n*',
            // Restore A5 and select the active vector table with interrupts masked.
            0x2A49, 0x93C9, 0x007C, 0x0700,
            0x082E, 0, $attentionOffset + 1, 0x6704,
            0x4E7A, 0x9801, // MOVEC VBR,A1
            0x43E9, 0x0400, 0x203C, 0, 255,
            0x223C, $unusedVector >> 16, $unusedVector,
            // Scan downward until a slot still points to the unused-vector handler.
            0xB2A1, 0x57C8, 0xFFFC, 0x660C,
            0x0C40, 68, 0x6506,
            0x2288, 0x4E71, 0x4E73,
            0x7000, 0x4E73,
        );
    }
}

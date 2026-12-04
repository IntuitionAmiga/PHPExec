<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest memory cleanup for exec.library RemTask(). */
final class GuestTaskRemoval
{
    public const int START = 0x1500;
    public const int DETACH_EXTENSION = self::START + 28;
    public const int SHARE_MEMORY = self::START + 52;
    public const int UNLINK = self::START + 0x50;
    public const int UNMASK = self::START + 0x6A;

    public static function code(
        int $taskOffset,
        int $nestOffset,
        int $interruptNestOffset,
        int $memoryListOffset,
        int $returnAddress,
    ): string {
        return pack(
            'n*',
            // Mark the task removed and call the live FreeVec for its extension.
            0x2243, 0x137C, 6, 15, 0x0829, 3, 14, 0x670C,
            0x2F09, 0x2269, 34, 0x4EAE, -690, 0x225F, 0x4E71,
            // Hold the scheduler while a task frees its own memory.
            0xB3EE, $taskOffset, 0x6604, 0x522E, $nestOffset,
            // Cache the list endpoints before any allocation can be freed.
            0x41E9, $memoryListOffset, 0x2410, 0x671A, 0xB1E8, 8, 0x6714,
            0x4E71, 0x4290, 0x5888, 0x2808,
            // Cache the successor, then call the live FreeEntry.
            0x2042, 0x2410, 0x4EAE, -228, 0xB882, 0x66F4, 0x4EF8, $returnAddress,
            0,
            // Unlink the other task with delivery masked, then enter the cleanup path.
            0x4E71, 0x522E, $interruptNestOffset, 0x2243, 0x2051, 0x2269, 4,
            0x2288, 0x2149, 4, 0x532E, $interruptNestOffset, 0x6C02, 0x4E71, 0x6000, 0xFF92,
        );
    }
}

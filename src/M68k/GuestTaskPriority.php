<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest implementation of exec.library SetTaskPri(). */
final class GuestTaskPriority
{
    public const int START = 0x1400;
    public const int SYNC_PRIORITY = self::START + 14;
    public const int UNMASK = self::START + 70;

    public static function code(int $nestOffset, int $taskOffset, int $readyOffset, int $enqueue): string
    {
        return pack(
            'n*',
            // Mask delivery, then save and replace the priority byte.
            0x4E71, 0x522E, $nestOffset, 0x1F29, 9, 0x1340, 9, 0x4E71,
            // The current task reschedules directly. A waiting task stays put.
            0xB3EE, $taskOffset, 0x6726, 0x0C29, 3, 15, 0x6622,
            // Unlink a ready task and reinsert it at its new priority.
            0x2009, 0x2051, 0x2269, 4, 0x2288, 0x2149, 4, 0x2240,
            0x41EE, $readyOffset, 0x4EB8, $enqueue, 0xB3EE, $readyOffset, 0x6604,
            0x4EAE, -48,
            // Restore delivery before reloading the saved priority.
            0x532E, $nestOffset, 0x6C02, 0x4E71, 0x7000, 0x101F, 0x4E75,
        );
    }
}

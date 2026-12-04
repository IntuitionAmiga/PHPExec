<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest ColdReboot calls and restart handoff. */
final class GuestColdReboot
{
    public const int START = 0x2300;

    public static function code(int $entry, int $cacheOffset, int $supervisorOffset): string
    {
        return pack(
            'n*',
            0x7000, 0x72FF, 0x4EAE, -$cacheOffset,
            0x2A7C, ($entry >> 16) & 0xFFFF, $entry & 0xFFFF,
            0x4EAE, -$supervisorOffset,
            0x4AFC,
        );
    }
}

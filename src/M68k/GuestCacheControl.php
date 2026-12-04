<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest frame and Supervisor body for exec.library CacheControl(). */
final class GuestCacheControl
{
    public const int START = 0xB00;
    public const int APPLY = self::START + 48;

    public static function code(int $attentionOffset): string
    {
        return pack(
            'n*',
            0x48E7, 0x3804, 0x7600, 0x382E, $attentionOffset,
            0x0804, 1, 0x6710,
            // Keep the requested changes and flush both cache domains.
            0xC081, 0x0040, 0x0808, 0x4681,
            0x4BFA, 14, 0x4EAE, -30,
            0x2003, 0x4CDF, 0x201C, 0x4E75,
            // Read and update the executing CPU's instruction cache register.
            0x007C, 0x0700, 0x4E7A, 0x2002,
            0x4E71, 0x4E7B, 0x2002, 0x4E73,
        );
    }
}

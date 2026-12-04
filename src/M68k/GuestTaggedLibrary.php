<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for exec.library TaggedOpenLibrary(). */
final class GuestTaggedLibrary
{
    public const int START = 0x700;
    public const int TITLES = self::START + 66;
    private const array TAGS = [
        '', 'graphics', 'layers', 'intuition', 'dos', 'icon',
        'expansion', 'utility', 'keymap', 'gadtools', 'workbench',
    ];
    public static function hasTag(int $tag): bool
    {
        return isset(self::TAGS[$tag]);
    }

    public static function code(int $suffix, int $titles, int $oldOpenLibrary): string
    {
        $instructions = pack(
            'n*',
            // Select a prefix, build its full name on the stack, then try the old open path.
            0x41FA, 0x0052, 0x6142,
            0x4FEF, -24, 0x224F,
            0x12D8, 0x66FC, 0x5389, 0x41F8, $suffix, 0x12D8, 0x66FC,
            0x224F, 0x4EB8, $oldOpenLibrary, 0x4A80, 0x6618,
            // On a miss, use the same live name for the resident lookup and retry.
            0x224F, 0x4EAE, -96, 0x4A80, 0x670E,
            0x2240, 0x7200, 0x4EAE, -102,
            0x224F, 0x4EB8, $oldOpenLibrary, 0x4FEF, 24, 0x4E75,
            // Negative title tags share the byte scanner with the library prefix table.
            0x41F8, $titles, 0x4680,
            0x1218, 0x66FC, 0x51C8, 0xFFFA, 0x2008, 0x4E75,
        );
        $names = "\0" . implode("\0", self::TAGS) . "\0";

        return $instructions . str_pad($names, (strlen($names) + 1) & ~1, "\0");
    }
}

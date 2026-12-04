<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for the Exec low-memory registration vectors. */
final class GuestHandlerVectors
{
    public const int ADD = 0x600;
    public const int ADDED = self::ADD + 12;
    public const int REMOVE = self::ADD + 32;
    public const int UNLINK = self::REMOVE + 14;
    public const int UNLINKED = self::REMOVE + 26;

    public static function append(string $code, int $nestingOffset, int $enqueue, int $permit): string
    {
        $code = str_pad($code, self::ADD, "\0") . pack(
            'n*',
            // Publish through the protected enqueue path at the live ExecBase.
            0x41EE, GuestMemoryHandlers::LIST_OFFSET,
            0x522E, $nestingOffset,
            0x4EB8, $enqueue, 0x4E71,
            0x4EF8, $permit,
        );

        return str_pad($code, self::REMOVE, "\0") . pack(
            'n*',
            // Advance an active recovery cursor before removing its node.
            0x522E, $nestingOffset,
            0xB3EE, GuestMemoryHandlers::NEXT_OFFSET, 0x6604,
            0x2D51, GuestMemoryHandlers::NEXT_OFFSET,
            0x4E71, 0x2059, 0x2251, 0x2288, 0x2149, 4, 0x4E71,
            0x4EF8, $permit,
        );
    }
}

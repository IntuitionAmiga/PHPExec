<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest call sites for pooled allocations and releases. */
final class GuestPoolBacking
{
    public const int GROW_LARGE = 0x1D80;
    public const int GROW_SMALL = self::GROW_LARGE + 0x20;
    public const int RELEASE = self::GROW_LARGE + 0x50;
    public const int BAD_ADDRESS = self::GROW_LARGE + 0x58;
    public const int ALLOCATE_IN_PUDDLE = self::GROW_LARGE + 0x68;
    public const int DEALLOCATE_IN_PUDDLE = self::GROW_LARGE + 0x74;
    public const int DEALLOCATED = self::GROW_LARGE + 0x78;

    public static function code(
        int $largeLink,
        int $smallLink,
        int $restore,
        int $allocate,
        int $checkAllocation,
        int $deallocate,
    ): string {
        $large = pack(
            'n*',
            // Add the node and flag sizes before looking up the backing requirements.
            0x2002, 0x5080, 0x5880, 0x222A, 12, 0x4EAE, -684, 0x4A80,
            0x672E, 0x2240, 0x204A, 0x4EF8, $largeLink,
        );
        $code = str_pad($large, self::GROW_SMALL - self::GROW_LARGE, "\0") . pack(
            'n*',
            // Allocate an entire small puddle and its header through the live AllocVec.
            0x222A, 12, 0x202A, 16, 0x0680, 0, GuestPools::SMALL_NODE_HEADER,
            0x4EAE, -684, 0x4A80, 0x670A, 0x2640, 0x2240, 0x204A, 0x4EF8, $smallLink,
            0x4EF8, $restore,
        );

        return str_pad($code, self::RELEASE - self::GROW_LARGE, "\0") . pack(
            'n*',
            0x2240, 0x4EEE, -690, 0,
            // Call the live Alert vector with the caller's D7 saved below its return.
            0x2F07, 0x2E3C, 0x0100, 0x000F, 0x4EAE, -108, 0x2E1F, 0x4E75,
            0x2002, 0x4EB8, $allocate, 0x4EF8, $checkAllocation, 0,
            0x4EB8, $deallocate, 0x4E71,
        );
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest bodies for exec.library CreatePool() and DeletePool(). */
final class GuestPoolLifecycle
{
    public const int CREATE = 0x1D00;
    public const int SHARE = self::CREATE + 0x30;
    public const int DELETE = self::CREATE + 0x50;
    public const int FORGET_BACKING = self::DELETE + 0x12;
    public const int FORGET_POOL = self::DELETE + 0x24;

    public static function code(): string
    {
        $headerSize = 0x7000 | GuestPools::HEADER_SIZE;
        $creation = pack(
            'n*',
            // Validate the threshold and save the rounded puddle size and flags.
            0x91C8, 0xB282, 0x652C, 0x2F00, 0x7007, 0xD280, 0x4600, 0xC200, 0x2F01,
            0x7200, $headerSize, 0x4EAE, -198, 0x221F, 0x205F, 0x4A80, 0x6712,
            // Initialise the list and finish the header from the live registers.
            0xC188, 0x6110, 0x43E8, 12, 0x22C0, 0x22C1, 0x22C2, 0x4E71, 0x2008, 0x4E75,
            0x2148, 8, 0x5888, 0x4290, 0x2108, 0x4E75,
        );

        return str_pad($creation, self::DELETE - self::CREATE, "\0") . pack(
            'n*',
            // Save the caller's registers, then read the live list one link at a time.
            0x2008, 0x6726, 0x48E7, 0x2020, 0x2450, 0x2412, 0x670C, 0x224A, 0x2442,
            0x4E71, 0x4EAE, -690, 0x60F0,
            // Restore the caller's registers before releasing the pool header.
            0x224A, 0x5989, 0x4CDF, 0x0404, $headerSize, 0x4E71, 0x4EEE, -210, 0x4E75,
        );
    }
}

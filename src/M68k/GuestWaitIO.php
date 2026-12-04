<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for exec.library WaitIO() and DoIO(). */
final class GuestWaitIO
{
    public const int START = 0;
    public const int COMPLETE_QUICK = 8;
    public const int PORT_READY = 28;
    public const int UNLINK = 58;
    public const int UNLINKED = 70;
    public const int DO_IO = 0x80;
    public const int PIN_DRIVER = self::DO_IO + 14;
    public const int UNPIN_DRIVER = self::DO_IO + 20;

    public static function code(): string
    {
        $wait = pack(
            'n*',
            // Quick requests share the signed-error return but keep their queue links.
            0x0829, 0, 30, 0x6704,
            0x4E71, 0x604E,
            0x2F0A, 0x2449,
            0x206A, 14, 0x1228, GuestPorts::SIGNAL_BIT_OFFSET,
            0x7000, 0x03C0, 0x4E71,
            // Keep the completion test and unlink protected by interrupt nesting.
            0x33FC, 0x4000, 0x00DF, 0xF09A, 0x522E, 0x0126,
            0x0C2A, 7, 8, 0x6706,
            0x4EAE, -318, 0x60F2,
            // Both list writes use the live guest cursors before retiring the PHP view.
            0x224A, 0x4E71, 0x2059, 0x2251, 0x2288, 0x2149, 4, 0x4E71,
            0x532E, 0x0126, 0x6C08,
            0x33FC, 0xC000, 0x00DF, 0xF09A,
            0x224A, 0x245F,
            0x1029, 31, 0x4880, 0x48C0, 0x4E75,
        );
        $padding = str_repeat("\x4A\xFC", intdiv(self::DO_IO - strlen($wait), 2));
        $do = pack(
            'n*',
            // Validate and save the request before making the quick write.
            0x2F09, 0x137C, 1, 30,
            0x2F0E, 0x2C69, 20,
            0x4E71, 0x4EAE, -30, 0x4E71,
            0x2C5F, 0x225F,
            0x6000, -(self::DO_IO + 28), // Enter the stock WaitIO body.
        );

        return $wait . $padding . $do;
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for exec.library OpenDevice(). */
final class GuestOpenDevice
{
    public const int START = 0x400;
    public const int PIN_DRIVER = self::START + 80;
    public const int COMPLETE = self::START + 102;

    public static function code(int $timerName, int $inputName, int $nestingOffset, int $permit): string
    {
        return pack(
            'n*',
            // Save the request and driver's arguments, then resolve the two name tags.
            0x2F0A, 0x2449, 0x157C, 0xFF, 31, 0x48E7, 0xC000,
            0x2248, 0x2009, 0x6604, 0x43F8, $timerName,
            0x5380, 0x6604, 0x43F8, $inputName,
            // FindName may change A2 or any of the arguments saved on the stack.
            0x41EE, GuestModules::DEVICES - GuestExec::SYS_BASE,
            0x522E, $nestingOffset, 0x2F09, 0x4EAE, -276,
            0x225F, 0x2040, 0x2540, 20, 0x6704, 0x422A, 31,
            0x4CDF, 0x0003, 0x4A2A, 31, 0x6612,
            0x42AA, 24, 0x224A, 0x2F0E, 0x2C48,
            0x4E71, 0x4EAE, -GuestModules::OPEN, 0x2C5F,
            // Return the live IO_ERROR and clear IO_DEVICE only on failure.
            0x102A, 31, 0x4880, 0x48C0, 0x6704, 0x42AA, 20,
            0x4E71, 0x245F, 0x4EF8, $permit,
        );
    }
}

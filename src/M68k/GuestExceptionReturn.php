<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for task exception entry and return. */
final class GuestExceptionReturn
{
    public const int START = 0x2200;
    public const int DISCARD_FRAME = self::START + 10;
    public const int ENTRY = self::START + 0x40;
    public const int SAVED_ENTRY = self::ENTRY - 4;
    public const int TRACK_EXTENDED = self::ENTRY + 50;
    public const int TRACK_BASELINE = self::ENTRY + 62;
    public const int SELECT = self::START + 0xA0;
    public const int AFTER_USER = 0x23C0;
    public const int RETURN_BASELINE = 0x23D0;
    public const int RETURN_BASELINE_READY = self::RETURN_BASELINE + 14;
    public const int RETURN_EXTENDED = 0x23F0;
    public const int RETURN_EXTENDED_READY = self::RETURN_EXTENDED + 20;

    public static function code(int $launch, int $attention, int $current, int $nesting, int $return): string
    {
        return pack(
            'n*',
            // Select the launch entry before retiring the supervisor frame.
            0x286E, $launch, 0x082E, 0, $attention + 1, 0x4E71,
            0x6702, 0x548F, 0x5C8F,
            // Re-enable the returned signals before restoring the saved task state.
            0x266E, $current, 0x81AB, GuestTasks::SIG_EXCEPT,
            0x4E69, 0x2759, GuestTasks::FLAGS, 0x2749, 54,
            0x3D6B, GuestTasks::INTERRUPT_DISABLE_NEST, $nesting,
            0x4A2E, $nesting, 0x6B08, 0x33FC, 0x4000, 0x00DF, 0xF09A,
            0x4EF8, $return,
        );
    }

    public static function entry(int $nesting, int $attention, int $return): string
    {
        return pack(
            'n*',
            0x226B, 54, // Load tc_SPReg for a task entering from Dispatch.
            // Save state on the chosen user stack before releasing Wait's interrupt nesting.
            0x232B, GuestTasks::FLAGS, 0x4A2E, $nesting, 0x660C,
            0x532E, $nesting, 0x33FC, 0xC000, 0x00DF, 0xF09A,
            0x233C, 0, $return, 0x4E61,
            // Build the selected profile's supervisor frame and enter user code through RTE.
            0x082E, 0, $attention + 1, 0x6710,
            0x3F3C, 0x0020, 0x2F01, 0x4267, 0x226B, GuestTasks::EXCEPT_DATA, 0x4E71, 0x4E73,
            0x2F01, 0x4267, 0x226B, GuestTasks::EXCEPT_DATA, 0x4E71, 0x4E73,
        );
    }

    public static function select(int $nesting, int $return): string
    {
        return pack(
            'n*',
            // A missing handler consumes the request without changing either signal mask.
            0x08AB, 5, GuestTasks::FLAGS, 0x222B, GuestTasks::EXCEPT_CODE, 0x672A,
            0x33FC, 0x4000, 0x00DF, 0xF09A, 0x522E, $nesting,
            0x202B, GuestTasks::SIG_RECVD, 0xC0AB, GuestTasks::SIG_EXCEPT,
            0xB1AB, GuestTasks::SIG_EXCEPT, 0xB1AB, GuestTasks::SIG_RECVD,
            0x532E, $nesting, 0x6A08, 0x33FC, 0xC000, 0x00DF, 0xF09A,
            0x4EF8, $return,
        );
    }

    public static function afterUser(int $continuation, int $supervisor): string
    {
        return pack('n*', 0x2C78, 4, 0x4BF8, $continuation, 0x4EEE, -$supervisor);
    }

    public static function supervisorReturnFrame(int $return): string
    {
        $baseline = pack('n*', 0x4FEF, -6, 0x3E87, 0x2F7C, 0, $return, 2, 0x4E71, 0x4ED5);

        return str_pad($baseline, self::RETURN_EXTENDED - self::RETURN_BASELINE, "\0") . pack(
            'n*', 0x4FEF, -8, 0x3E87, 0x2F7C, 0, $return, 2, 0x3F7C, 0x20, 6, 0x4E71, 0x4ED5,
        );
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for the outgoing Exec task frame. */
final class GuestSwitch
{
    public const int START = 0x1E00;
    public const int SELECT_FRAME = self::START + 4;
    public const int CAPTURE_NESTING = self::START + 18;
    public const int NESTING_RESET = self::START + 42;
    public const int FRAME_SAVED = self::START + 54;
    public const int PUBLISH = self::START + 0x50;

    public static function code(int $nesting): string
    {
        return pack(
            'n*',
            // Open interrupt delivery while the task still owns its supervisor frame.
            0x027C, 0x2000, 0x4E71,
            // Save both register groups before restoring the Exec interrupt master.
            0x2F0D, 0x4E6D, 0x48E5, 0x00FE, 0x48E5, 0xFF00,
            0x4E71, 0x2C78, 4, 0x302E, $nesting, 0x3D7C, 0xFFFF, $nesting,
            0x33FC, 0xC000, 0x00DF, 0xF09A, 0x4E71,
            // Finish the saved frame after any interrupt released by the counter reset.
            0x2B5F, 52, 0x3B17, 0x2B2F, 2, 0x4E71,
            0x202D, 6, 0x2C6D, 62, 0x2A6D, 58, 0x4E73,
        );
    }

    public static function publication(int $current, int $launch, int $return): string
    {
        return pack(
            'n*',
            // Publish the outgoing frame before calling its task hook.
            0x286E, $launch, 0x266E, $current, 0x3740, GuestTasks::INTERRUPT_DISABLE_NEST,
            0x274D, 54, 0x082B, 6, GuestTasks::FLAGS, 0x6706, 0x2A6B, 66, 0x4E95,
            0x4EF8, $return,
        );
    }
}

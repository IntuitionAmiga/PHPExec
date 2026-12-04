<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for the entry that discards the outgoing context. */
final class GuestDispatch
{
    public const int START = 0x1F00;
    public const int HANDOFF = self::START + 10;
    public const int READ_READY = self::START + 0x0C;
    public const int SELECTED = self::START + 0x20;
    public const int UNLINK_READY = self::START + 0x60;
    public const int IDLE = self::START + 0x70;

    public static function code(int $launch, int $nesting, int $ready, int $return): string
    {
        return pack('n*',
            0x286E, $launch, 0x3D7C, 0xFFFF, $nesting, 0x4E71,
            0x41EE, $ready, 0x2650, 0x2013, 0x4EF8, $return,
        );
    }

    public static function selected(int $task, int $quantum, int $elapsed, int $flags, int $nesting, int $count, int $return): string
    {
        return pack(
            'n*',
            // Publish the selected task and quantum before reopening interrupt delivery.
            0x2D4B, $task, 0x3D6E, $quantum, $elapsed, 0x08AE, 6, $flags,
            0x177C, 2, 15, 0x3D6B, GuestTasks::INTERRUPT_DISABLE_NEST, $nesting,
            0x4A2E, $nesting, 0x6B08, 0x33FC, 0x4000, 0x00DF, 0xF09A,
            0x027C, 0x2000, 0x52AE, $count, 0x4EF8, $return,
        );
    }
    public static function unlinkReady(int $return): string
    {
        return pack('n*', 0x2080, 0x2240, 0x2348, 4, 0x4EF8, $return);
    }

    public static function idle(int $count, int $flags, int $return): string
    {
        return pack('n*', 0x52AE, $count, 0x08EE, 7, $flags, 0x4EF8, $return);
    }
}

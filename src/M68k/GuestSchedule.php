<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for the Exec scheduling decision. */
final class GuestSchedule
{
    public const int START = 0x1A00;
    public const int CHECK_CURRENT = self::START + 4;
    public const int MASK_INTERRUPTS = self::START + 10;
    public const int READY = self::START + 56;
    public const int EXCEPTION = self::START + 60;
    public const int RESCHEDULE = 0x1A50;
    public const int REQUEUE = 0x1A80;
    public const int REQUEUE_LINKED = self::REQUEUE + 14;

    public static function code(int $current, int $systemFlags, int $readyList): string
    {
        return pack(
            'n*',
            // Both entries use the same exception frame. ExitIntr has already saved the registers.
            0x48E7, 0xC0C6, 0x4E71, 0x226E, $current, 0x4E71,
            0x08AE, 7, $systemFlags, 0x0829, 5, GuestTasks::FLAGS, 0x6622,
            // Switch for an exception, a higher-priority head, or an expired quantum with a ready task.
            0x41EE, $readyList, 0xB1E8, 8, 0x671C, 0x2050,
            0x1228, 9, 0xB229, 9, 0x6E08,
            0x082E, 6, $systemFlags, 0x6708,
            0x4E71, 0x6044, 0x4E71, 0x6040,
            0x4CDF, 0x6303, 0x4E73,
        );
    }

    public static function rescheduleCode(int $systemFlags, int $taskNesting, int $interruptNesting, int $callSupervisor): string
    {
        return pack(
            'n*',
            // Return the previous attention state in D0's low byte.
            0x08EE, 7, $systemFlags, 0x56C0,
            0x4A2E, $taskNesting, 0x6C12,
            0x4A2E, $interruptNesting, 0x6D0E,
            // With interrupts masked, post a request for the first caller only.
            0x4A00, 0x6608, 0x33FC, 0x8004, 0x00DF, 0xF09C, 0x4E75,
            0x4EF8, $callSupervisor,
        );
    }

    public static function requeueCode(int $readyList, int $enqueue, int $switchTarget): string
    {
        return pack(
            'n*',
            // Link the running task and publish TS_READY before lowering the interrupt mask.
            0x41EE, $readyList, 0x4EB8, $enqueue, 0x137C, 3, 15, 0x4E71,
            0x027C, 0x2000, 0x4CDF, 0x2303,
            // Restore A6 and transfer to the live vector's address field with the frame intact.
            0x2F17, 0x2F6E, $switchTarget, 4, 0x2C5F, 0x4E75,
        );
    }
}

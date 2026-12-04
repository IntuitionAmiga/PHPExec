<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for the Exec interrupt vectors. */
final class GuestInterruptVectors
{
    public const int SET = 0x1600;
    public const int SET_PUBLISHED = self::SET + 54;
    public const int ADD = self::SET + 0x50;
    public const int ADDED = self::ADD + 32;
    public const int REMOVE = self::ADD + 0x40;
    private const int EXQUEUE = self::REMOVE + 0x50;
    public const int UNLINK = self::EXQUEUE + 2;
    public const int UNLINKED = self::EXQUEUE + 12;
    public const int CAUSE = 0x1700;
    public const int CAUSE_QUEUED = self::CAUSE + 58;
    public const int EXIT = 0x1760;

    public static function append(string $code, int $nestingOffset, int $enqueue): string
    {
        $mask = [0x33FC, 0x4000, 0x00DF, 0xF09A, 0x522E, $nestingOffset];
        $unmask = [0x532E, $nestingOffset, 0x6C08, 0x33FC, 0xC000, 0x00DF, 0xF09A];
        $code = str_pad($code, self::SET, "\0") . pack('n*', ...[
            // Select the slot in the caller's ExecBase, then mask delivery.
            0xC0FC, 12, 0x41EE, 0x54, 0xD0C0,
            ...$mask,
            // Publish the replacement node before dereferencing its fields.
            0x2028, 8, 0x2149, 8, 0x670E,
            0x2169, 14, 0, 0x2169, 18, 4, 0x6008,
            0x72FF, 0x2081, 0x2141, 4, 0x4E71,
            // Re-enable delivery only when the caller's nesting count permits.
            ...$unmask,
            0x4E75,
        ]);
        $code = str_pad($code, self::ADD, "\0") . pack('n*', ...[
            0x2F02, 0x2400, 0x2200,
            0xC0FC, 12, 0x41F6, 0x0054, 0x2050,
            ...$mask,
            0x4EB8, $enqueue, 0x4E71,
            0x303C, 0x8000, 0x05C0, 0x33C0, 0x00DF, 0xF09A,
            ...$unmask,
            0x241F, 0x4E75,
        ]);
        $code = str_pad($code, self::REMOVE, "\0") . pack('n*', ...[
            0x2F02, 0x2400,
            0xC0FC, 12, 0x41F6, 0x0054, 0x2050, 0x2208,
            ...$mask,
            0x6100, self::EXQUEUE - (self::REMOVE + 30),
            // Only the last removal clears this source's enable bit.
            0x2041, 0xB1E8, 8, 0x660A,
            0x7200, 0x05C1, 0x33C1, 0x00DF, 0xF09A,
            ...$unmask,
            0x241F, 0x4E75,
        ]);

        $code = str_pad($code, self::EXQUEUE, "\0") . pack(
            'n*',
            0x2059, 0x4E71, 0x2251, 0x2288, 0x2149, 4, 0x4E71, 0x4E75,
        );

        return str_pad($code, self::CAUSE, "\0") . pack('n*', ...[
            ...$mask,
            // Mark a new request pending before reading the priority.
            0x700B, 0xB029, 8, 0x6736, 0x1340, 8,
            0x1029, 9, 0x0240, 0x00F0, 0x4880, 0x41EE, 0x01D2, 0xD0C0,
            // Append in place so the interrupt does not have a list-call stack frame.
            0x5888, 0x2028, 4, 0x2149, 4, 0xC188, 0x48D1, 0x0101, 0x2089, 0x4E71,
            0x33FC, 0x8004, 0x00DF, 0xF09C, 0x08EE, 5, 0x0124,
            ...$unmask,
            0x4E71, 0x4E75,
        ]);
    }

    public static function exitCode(int $taskNestingOffset, int $schedule): string
    {
        return pack(
            'n*',
            // Restore ExecBase and decide whether the interrupted user task can be rescheduled.
            0x2C5F, 0x082F, 5, 24, 0x660C,
            0x4A2E, $taskNestingOffset, 0x6C06,
            0x4A6E, 0x0124, 0x6B06,
            // Reload the registers from the live exception stack and return.
            0x4CDF, 0x6303, 0x4E73,
            // Let lower-priority interrupts run before the scheduling decision.
            0x027C, 0x2000, 0x6000, $schedule - (self::EXIT + 34),
        );
    }
}

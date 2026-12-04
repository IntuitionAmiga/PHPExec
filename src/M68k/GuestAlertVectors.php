<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest stack frames and callbacks for recoverable exec.library Alert() calls. */
final class GuestAlertVectors
{
    public const int START = 0x2000;
    public const int ACCEPT = self::START + 4;
    public const int ENABLE = self::START + 0x12;
    public const int BANNER = self::START + 0x24;
    public const int VALIDATE_DISPLAY = self::START + 0x46;
    public const int CLEARED = self::START + 0x74;
    public const int RECOVERABLE = self::START + 0xE8;
    public const int OUT_OF_MEMORY = self::START + 0x108;
    public const int FAILURE = self::START + 0x128;
    public const int MESSAGE_SIZE = 200;
    public const int DISPLAY_STACK_SIZE = self::MESSAGE_SIZE + 20 + 4 + 24;
    public const int PUBLISH = 0x2420;
    public const int SAVE_ALERT = 0x2440;
    public const int VALIDATE_BASE = self::SAVE_ALERT + 18;
    public const int SAVE_TASK = 0x2460;
    public const int TASK_STORED = self::SAVE_TASK + 8;
    public const int STACK_PROBED = self::SAVE_TASK + 20;

    public static function code(int $nestOffset, int $alertOffset, int $timeoutOffset, int $intuitionTag, int $displayVector): string
    {
        $code = pack(
            'n*',
            // Save the caller's registers, display the alert, and inspect live interrupt nesting.
            0x48E7, 0xC0C6, 0x4E71, 0x610E, 0x4AAE, $nestOffset, 0x4CDF, 0x6303,
            0x6C02, 0x4E71, 0x4E75,
            // Allocate the display workspace and construct its three text runs.
            0x48E7, 0x2132, 0x4FEF, -self::MESSAGE_SIZE, 0x264F, 0x242E, $alertOffset,
            0x4E71, 0x6154, 0x41FA, 0x0076, 0x614E, 0x421B,
            0x41FA, 0x0096, 0x43EE, $alertOffset, 0x45FA, 0x004C, 0x4EAE, -522,
            // Open Intuition, display with the live timeout, and close it again.
            0x7000 | $intuitionTag, 0x4EBA, GuestTaggedLibrary::START - (self::VALIDATE_DISPLAY - 2),
            0x4E71, 0x226E, $timeoutOffset, 0x264E, 0x2C40,
            0x2002, 0x204F, 0x7228, 0x4EAE, -$displayVector, 0x2440, 0x224E, 0x2C4B, 0x4EAE, -414,
            0x4FEF, self::MESSAGE_SIZE, 0x42B8, 0, 0x70FF, 0x2D40, $alertOffset, 0x200A,
            0x4E71, 0x4CDF, 0x4C84, 0x4E75,
            // Copy a text run, or append one character for RawDoFmt.
            0x421B, 0x16D8, 0x66FC, 0x50DB, 0x4E75, 0x16C0, 0x4213, 0x4E75,
        );
        $code = str_pad($code, 0xA0, "\0") . "\xEA\x0FContinue with the left mouse button\0";
        $code = str_pad($code, 0xC8, "\0") . "\x8E\x1EError %04X %04X, task %08lX\0";
        $code = str_pad($code, self::RECOVERABLE - self::START, "\0") . "\x26\x0FRecoverable Exec alert\0";
        $code = str_pad($code, self::OUT_OF_MEMORY - self::START, "\0") . "\x26\x0FInsufficient memory\0";
        $code = str_pad($code, self::FAILURE - self::START, "\0") . "\x26\x0FExec failure\0";

        return str_pad($code, (strlen($code) + 1) & ~1, "\0");
    }

    public static function publication(int $alert): string
    {
        return pack('n*',
            0x41EE, $alert, 0x20C7, 0x208D, 0x6000, self::ACCEPT + 2 - (self::PUBLISH + 10),
        );
    }

    public static function saveAlert(int $marker): string
    {
        return pack('nNn*', 0x21FC, $marker, 0, 0x2A4F, 0x41F8, 0x100, 0x20C7, 0x208D, 0x4E71);
    }

    public static function saveTask(int $current): string
    {
        return pack(
            'n*',
            0x2A6E, $current, 0x21CD, 0x104, 0x4E71,
            // Confirm the current stack retains a value before calling any display code.
            0x203C, 0x51F0, 0xA17E, 0x2F00, 0xB09F, 0x4E71,
        );
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest frame and callbacks for exec.library AddTask(). */
final class GuestTaskCreation
{
    public const int START = 0x1480;
    public const int MASK = self::START + 0x50;
    public const int REGISTER = self::START + 0x5C;
    public const int PUBLISH = self::START + 0x66;
    public const int UNMASK = self::START + 0x6E;
    public const int DISPATCH = self::START + 0x7C;
    public const int INITIALISE = self::START + 0x100;

    public static function code(
        int $taskOffset,
        int $nestOffset,
        int $idOffset,
        int $interruptNestOffset,
        int $readyOffset,
        int $enqueue,
    ): string {
        return pack(
            'n*',
            // Mark the task as added and keep its extended-record flag.
            0x137C, 1, 15, 0x7208, 0xC329, 14, 0x673A,
            // Allocate an extension and recover the task pointer from the guest stack.
            0x7056, 0x223C, 1, 1, 0x2F09, 0x4EAE, -684, 0x225F, 0x2340, 34, 0x675A,
            // Store the parent, allocate an ID under Forbid and call the live Permit.
            0x2040, 0x216E, $taskOffset, 20, 0x522E, $nestOffset,
            0x52AE, $idOffset, 0x6808, 0x2D7C, 0, 1024, $idOffset,
            0x216E, $idOffset, 24, 0x4EAE, -138,
            0x6000, 0x00B6, // Initialise the task before linking it.
            0x41EE, $readyOffset, 0x4E71, 0x522E, $interruptNestOffset,
            0x137C, 3, 15, 0x4E71, 0x4EB8, $enqueue, 0x202E, $readyOffset, 0x4E71,
            // Compare the ready head after restoring interrupt delivery.
            0x532E, $interruptNestOffset, 0x6C02, 0x4E71,
            0x2F09, 0xB089, 0x6604, 0x4EAE, -48, 0x201F, 0x4E71, 0x4E75,
        );
    }

    public static function initialisation(int $signalAlloc, int $trapAlloc, int $trapCode, int $exceptCode, int $exitCode): string
    {
        return pack(
            'n*',
            // Inherit the signal and trap allocations, and clear the pending masks.
            0x7200, 0x337C, -1, 16, 0x236E, $signalAlloc, 18,
            0x2341, 22, 0x2341, 26, 0x2341, 30, 0x41E9, 34, 0x0829, 3, 14,
            0x6706, 0x2050, 0x41E8, 40, 0x4268, 2, 0x322E, $trapAlloc, 0x3081,
            // Use the live defaults for unset task handlers and finaliser.
            0x4AA9, 50, 0x6606, 0x236E, $trapCode, 50, 0x4AA9, 42, 0x6606, 0x236E, $exceptCode, 42,
            0x2069, 54, 0x210B, 0x6604, 0x20AE, $exitCode,
            // Build the first scheduling frame below the finaliser return address.
            0x720E, 0x42A0, 0x51C9, 0xFFFC, 0x4260, 0x210A, 0x2348, 54, 0x6000, 0xFEE0,
        );
    }
}

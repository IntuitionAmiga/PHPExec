<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for semaphore acquisition and the release-list walk. */
final class GuestSemaphoreVectors
{
    public const int RELEASE_LIST = 0x200;
    public const int ATTEMPT = self::RELEASE_LIST + 0x14;
    public const int ATTEMPT_SHARED = self::RELEASE_LIST + 0x30;
    public const int OBTAIN = 0x280;
    public const int OBTAIN_SHARED = self::OBTAIN + 0x36;
    public const int REQUEST_LINKED = self::OBTAIN + 0x78;
    public const int OBTAIN_RESUME = self::OBTAIN + 0x7A;
    public const int CALL_WAIT = self::OBTAIN + 0x8E;
    public const int RELEASE = 0x800;
    public const int RELEASE_HANDOFF = self::RELEASE + 0x2C;
    public const int RELEASE_AFTER_HANDOFF = self::RELEASE + 0x2E;
    public const int RELEASE_UNDERFLOW = self::RELEASE + 0x34;
    public const int RELEASE_AFTER_ALERT = self::RELEASE + 0x36;
    public const int CALL_RELEASE_ALERT = self::RELEASE + 0x3A;
    public const int AFTER_RELEASE_INIT = self::RELEASE + 0x50;
    public const int CALL_RELEASE_SIGNAL = self::RELEASE + 0x54;
    public const int CALL_RELEASE_REPLY = self::RELEASE + 0x5C;
    public const int RELEASE_UNLINK_HEAD = self::RELEASE + 0x64;
    public const int RELEASE_UNLINK_WAITER = self::RELEASE + 0x70;
    public const int OBTAIN_LIST = 0x880;
    public const int OBTAIN_LIST_START = self::OBTAIN_LIST + 0x12;
    public const int OBTAIN_LIST_PENDING = self::OBTAIN_LIST + 0x38;
    public const int OBTAIN_LIST_ACQUIRED = self::OBTAIN_LIST + 0x44;
    public const int OBTAIN_LIST_FINISH = self::OBTAIN_LIST + 0x4A;
    public const int OBTAIN_LIST_PERMIT = self::OBTAIN_LIST + 0x4C;
    public const int OBTAIN_LIST_SCAN = self::OBTAIN_LIST + 0x56;
    public const int RELEASE_DESTINATION = 0x2340;
    public const int RELEASE_CURSOR = 0x2350;
    public const int RELEASE_OWNER = 0x2360;
    public const int RELEASE_WAITER_FIELD = 0x2370;
    public const int RELEASE_BID_OWNER = 0x2378;
    public const int RELEASE_SHARED_BID_RESULT = 0x2380;
    public const int RELEASE_EXCLUSIVE_BID_RESULT = 0x238C;
    public const int RELEASE_TASK_OWNER = 0x23A0;
    public const int RELEASE_BID_TASK_OWNER = 0x23A8;
    public const int RELEASE_NEST_INCREMENT = 0x23B2;

    public static function destinationRead(): string
    {
        return pack('n*', 0x4A6A, GuestSemaphores::NEST_COUNT, 0x4EF8, GuestExec::RETURN_PC);
    }

    public static function cursorRead(): string
    {
        return pack('n*', 0x2013, 0x4EF8, GuestExec::RETURN_PC);
    }

    public static function ownerRead(): string
    {
        return pack('n*', 0x222A, GuestSemaphores::OWNER, 0x4EF8, GuestExec::RETURN_PC);
    }

    public static function candidateReads(): string
    {
        return pack('n*',
            0x2029, 8, 0x4EF8, GuestExec::RETURN_PC,
            0x2029, GuestSemaphoreMessage::RESULT, 0x4EF8, GuestExec::RETURN_PC,
        );
    }

    public static function bidResultStores(): string
    {
        return pack('n*',
            // Publish the semaphore address before clearing a shared bid's marker.
            0x234A, GuestSemaphoreMessage::RESULT, 0x2340, 8, 0x4EF8, GuestExec::RETURN_PC,
            0x234A, GuestSemaphoreMessage::RESULT, 0x4EF8, GuestExec::RETURN_PC,
        );
    }

    public static function lockGrantStores(): string
    {
        return pack('n*',
            0x2549, GuestSemaphores::OWNER, 0x4EF8, GuestExec::RETURN_PC,
            0x2569, GuestSemaphoreMessage::RESULT, GuestSemaphores::OWNER, 0x4EF8, GuestExec::RETURN_PC,
            0x526A, GuestSemaphores::NEST_COUNT, 0x4EF8, GuestExec::RETURN_PC,
        );
    }

    public static function image(int $nestOffset, int $permit): string
    {
        return pack(
            'n*',
            // Save D2, read the current node's successor, and call the live release vector.
            0x2F02, 0x2410,
            0x2042, 0x2410, 0x6706,
            0x4EAE, -570, 0x60F4,
            0x241F, 0x4E75,
            // Exclusive attempt: record the caller as owner on the idle path.
            0x202E, GuestExec::THIS_TASK - GuestExec::SYS_BASE,
            0x522E, $nestOffset, 0x5268, GuestSemaphores::QUEUE_COUNT,
            0x6606, 0x2140, GuestSemaphores::OWNER, 0x601E,
            0xB0A8, GuestSemaphores::OWNER, 0x6718, 0x6020,
            // Shared attempt: allow an idle lock, a shared owner, or the same exclusive owner.
            0x522E, $nestOffset, 0x5268, GuestSemaphores::QUEUE_COUNT, 0x670C,
            0x2028, GuestSemaphores::OWNER, 0x6706,
            0xB0AE, GuestExec::THIS_TASK - GuestExec::SYS_BASE, 0x660A,
            0x5268, GuestSemaphores::NEST_COUNT, 0x7001, 0x4EF8, $permit,
            0x5368, GuestSemaphores::QUEUE_COUNT, 0x7000, 0x4EF8, $permit,
        );
    }

    public static function appendObtain(string $code, int $nestOffset, int $permit, int $addTail): string
    {
        $thisTask = GuestExec::THIS_TASK - GuestExec::SYS_BASE;
        $singleSignalByte = GuestTasks::SIG_RECVD + 3;
        $queue = GuestSemaphores::QUEUE_COUNT;
        $owner = GuestSemaphores::OWNER;
        $nest = GuestSemaphores::NEST_COUNT;

        return str_pad($code, self::OBTAIN, "\0") . pack(
            'n*',
            // Exclusive obtain checks whether the existing owner is the caller.
            0x522E, $nestOffset, 0x5268, $queue, 0x6724,
            0x2F09, 0x226E, $thisTask, 0xB3E8, $owner, 0x6714,
            0x48E7, 0xC080, 0x4FEF, -GuestSemaphores::REQUEST_SIZE, 0x2F49, 8,
            0x08A9, 4, $singleSignalByte, 0x6042,
            0x225F, 0x6058, 0x216E, $thisTask, $owner, 0x6050,
            // Shared obtain can also nest on an exclusive lock held by this task.
            0x522E, $nestOffset, 0x5268, $queue, 0x6746,
            0x4AA8, $owner, 0x6740,
            0x48E7, 0xC0C0, 0x222E, $thisTask, 0xB2A8, $owner, 0x6606,
            0x5268, $nest, 0x6024,
            0x4FEF, -GuestSemaphores::REQUEST_SIZE, 0x2241, 0x08A9, 4, $singleSignalByte,
            0x5289, 0x2F49, 8,
            // Link the stack request with stock AddTail before handing it to the scheduler.
            0x41E8, GuestSemaphores::WAIT_QUEUE, 0x224F, 0x4EB8, $addTail,
            0x7010, 0x4E71,
            0x4FEF, GuestSemaphores::REQUEST_SIZE, 0x4CDF, 0x0303, 0x4EF8, $permit,
            0x5268, $nest, 0x4EF8, $permit,
            // The real Wait call adds one return slot above the request.
            0x4EAE, -318, 0x4EF8, GuestExec::RETURN_PC,
        );
    }

    public static function appendRelease(string $code, int $nestOffset, int $permit, int $initialise): string
    {
        return str_pad($code, self::RELEASE, "\0") . pack(
            'n*',
            // Decrement the nest count first; only the last hold clears the owner.
            0x522E, $nestOffset, 0x5368, GuestSemaphores::NEST_COUNT,
            0x6B2A, 0x6708, 0x5368, GuestSemaphores::QUEUE_COUNT, 0x4EF8, $permit,
            0x42A8, GuestSemaphores::OWNER, 0x5368, GuestSemaphores::QUEUE_COUNT, 0x6DF2,
            // Keep the caller frame live while PHP reconciles the waiter grants.
            0x48E7, 0xC0F0, 0x2448, 0x41EA, GuestSemaphores::WAIT_QUEUE,
            0x2250, 0x2011, 0x4E71,
            0x4CDF, 0x0F03, 0x60DC,
            0x4E71, 0x205F, 0x60D6,
            0x2F08, 0x2F07,
            0x2E3C, 0x0100, 0x0008, // AN_SemCorrupt
            0x4EAE, -GuestExec::ALERT_OFFSET, 0x2E1F, 0x2057,
            0x4EB8, $initialise, 0x4EF8, GuestExec::RETURN_PC,
            0x4EAE, -324, 0x4EF8, GuestExec::RETURN_PC,
            0x4EAE, -378, 0x4EF8, GuestExec::RETURN_PC,
            // Write the queue head before repairing the successor's predecessor.
            0x2080, 0xC189, 0x2348, 4, 0x4EF8, GuestExec::RETURN_PC,
            // The scan already loaded the successor into A3.
            0x2069, 4, 0x208B, 0x2748, 4, 0x4EF8, GuestExec::RETURN_PC,
        );
    }

    public static function appendObtainList(string $code, int $nestOffset, int $permit, int $addTail): string
    {
        $queue = GuestSemaphores::QUEUE_COUNT;
        $owner = GuestSemaphores::OWNER;
        $nest = GuestSemaphores::NEST_COUNT;

        return str_pad($code, self::OBTAIN_LIST, "\0") . pack(
            'n*',
            // Save the caller frame and remember only the holds acquired by this invocation.
            0x48E7, 0x2030, 0x7200, 0x246E, GuestExec::THIS_TASK - GuestExec::SYS_BASE,
            0x522E, $nestOffset, 0x2648, 0x2413, 0x4E71,
            0x2242, 0x2411, 0x672E, 0x5269, $queue, 0x671C,
            0xB5E9, $owner, 0x671A, 0x234A, GuestSemaphores::MULTIPLE_LINK + 8,
            0x41E9, GuestSemaphores::WAIT_QUEUE, 0x43E9, GuestSemaphores::MULTIPLE_LINK,
            0x4EB8, $addTail, 0x7201, 0x4E71, 0x60D8,
            0x234A, $owner, 0x5269, $nest, 0x4E71, 0x60CC,
            0x4A81, 0x4E71, 0x4EB8, $permit, 0x4CDF, 0x0C04, 0x4E75,
            // Recheck the live owner and successor after each Wait callback.
            0x2413, 0x2642, 0x2413, 0x671A, 0xB5EB, $owner, 0x660C,
            0x4A6B, $nest, 0x66EE, 0x526B, $nest, 0x60E8,
            0x7010, 0x4EAE, -318, 0x60E6, 0x4EF8, GuestExec::RETURN_PC,
        );
    }

}

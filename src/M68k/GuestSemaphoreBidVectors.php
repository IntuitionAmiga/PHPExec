<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for exec.library Procure() and Vacate(). */
final class GuestSemaphoreBidVectors
{
    public const int PROCURE = 0x1800;
    public const int GRANTED = self::PROCURE + 0x36;
    public const int QUEUE_BID = self::PROCURE + 0x4A;
    public const int VACATE = self::PROCURE + 0x70;
    public const int VACATE_RETAIN = self::VACATE + 0x14;
    public const int VACATE_RELEASE = self::VACATE + 0x24;
    public const int VACATE_REPLY = self::VACATE + 0x40;
    public const int VACATE_DONE = self::VACATE + 0x46;

    public static function append(string $code, int $nesting, int $addTail, int $permit): string
    {
        $code = str_pad($code, self::PROCURE, "\0") . pack(
            'n*',
            // Check the list tail, then publish the requester and its mode.
            0x4AA8, GuestSemaphores::WAIT_QUEUE + 4, 0x664E,
            0x202E, GuestExec::THIS_TASK - GuestExec::SYS_BASE,
            0x2340, GuestSemaphoreMessage::RESULT, 0x2229, 10, 0x2341, 8,
            0x6702, 0x7000,
            0x522E, $nesting, 0x5268, GuestSemaphores::QUEUE_COUNT, 0x661C,
            0x2140, GuestSemaphores::OWNER,
            // Commit the hold before the reply.
            0x2348, GuestSemaphoreMessage::RESULT, 0x7000, 0x2340, 8,
            0x5268, GuestSemaphores::NEST_COUNT, 0x4E71,
            0x4EAE, (-378) & 0xFFFF, 0x4EF8, $permit,
            // A different owner leaves the bid on the live wait queue.
            0xB0A8, GuestSemaphores::OWNER, 0x67E2, 0x41E8, GuestSemaphores::WAIT_QUEUE,
            0x4E71, 0x4EB8, $addTail, 0x4EF8, $permit,
            // The obsolete layout alerts through live A6, with the caller's D7 on the stack.
            0x2F07, 0x2E3C, 0x8100, 0x0010,
            0x4EAE, (-108) & 0xFFFF, 0x2E1F, 0x4E75,
        );

        return str_pad($code, self::VACATE, "\0") . pack(
            'n*',
            0x2028, GuestSemaphores::WAIT_QUEUE + 4, 0x66DE,
            0x2340, GuestSemaphoreMessage::RESULT, 0x2340, 8,
            0x522E, $nesting, 0x2209, 0x4E71,
            // Search the live links. A missing bid goes to ReleaseSemaphore.
            0x2028, GuestSemaphores::WAIT_QUEUE, 0xB280, 0x670E,
            0x2240, 0x2011, 0x66F6, 0x4E71,
            0x4EAE, (-570) & 0xFFFF, 0x601A,
            // Withdraw a pending bid and preserve its original message address for ReplyMsg.
            0x5368, GuestSemaphores::QUEUE_COUNT,
            0x2241, 0x2051, 0x2269, 4, 0x2288, 0x2149, 4,
            0x2241, 0x4E71, 0x4EAE, (-378) & 0xFFFF,
            0x4E71, 0x4EF8, $permit,
        );
    }
}

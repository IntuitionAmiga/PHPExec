<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest implementations of the child-task vectors. */
final class GuestChildVectors
{
    public const int STATUS = 0x1000;
    public const int WAIT = self::STATUS + 0x0E;
    public const int FREE = self::STATUS + 0x12;
    public const int ORPHAN = self::STATUS + 0x32;

    public static function code(int $thisTaskOffset): string
    {
        return pack(
            'n*',
            // ChildStatus keeps the search cursor in A1 and returns the status in D0.
            0x2200, 0x6144, 0x6704, 0x7004, 0x4E75, 0x7002, 0x4E75,
            // ChildWait returns immediately with flags set from the ID.
            0x2200, 0x4E75,
            // ChildFree saves A2 and calls the live FreeVec for each allocation.
            0x2F0A, 0x2200, 0x6130, 0x6714, 0x2440, 0x202A, 48, 0x2240, 0x6704,
            0x4EAE, -690, 0x224A, 0x4EAE, -690, 0x245F, 0x4E75,
            // ChildOrphan unlinks one record without changing its own fields.
            0x2200, 0x673E, 0x6110, 0x670C, 0x2051, 0x2269, 4, 0x2288, 0x2149, 4, 0x4E75,
            // Search the current task's extended child list through the caller's ExecBase.
            0x226E, $thisTaskOffset, 0x0829, 3, 14, 0x671C, 0x2029, 34, 0x6716,
            0x2240, 0x2029, 28, 0x2240, 0x2011, 0x670A, 0xB2A9, 24, 0x66F4,
            0x2009, 0x4E75, 0x7000, 0x4E75,
            // Clear each parent pointer before resetting the list header.
            0x226E, $thisTaskOffset, 0x0829, 3, 14, 0x6732, 0x2029, 34, 0x672A,
            0x2240, 0x2029, 28, 0x2240, 0x2011, 0x6706, 0x42A9, 20, 0x60F4,
            0x226E, $thisTaskOffset, 0x2269, 34, 0x43E9, 28, 0x2349, 8,
            0x42A9, 4, 0x5889, 0x2309, 0x4E75, 0x7000, 0x4E75,
        );
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest header preparation and protected insertion for exec.library AddMemList(). */
final class GuestAddMemList
{
    public const int START = 0x1C00;
    public const int PREPARED = self::START + 8;
    public const int REGISTERED = self::START + 0x12;

    public static function code(int $listOffset, int $nestOffset, int $enqueue, int $permit): string
    {
        return pack(
            'n*',
            // Prepare the header, then insert it in the caller's memory list under Forbid.
            0x6116, 0x2248, 0x41EE, $listOffset, 0x4E71, 0x522E, $nestOffset, 0x4EB8, $enqueue,
            0x4E71, 0x4EF8, $permit,
            0x4290, 0x42A8, 4, 0x117C, 10, 8, 0x1142, 9, 0x2149, 10, 0x3141, GuestMemoryHeader::ATTRIBUTES,
            // Align the end down and the first free byte up to an eight-byte boundary.
            0x2208, 0xD280, 0x0281, 0xFFFF, 0xFFF8, 0x43E8, GuestMemoryHeader::SIZE + 7,
            0x2009, 0x0280, 0xFFFF, 0xFFF8, 0x2240, 0x2001, 0x9089,
            // Write the bounds and the single free chunk.
            0x2149, GuestMemoryHeader::FIRST_CHUNK, 0x2149, GuestMemoryHeader::LOWER,
            0x2141, GuestMemoryHeader::UPPER, 0x2140, GuestMemoryHeader::FREE,
            0x4291, 0x2340, GuestMemoryHeader::CHUNK_BYTES, 0x4E75,
        );
    }
}

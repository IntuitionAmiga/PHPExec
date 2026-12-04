<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\M68k\GuestMemoryHeader;
use PHPExec\M68k\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(GuestMemoryHeader::class)]
#[CoversClass(Memory::class)]
final class GuestMemoryHeaderTest extends TestCase
{
    public function testAllocateRoundsAndDeallocateCoalescesBothNeighbours(): void
    {
        $memory = new Memory(0x2100);
        $headers = new GuestMemoryHeader($memory);
        $header = $memory->reserve(32);
        $region = $memory->reserve(48);
        $memory->write($header + 16, pack('N*', $region, $region, $region + 48, 48));
        $memory->write($region, pack('N*', 0, 48));

        self::assertSame($region, $headers->allocate($header, 15));
        self::assertSame($region + 16, $headers->allocate($header, 16));
        self::assertSame(16, $memory->readLong($header + 28));
        self::assertSame(0, $headers->allocate($header, 17));

        $headers->deallocate($header, $region, 15);
        $headers->deallocate($header, $region + 16, 16);

        self::assertSame(48, $memory->readLong($header + 28));
        self::assertSame($region, $memory->readLong($header + 16));
        self::assertSame(0, $memory->readLong($region));
        self::assertSame(48, $memory->readLong($region + 4));
    }

    public function testDeallocateCanExtendAPrivateFreeListWithoutChangingItsBounds(): void
    {
        $memory = new Memory(0x2100);
        $headers = new GuestMemoryHeader($memory);
        $header = $memory->reserve(32);
        $region = $memory->reserve(48);
        $headers->initialise($header, $region + 16, $region + 32, 0);

        self::assertSame(0, $headers->deallocate($header, $region + 3, 9));
        self::assertSame(0, $headers->deallocate($header, $region + 32, 16));
        self::assertSame($region + 16, $memory->readLong($header + 20));
        self::assertSame($region + 32, $memory->readLong($header + 24));
        self::assertSame($region, $headers->allocate($header, 48));
    }

    #[TestWith([false], 'release a remote block')]
    #[TestWith([true], 'allocate beyond the split')]
    public function testSystemHeapKeepsGuestChunkBoundaries(bool $allocate): void
    {
        $memory = new Memory(0x2100);
        $memory->installMemList(0x1000);
        $header = $memory->readLong(0x1000);
        $first = $memory->allocate(32);
        $memory->allocate(8);
        $remote = $memory->allocate(8);
        $memory->release($first);
        $next = $memory->readLong($first);
        $memory->write($first, pack('N*', $first + 16, 16, 0, 0, $next, 16));

        if ($allocate) {
            self::assertSame($remote + 8, $memory->allocate(24));
        } else {
            $memory->release($remote);
        }

        self::assertSame($first, $memory->readLong($header + GuestMemoryHeader::FIRST_CHUNK));
        self::assertSame($first + 16, $memory->readLong($first));
        self::assertSame(16, $memory->readLong($first + 4));
        self::assertSame(16, $memory->readLong($first + 20));
        self::assertSame($remote + ($allocate ? 32 : 0), $memory->readLong($first + 16));
    }
}

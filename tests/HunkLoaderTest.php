<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\M68k\HunkLoader;
use PHPExec\M68k\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(HunkLoader::class)]
#[CoversClass(Memory::class)]
final class HunkLoaderTest extends TestCase
{
    public function testLongRelocationTargetsBssAndKeepsTheAddend(): void
    {
        $memory = new Memory(0x2010);
        $memory->write(0x2008, str_repeat("\xff", 8));
        $binary = pack('N*', 1011, 0, 2, 0, 1, 1, 2, 1001, 1, 4, 1004, 1, 1, 0, 0, 1010, 1003, 2, 1010);

        $segments = new HunkLoader($binary)->load($memory);

        self::assertSame([0x2000, 0x2008], $segments);
        self::assertSame(0x200C, $memory->readLong($segments[0]));
        self::assertSame(str_repeat("\0", 8), $memory->read($segments[1], 8));
    }

    public function testBadRelocationReleasesAllReservedSegments(): void
    {
        $memory = new Memory(0x2010);
        $binary = pack('N*', 1011, 0, 2, 0, 1, 1, 2, 1001, 1, 0, 1004, 1, 1, 4, 0, 1010, 1003, 2, 1010);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('outside its source segment');
        try {
            new HunkLoader($binary)->load($memory);
        } finally {
            self::assertSame(0x2000, $memory->allocate(16));
        }
    }

    #[TestWith([1015])]
    #[TestWith([1020])]
    public function testShortRelocationAcceptsBothExecutableTags(int $tag): void
    {
        $memory = new Memory(0x2010);
        $binary = pack('N*', 1011, 0, 2, 0, 1, 1, 2, 1001, 1, 4, $tag)
            . pack('n*', 1, 1, 0, 0)
            . pack('N*', 1010, 1003, 2, 1010);

        $segments = new HunkLoader($binary)->load($memory);

        self::assertSame([0x2000, 0x2008], $segments);
        self::assertSame(0x200C, $memory->readLong($segments[0]));
    }
}

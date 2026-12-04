<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\M68k\GuestLibraryLayout;
use PHPExec\M68k\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GuestLibraryLayout::class)]
#[UsesClass(Memory::class)]
final class GuestLibraryLayoutTest extends TestCase
{
    public function testMakeFunctionsWritesAbsoluteAndRelativeTablesBelowTheBase(): void
    {
        $memory = new Memory(0x2100);
        $layout = new GuestLibraryLayout($memory);
        $memory->write(0x2000, pack('N*', 0x9000, 0xA000, 0xFFFFFFFF));
        $memory->write(0x2010, pack('n*', 0x20, 0xFFE0, 0xFFFF));

        self::assertSame(12, $layout->makeFunctions(0x2040, 0x2000, 0));
        self::assertSame(pack('nNnN', 0x4EF9, 0xA000, 0x4EF9, 0x9000), $memory->read(0x2034, 12));
        self::assertSame(12, $layout->makeFunctions(0x2040, 0x2010, 0x9000));
        self::assertSame(pack('nNnN', 0x4EF9, 0x8FE0, 0x4EF9, 0x9020), $memory->read(0x2034, 12));
    }

    public function testMakeFunctionsReadsOverlappingTargetsAfterEachWrite(): void
    {
        $memory = new Memory(0x2100);
        $layout = new GuestLibraryLayout($memory);
        $memory->write(0x2000, pack('N*', 0x12345678, 0xFFFFFFFF, 0xFFFFFFFF));

        self::assertSame(12, $layout->makeFunctions(0x2008, 0x2000, 0));
        self::assertSame(pack('nNnN', 0x4EF9, 0x12345678, 0x4EF9, 0x12345678), $memory->read(0x1FFC, 12));
    }

    public function testInitStructClearsStorageAndDecodesOffsetsAndRepeats(): void
    {
        $memory = new Memory(0x2100);
        $layout = new GuestLibraryLayout($memory);
        $memory->write(0x2000, pack('H*', 'e000000341006242d000000a12340000'));
        $memory->write(0x2040, str_repeat('x', 16));

        $layout->initStruct(0x2000, 0x2040, 16);

        self::assertSame("\0\0\0ABBB\0\0\0\x12\x34\0\0\0\0", $memory->read(0x2040, 16));
    }

    #[TestWith(['00', 0, 0, 1, 0x78900000, 0xABCD9876, 0x14, '0000'], 'empty table')]
    #[TestWith(['0100aabbccdd1122334400', 0, 8, 11, 0x78900000, 0x12002, 4, 'aabbccdd11223344'], 'long copy')]
    #[TestWith(['11001234567800', 0, 4, 7, 0x78900000, 0x12002, 4, '12345678'], 'word copy')]
    #[TestWith(['21aabb0000', 0, 2, 5, 0x10000, 0xABCDFFD6, 4, 'aabb'], 'byte copy')]
    #[TestWith(['4100aabbccdd00', 0, 8, 7, 0x78900000, 0xAABBCCDD, 4, 'aabbccddaabbccdd'], 'long repeat')]
    #[TestWith(['5100123400', 0, 4, 5, 0x78900000, 0x11234, 4, '12341234'], 'word repeat')]
    #[TestWith(['64ee00', 0, 5, 3, 0x78900000, 0xABCDFFEE, 0x14, 'eeeeeeeeee'], 'byte repeat with extend set')]
    #[TestWith(['61ee62ab00', 1, 5, 5, 0x78900000, 0xABCDFFAB, 4, 'eeeeababab'], 'byte repeats at odd addresses')]
    #[TestWith(['a108aabb00', 0, 10, 5, 0x10000, 0xFFD6, 4, '0000787878787878aabb'], 'byte destination')]
    #[TestWith(['d000000a123400', 0, 12, 7, 0x78900000, 0x12004, 4, '000078787878787878781234'], 'long destination')]
    #[TestWith(['3500', 0, 0, 1, 0x78900005, 0xABCDFFFE, 0x10, '0000'], 'reserved command')]
    #[TestWith(['b00800', 0, 8, 2, 0x78900000, 0xFFFE, 4, '0000'], 'reserved command with destination')]
    public function testInitStructExposesRegisterStateAtEndOfTable(
        string $encoded,
        int $offset,
        int $written,
        int $consumed,
        int $d0,
        int $d1,
        int $ccr,
        string $expected,
    ): void {
        $memory = new Memory(0x24000);
        $layout = new GuestLibraryLayout($memory);
        $table = 0x12000 + $offset;
        $base = 0x23000;
        $memory->write($table, pack('H*', $encoded));
        $memory->write($base, str_repeat('x', 16));

        $registers = $layout->initStruct($table, $base, 0x78900003, 0xABCD9876);

        self::assertSame(['a0' => $base + $written, 'a1' => $table + $consumed, 'd0' => $d0, 'd1' => $d1, 'ccr' => $ccr], $registers);
        self::assertSame(str_pad($expected, 32, '78'), bin2hex($memory->read($base, 16)));
    }
}

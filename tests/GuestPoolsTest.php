<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\M68k\GuestPools;
use PHPExec\M68k\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GuestPools::class)]
#[UsesClass(Memory::class)]
final class GuestPoolsTest extends TestCase
{
    public function testReleasingAMiddleRangeRetainsOnlyTheOwnedEnds(): void
    {
        $pools = new GuestPools(new Memory(0x3000));
        $pools->recordAllocation(0x2000, 0x2100, 0x2200, 24);

        $pools->releaseRange(0x2000, 0x2100, 0x2208, 8);

        self::assertTrue($pools->contains(0x2200, 8));
        self::assertFalse($pools->contains(0x2208, 8));
        self::assertTrue($pools->contains(0x2210, 8));

        $pools->recordAllocation(0x2000, 0x2100, 0x2208, 8);
        self::assertTrue($pools->contains(0x2208, 8));
    }
}

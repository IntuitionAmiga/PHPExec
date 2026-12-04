<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\M68k\GuestLists;
use PHPExec\M68k\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GuestLists::class)]
#[UsesClass(Memory::class)]
final class GuestListsTest extends TestCase
{
    public function testQueuePreservesFifoOrderForMatchingPrioritiesAndRepairsSentinels(): void
    {
        $memory = new Memory(0x2100);
        $lists = new GuestLists($memory);
        $list = $memory->reserve(14);
        $low = $memory->reserve(14);
        $first = $memory->reserve(14);
        $second = $memory->reserve(14);
        $lists->initialise($list);
        $memory->writeByte($low + 9, -1);
        $lists->enqueue($list, $low);
        $lists->enqueue($list, $first);
        $lists->enqueue($list, $second);

        self::assertSame($first, $lists->removeHead($list));
        self::assertSame($low, $lists->removeTail($list));
        self::assertSame($second, $lists->removeHead($list));
        self::assertSame(0, $lists->removeTail($list));
        self::assertSame($list + 4, $memory->readLong($list));
        self::assertSame($list, $memory->readLong($list + 8));
    }

    public function testInsertAcceptsBothSentinelsAndFindNameWalksGuestNodes(): void
    {
        $memory = new Memory(0x2100);
        $lists = new GuestLists($memory);
        $list = $memory->reserve(14);
        $first = $memory->reserve(14);
        $second = $memory->reserve(14);
        $name = $memory->reserve(7);
        $memory->write($name, "second\0");
        $memory->writeLong($second + 10, $name);
        $lists->initialise($list);
        $lists->insert($list, $second, $list + 4);
        $lists->insert($list, $first, 0);

        self::assertSame($first, $memory->readLong($list));
        self::assertSame($second, $lists->findName($list, 'second'));
        $lists->remove($second);
        self::assertSame(0, $lists->findName($list, 'second'));
        self::assertSame($first, $memory->readLong($list + 8));
    }
}

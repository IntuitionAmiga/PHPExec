<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\M68k\GuestTasks;
use PHPExec\M68k\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GuestTasks::class)]
#[UsesClass(Memory::class)]
final class GuestTasksTest extends TestCase
{
    public function testTakingAMemoryListClearsTheHeadBeforeItsBlocksCanBeReused(): void
    {
        $memory = new Memory(0x2200);
        $tasks = new GuestTasks($memory);
        $task = $memory->reserve(GuestTasks::RECORD_SIZE);
        $list = $task + 74;
        $node = $memory->reserve(24);
        $block = $memory->reserve(16);
        $memory->writeLong($list, $node);
        $memory->writeLong($node, $list + 4);
        $memory->writeWord($node + 14, 1);
        $memory->writeLong($node + 16, $block);
        $memory->writeLong($node + 20, 16);

        self::assertSame([$node => 24, $block => 16], $tasks->takeMemoryEntries($task));
        self::assertSame(0, $memory->readLong($list));
        self::assertSame([], $tasks->memoryEntries($task));
    }
}

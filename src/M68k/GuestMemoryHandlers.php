<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use PHPExec\Task;

/** @internal The guest low-memory handler list and the active recovery pass. */
final class GuestMemoryHandlers
{
    public const int LIST_OFFSET = 0x268;
    public const int NEXT_OFFSET = 0x274;
    private const int LIST = GuestExec::SYS_BASE + self::LIST_OFFSET;
    private const int RECORD_SIZE = 22;

    private readonly GuestLists $lists;
    /** @var array<int, Task> Active recovery owners keyed by ExecBase. */
    private array $active = [];
    /** @var array<int, list<int>> */
    private array $backing = [];

    public function __construct(private readonly Memory $memory, private readonly GuestAllocations $allocations)
    {
        $this->lists = new GuestLists($memory);
        $this->lists->initialise(self::LIST);
    }

    /** @param list<int> $image */
    public function publishLinked(int $handler, array $image): void
    {
        if (isset($this->backing[$handler])) {
            throw new \LogicException('68k memory handler is already registered');
        }
        $record = $this->memory->blockContaining($handler, self::RECORD_SIZE);
        $blocks = $image;
        if ($record !== null) {
            $blocks[] = $record;
            $this->allocations->share($record);
        }
        if ($this->memory->isRamRange($handler, self::RECORD_SIZE)) {
            // is_Data is opaque and can name memory the handler itself frees.
            foreach ([10, 18] as $offset) { // ln_Name and is_Code.
                $block = $this->memory->blockContaining($this->memory->readLong($handler + $offset), 1);
                if ($block !== null) {
                    $blocks[] = $block;
                }
            }
        }
        $blocks = array_values(array_unique($blocks));
        foreach ($blocks as $block) {
            $this->memory->pin($block);
        }
        $this->backing[$handler] = $blocks;
    }

    public function retireUnlinked(int $handler): void
    {
        $blocks = $this->backing[$handler] ?? [];
        unset($this->backing[$handler]);
        foreach ($blocks as $block) {
            $this->memory->unpin($block);
        }
    }

    public function trackPass(Task $task, int $base): void
    {
        $this->active[$base] = $task;
    }

    public function completePass(Task $task, int $base): void
    {
        if (($this->active[$base] ?? null) === $task) {
            unset($this->active[$base]);
        }
    }

    public function isRegistered(int $handler): bool
    {
        return isset($this->backing[$handler]);
    }

    /** @return list<int> */
    public function retain(int $handler): array
    {
        $blocks = $this->backing[$handler] ?? [];
        foreach ($blocks as $block) {
            $this->memory->pin($block);
        }

        return $blocks;
    }

    public function cancelPasses(Task $task): void
    {
        foreach ($this->active as $base => $owner) {
            if ($owner === $task) {
                unset($this->active[$base]);
                $this->memory->writeLong(($base + self::NEXT_OFFSET) & 0xFFFFFFFF, 0);
            }
        }
    }
}

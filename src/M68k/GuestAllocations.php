<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use PHPExec\Task;

/** @internal Tracks the ownership of blocks returned by the guest Exec allocator. */
final class GuestAllocations
{
    /** @var array<int, array{owner: Task|null, size: int}> */
    private array $blocks = [];

    public function __construct(private readonly Memory $memory) {}

    public function claim(Task $task, int $address, int $size): void
    {
        $this->blocks[$address] = ['owner' => $task, 'size' => $size];
    }

    public function claimShared(int $address, int $size): void
    {
        $this->blocks[$address] = ['owner' => null, 'size' => $size];
    }

    public function accessibleSize(Task $task, int $address): int
    {
        $block = $this->blocks[$address] ?? null;

        return $block !== null && ($block['owner'] === null || $block['owner'] === $task) ? $block['size'] : 0;
    }

    public function owns(Task $task, int $address): bool
    {
        return ($this->blocks[$address]['owner'] ?? null) === $task;
    }

    /** @return array{owner: Task|null, size: int}|null */
    public function block(int $address): ?array
    {
        return $this->blocks[$address] ?? null;
    }

    /** @return array<int, int> Consecutive guest allocations covering the whole aligned interval. */
    public function coveringRange(int $address, int $end): array
    {
        $covering = [];
        foreach ($this->blocks as $start => $block) {
            if ($start < $end && $start + self::aligned($block['size']) > $address) {
                $covering[$start] = $block['size'];
            }
        }
        ksort($covering, SORT_NUMERIC);
        $cursor = $address;
        foreach ($covering as $start => $size) {
            if ($start > $cursor) {
                return [];
            }
            $cursor = $start + self::aligned($size);
        }

        return $cursor >= $end ? $covering : [];
    }

    private static function aligned(int $size): int
    {
        return ($size + 7) & ~7;
    }

    /** @param (\Closure(\Closure(): void): void)|null $deferObserver */
    public function release(int $address, ?\Closure $deferObserver = null): void
    {
        unset($this->blocks[$address]);
        $this->memory->release($address, $deferObserver);
    }

    /** @param \Closure(\Closure(): void): void $deferObserver */
    public function releasePart(int $block, int $address, int $end, \Closure $deferObserver): void
    {
        $record = $this->blocks[$block] ?? throw new \LogicException('Guest allocation is not tracked');
        $this->memory->releasePart($block, $address, $end, function (array $remaining) use ($block, $record): void {
            unset($this->blocks[$block]);
            foreach ($remaining as $start => $size) {
                $this->blocks[$start] = ['owner' => $record['owner'], 'size' => $size];
            }
        }, $deferObserver);
    }

    public function forget(int $address): void
    {
        unset($this->blocks[$address]);
    }

    /** Published system records can be freed by the task that expunges them. */
    public function share(int $address): void
    {
        if (isset($this->blocks[$address])) {
            $this->blocks[$address]['owner'] = null;
        }
    }

    /** @param array<int, int> $entries */
    public function adopt(Task $task, array $entries): void
    {
        $this->validateEntries($entries);
        foreach (array_keys($entries) as $address) {
            $this->blocks[$address]['owner'] = $task;
        }
    }

    /** @param array<int, int> $entries */
    public function shareEntries(array $entries): void
    {
        $this->validateEntries($entries);
        foreach (array_keys($entries) as $address) {
            $this->share($address);
        }
    }

    /** @param array<int, int> $entries */
    public function releaseEntries(array $entries): void
    {
        $this->validateEntries($entries);
        foreach (array_keys($entries) as $address) {
            $this->release($address);
        }
    }

    public function endTask(Task $task, bool $reclaimUnlisted): void
    {
        foreach ($this->blocks as $address => $block) {
            if ($block['owner'] === $task) {
                if ($reclaimUnlisted) {
                    $this->release($address);
                } else {
                    $this->blocks[$address]['owner'] = null;
                }
            }
        }
    }

    /** @param array<int, int> $entries */
    private function validateEntries(array $entries): void
    {
        foreach ($entries as $address => $size) {
            $block = $this->blocks[$address] ?? null;
            if ($block === null || $size === 0 || (($block['size'] + 7) & ~7) !== (($size + 7) & ~7)) {
                throw new \DomainException('Task memory list refers to a block that cannot be freed');
            }
        }
    }
}

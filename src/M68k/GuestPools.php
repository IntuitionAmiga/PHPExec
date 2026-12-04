<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest memory pools and the records that own their backing storage. */
final class GuestPools
{
    public const int HEADER_SIZE = 24;
    public const int SMALL_NODE_HEADER = 36;
    public const int LARGE_NODE_HEADER = 12;
    public const int POOL_NAME = 0x1CF0;

    /** @var array<int, array{pool: int, length: int, node: int}> */
    private array $allocations = [];

    public function __construct(Memory $memory)
    {
        $memory->write(self::POOL_NAME, "Pool\0");
    }

    public function forgetPool(int $pool): void
    {
        foreach ($this->allocations as $address => $record) {
            if ($record['pool'] === $pool) {
                unset($this->allocations[$address]);
            }
        }
    }

    public function recordAllocation(int $pool, int $node, int $address, int $length): void
    {
        $this->allocations[$address] = ['pool' => $pool, 'length' => $length, 'node' => $node];
    }

    public function releaseRange(int $pool, int $node, int $address, int $length): void
    {
        $start = $address & 0xFFFFFFF8;
        $end = $start + GuestMemoryHeader::deallocationSize($address, $length);
        foreach ($this->allocations as $allocated => $record) {
            if ($record['pool'] !== $pool || $record['node'] !== $node) {
                continue;
            }
            $allocatedEnd = $allocated + $record['length'];
            if ($allocatedEnd <= $start || $allocated >= $end) {
                continue;
            }
            unset($this->allocations[$allocated]);
            if ($allocated < $start) {
                $this->allocations[$allocated] = ['pool' => $pool, 'length' => $start - $allocated, 'node' => $node];
            }
            if ($allocatedEnd > $end) {
                $this->allocations[$end] = ['pool' => $pool, 'length' => $allocatedEnd - $end, 'node' => $node];
            }
        }
    }

    public function forgetBacking(int $node): void
    {
        foreach ($this->allocations as $address => $record) {
            if ($record['node'] === $node) {
                unset($this->allocations[$address]);
            }
        }
    }

    public function contains(int $address, int $length): bool
    {
        foreach ($this->allocations as $start => $record) {
            if ($address >= $start && $length <= $start + $record['length'] - $address) {
                return true;
            }
        }

        return false;
    }
}

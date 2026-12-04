<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Intrusive lists in guest memory. */
final class GuestLists
{
    public function __construct(private readonly Memory $memory) {}

    public function initialise(int $list): void
    {
        $this->memory->writeLong($list, $list + 4);
        $this->memory->writeLong($list + 4, 0);
        $this->memory->writeLong($list + 8, $list);
    }

    public function insert(int $list, int $node, int $predecessor): void
    {
        if ($predecessor !== 0 && $this->memory->readLong($predecessor) === 0) {
            $predecessor = $this->memory->readLong($predecessor + 4);
        }
        $this->insertAfter($predecessor === 0 ? $list : $predecessor, $node);
    }

    public function addHead(int $list, int $node): void
    {
        $this->insertAfter($list, $node);
    }

    public function addTail(int $list, int $node): void
    {
        $this->insertAfter($this->memory->readLong($list + 8), $node);
    }

    public function remove(int $node): void
    {
        $successor = $this->memory->readLong($node);
        $predecessor = $this->memory->readLong($node + 4);
        if ($successor === 0 || $predecessor === 0) {
            throw new \DomainException('Cannot remove an unlinked 68k node');
        }
        $this->memory->writeLong($predecessor, $successor);
        $this->memory->writeLong($successor + 4, $predecessor);
    }

    public function isLinked(int $node): bool
    {
        $successor = $this->memory->readLong($node);
        $predecessor = $this->memory->readLong($node + 4);

        return $successor !== 0 && $predecessor !== 0
            && $this->memory->readLong($predecessor) === $node
            && $this->memory->readLong($successor + 4) === $node;
    }

    public function removeHead(int $list): int
    {
        $head = $this->memory->readLong($list);
        if ($head === $list + 4) {
            return 0;
        }
        $this->remove($head);

        return $head;
    }

    public function removeTail(int $list): int
    {
        $tail = $this->memory->readLong($list + 8);
        if ($tail === $list) {
            return 0;
        }
        $this->remove($tail);

        return $tail;
    }

    public function enqueue(int $list, int $node): void
    {
        $priority = $this->memory->readByte($node + 9) ^ 0x80;
        foreach ($this->nodes($list) as $existing) {
            if (($this->memory->readByte($existing + 9) ^ 0x80) < $priority) {
                $this->insertAfter($this->memory->readLong($existing + 4), $node);

                return;
            }
        }
        $this->addTail($list, $node);
    }

    public function findName(int $start, string|int $name, ?int &$cursor = null): int
    {
        $seen = [];
        for ($node = $this->memory->readLong($start); $node !== 0; $node = $next) {
            $next = $this->memory->readLong($node);
            if ($next === 0) {
                return 0; // The tail sentinel has no successor.
            }
            if (isset($seen[$node])) {
                throw new \DomainException('Invalid links in a 68k list');
            }
            $seen[$node] = true;
            $pointer = $this->memory->readLong($node + 10);
            if ($pointer === 0) {
                continue;
            }
            if (is_int($name)) {
                [$matches, $length] = $this->memory->compareStrings($pointer, $name);
                $cursor = $pointer + $length;
            } else {
                $matches = $this->memory->readString($pointer) === $name;
            }
            if ($matches) {
                return $node;
            }
        }

        return 0;
    }

    private function insertAfter(int $predecessor, int $node): void
    {
        $successor = $this->memory->readLong($predecessor);
        if ($successor === 0 || $node === $predecessor || $node === $successor) {
            throw new \DomainException('Invalid 68k list insertion');
        }
        $this->memory->writeLong($node, $successor);
        $this->memory->writeLong($node + 4, $predecessor);
        $this->memory->writeLong($predecessor, $node);
        $this->memory->writeLong($successor + 4, $node);
    }

    /** @return \Generator<int, int> */
    public function nodes(int $list): \Generator
    {
        $seen = [];
        for ($node = $this->memory->readLong($list); $node !== $list + 4; $node = $this->memory->readLong($node)) {
            if ($node === 0 || isset($seen[$node])) {
                throw new \DomainException('Invalid links in a 68k list');
            }
            $seen[$node] = true;
            yield $node;
        }
    }
}

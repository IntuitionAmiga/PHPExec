<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's doubly linked list (struct List), as an ordered collection of nodes.
 * A node may appear on a list only once.
 *
 * @template T of Node
 */
final class NodeList
{
    /** @var list<T> */
    private array $nodes = [];

    public function isEmpty(): bool
    {
        return $this->nodes === [];
    }

    /**
     * The first node, left in place (exec's lh_Head), or null when the list is empty.
     *
     * @return T|null
     */
    public function head(): ?Node
    {
        return $this->nodes[0] ?? null;
    }

    /** @return list<T> */
    public function toArray(): array
    {
        return $this->nodes;
    }

    /**
     * exec.library AddHead().
     *
     * @param T $node
     */
    public function addHead(Node $node): void
    {
        $this->claim($node);
        array_unshift($this->nodes, $node);
    }

    /**
     * exec.library AddTail().
     *
     * @param T $node
     */
    public function addTail(Node $node): void
    {
        $this->claim($node);
        $this->nodes[] = $node;
    }

    /**
     * exec.library Insert(). Places $node after $after, or at the head when $after is null.
     *
     * @param T $node
     * @param T|null $after
     */
    public function insert(Node $node, ?Node $after): void
    {
        $this->claim($node);
        $at = $after === null ? 0 : $this->indexOf($after) + 1;
        array_splice($this->nodes, $at, 0, [$node]);
    }

    /**
     * exec.library Remove(). Exec needs no list argument because nodes carry their links; here the list is explicit.
     *
     * @param T $node
     */
    public function remove(Node $node): void
    {
        array_splice($this->nodes, $this->indexOf($node), 1);
    }

    /**
     * exec.library Enqueue(). Goes in front of the first node with a lower priority, so equal priorities stay FIFO.
     * Priorities are exec's signed byte; anything outside -128..127 is rejected rather than wrapped.
     *
     * @param T $node
     */
    public function enqueue(Node $node): void
    {
        // Atomic, like every list operation that reads a node's name or priority: either may be a
        // property hook that runs task code.
        Exec::atomic(function () use ($node): void {
            Priority::check($node->priority);
            $this->claim($node);
            foreach ($this->nodes as $index => $existing) {
                if ($existing->priority < $node->priority) {
                    array_splice($this->nodes, $index, 0, [$node]);

                    return;
                }
            }
            $this->nodes[] = $node;
        });
    }

    /**
     * exec.library FindName(). First node called $name, searching from the head or from just after $after.
     *
     * @param T|null $after
     * @return T|null
     */
    public function findName(string $name, ?Node $after = null): ?Node
    {
        return Exec::atomic(function () use ($name, $after): ?Node {
            $start = $after === null ? 0 : $this->indexOf($after) + 1;
            foreach (array_slice($this->nodes, $start) as $node) {
                if ($node->name === $name) {
                    return $node;
                }
            }

            return null;
        });
    }

    /**
     * exec.library RemHead().
     *
     * @return T|null
     */
    public function remHead(): ?Node
    {
        return array_shift($this->nodes);
    }

    /**
     * exec.library RemTail().
     *
     * @return T|null
     */
    public function remTail(): ?Node
    {
        return array_pop($this->nodes);
    }

    /** @param T $node */
    public function contains(Node $node): bool
    {
        return in_array($node, $this->nodes, true);
    }

    /** @param T $node */
    private function claim(Node $node): void
    {
        if ($this->contains($node)) {
            throw new \LogicException('Node is already on this list');
        }
    }

    /** @param T $node */
    private function indexOf(Node $node): int
    {
        $index = array_search($node, $this->nodes, true);
        if ($index === false) {
            throw new \LogicException('Node is not on this list');
        }

        return $index;
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's software interrupts (Cause() and the soft interrupt dispatcher).
 * They outrank every task and run as soon as interrupts are enabled.
 * @phpstan-type SoftInterruptOrder array{band: int, sequence: int}
 */
final class Interrupts
{
    private const array BANDS = [4, 3, 2, 1, 0];

    /** @var array<int, NodeList<Interrupt>> pending interrupts per priority band, highest first */
    private array $queues = [];

    private int $queuedCount = 0;
    private int $lastSequence = 0;

    /** @var \WeakMap<Interrupt, int> */
    private readonly \WeakMap $sequences;

    /** True while this Exec's handlers are running. */
    private bool $dispatching = false;

    /** How many dispatchers are running handlers right now, across every Exec. */
    private static int $handling = 0;

    public function __construct(
        private readonly Exec $exec,
    ) {
        $this->sequences = new \WeakMap();
        foreach (self::BANDS as $band) {
            $this->queues[$band] = self::queue();
        }
    }

    /** @return NodeList<Interrupt> */
    private static function queue(): NodeList
    {
        return new NodeList();
    }

    /**
     * exec.library Cause(). Queues $interrupt in its priority band unless it is already pending.
     * Priorities fall into bands of 16 from -32 to 32; anything outside -32..47 has no queue in exec.
     */
    public function cause(Interrupt $interrupt): void
    {
        if ($interrupt->priority < -32 || $interrupt->priority > 47) {
            throw new \RangeException("Soft interrupt priority {$interrupt->priority} is outside -32..47");
        }
        if (!$interrupt->pending) {
            $band = intdiv($interrupt->priority + 32, 16);
            $queue = $this->queues[$band] ?? throw new \LogicException("No queue for band {$band}");
            Exec::atomic(function () use ($interrupt, $queue): void {
                $interrupt->markPending(true);
                $queue->addTail($interrupt);
                $this->sequences[$interrupt] = $this->nextSequence();
                ++$this->queuedCount;
            });
        }
        $this->dispatchPending();
    }

    /** @internal Assign an enqueue sequence within this Exec. */
    public function nextSequence(): int
    {
        return ++$this->lastSequence;
    }

    /** @return SoftInterruptOrder|null */
    public function pendingOrder(): ?array
    {
        if ($this->queuedCount === 0 || $this->dispatching) {
            return null;
        }
        foreach ($this->queues as $band => $queue) {
            $head = $queue->head();
            if ($head !== null) {
                return ['band' => $band, 'sequence' => $this->sequences[$head]];
            }
        }

        return null;
    }

    /**
     * @param SoftInterruptOrder $first
     * @param SoftInterruptOrder $second
     * @internal
     */
    public static function runsBefore(array $first, array $second): bool
    {
        return $first['band'] > $second['band']
            || ($first['band'] === $second['band'] && $first['sequence'] < $second['sequence']);
    }

    /** @internal True while a soft interrupt handler of any Exec is running. */
    public static function handling(): bool
    {
        return self::$handling > 0;
    }

    /**
     * @internal Apply the interrupt-context restrictions while a 68k handler calls Exec.
     * @param \Closure(): void $code
     */
    public static function duringGuestHandler(\Closure $code): void
    {
        ++self::$handling;
        try {
            $code();
        } finally {
            --self::$handling;
        }
    }

    /**
     * Run queued interrupts, always taking the next from the highest non-empty band, until none is left.
     * Tasks they make ready wait under Forbid() until the queue is empty, as on exec's interrupt exit.
     * That holds for the task that called Cause() too when it belongs to another Exec: its Exec is
     * forbidden as well. If a handler throws, interrupts still queued run at the next Cause().
     * @internal
     */
    public function dispatchPending(bool $deferPreemption = false): void
    {
        if ($this->queuedCount === 0 || $this->dispatching || $this->exec->interruptsDisabled()) {
            return;
        }
        $handlers = fn(): null => $this->exec->forbidden($this->runHandlers(...), deferPreemption: $deferPreemption);
        $caller = Exec::active();
        $caller !== null && $caller !== $this->exec ? $caller->forbidden($handlers) : $handlers();
    }

    /** @internal Run one PHP callback in the guest's active software interrupt dispatcher. */
    public function dispatchGuestHead(): void
    {
        $this->exec->forbidden(fn(): null => $this->runHandlers(one: true), deferPreemption: true);
    }

    private function runHandlers(bool $one = false): null
    {
        $this->dispatching = true;
        ++self::$handling;
        try {
            while (($interrupt = $this->next()) !== null) {
                $interrupt->markPending(false);
                ($interrupt->code ?? static function (): void {})();
                if ($one) {
                    break;
                }
            }
        } finally {
            // Before the Permit: a task it switches to may Cause() and must find the dispatcher idle.
            $this->dispatching = false;
            --self::$handling;
        }

        return null;
    }

    private function next(): ?Interrupt
    {
        foreach ($this->queues as $queue) {
            $interrupt = $queue->remHead();
            if ($interrupt !== null) {
                unset($this->sequences[$interrupt]);
                --$this->queuedCount;
                return $interrupt;
            }
        }

        return null;
    }
}

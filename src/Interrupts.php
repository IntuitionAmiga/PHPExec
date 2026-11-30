<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's software interrupts (Cause() and the soft interrupt dispatcher).
 * They outrank every task, so a Cause() from a task runs the queue before the task continues.
 */
final class Interrupts
{
    private const array BANDS = [32, 16, 0, -16, -32];

    /** @var array<int, NodeList<Interrupt>> pending interrupts per priority band, highest first */
    private array $queues = [];

    /** True while this Exec's handlers are running. */
    private bool $dispatching = false;

    /** How many dispatchers are running handlers right now, across every Exec. */
    private static int $handling = 0;

    public function __construct(
        private readonly Exec $exec,
    ) {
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
            $band = intdiv($interrupt->priority + 32, 16) * 16 - 32;
            $queue = $this->queues[$band] ?? throw new \LogicException("No queue for band {$band}");
            Exec::atomic(static function () use ($interrupt, $queue): void {
                $interrupt->markPending(true);
                $queue->addTail($interrupt);
            });
        }
        $this->dispatch();
    }

    /** @internal True while a soft interrupt handler of any Exec is running. */
    public static function handling(): bool
    {
        return self::$handling > 0;
    }

    /**
     * Run queued interrupts, always taking the next from the highest non-empty band, until none is left.
     * Tasks they make ready wait under Forbid() until the queue is empty, as on exec's interrupt exit.
     * That holds for the task that called Cause() too when it belongs to another Exec: its Exec is
     * forbidden as well. If a handler throws, interrupts still queued run at the next Cause().
     */
    private function dispatch(): void
    {
        if ($this->dispatching) {
            return;
        }
        $handlers = fn(): null => $this->exec->forbidden($this->runHandlers(...));
        $caller = Exec::active();
        $caller !== null && $caller !== $this->exec ? $caller->forbidden($handlers) : $handlers();
    }

    private function runHandlers(): null
    {
        $this->dispatching = true;
        ++self::$handling;
        try {
            while (($interrupt = $this->next()) !== null) {
                $interrupt->markPending(false);
                ($interrupt->code ?? static function (): void {})();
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
                return $interrupt;
            }
        }

        return null;
    }
}

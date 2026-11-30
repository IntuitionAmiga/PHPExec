<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's signal semaphores and the public semaphore list. Blocked tasks sleep on
 * SIGF_SINGLE until their request is granted. A semaphore belongs to the Exec whose tasks used it
 * first; another Exec's calls on it throw before changing anything, as do bids whose reply port
 * would signal a task of another Exec.
 */
final class Semaphores
{
    private const int SIGF_SINGLE = 1 << 4;

    /** @var NodeList<SignalSemaphore> */
    private NodeList $public;

    /**
     * How many of each task's obtains are asleep in Wait() right now. More than one only when the task's
     * exception handler, run inside that Wait(), obtains too.
     *
     * @var \WeakMap<Task, int>
     */
    private \WeakMap $asleep;

    public function __construct(
        private readonly Exec $exec,
    ) {
        $this->public = new NodeList();
        $this->asleep = new \WeakMap();
    }

    /**
     * exec.library ObtainSemaphore(). Blocks until the caller holds the lock exclusively. Throws,
     * without the lock, if the wait is cut short.
     */
    public function obtainSemaphore(SignalSemaphore $semaphore): void
    {
        $this->obtain($semaphore, false);
    }

    /**
     * exec.library ObtainSemaphoreShared(). Blocks until the caller holds a shared lock; if it already
     * holds the lock exclusively, that hold nests instead. Throws, without the lock, if the wait is cut
     * short.
     */
    public function obtainSemaphoreShared(SignalSemaphore $semaphore): void
    {
        $this->obtain($semaphore, true);
    }

    /** exec.library AttemptSemaphore(). Like ObtainSemaphore, but returns false instead of blocking. */
    public function attemptSemaphore(SignalSemaphore $semaphore): bool
    {
        $semaphore->useBy($this->exec);

        return $semaphore->tryObtain($this->exec->running(), false);
    }

    /** exec.library AttemptSemaphoreShared(). Like ObtainSemaphoreShared, but never blocks. */
    public function attemptSemaphoreShared(SignalSemaphore $semaphore): bool
    {
        $semaphore->useBy($this->exec);

        return $semaphore->tryObtain($this->exec->running(), true);
    }

    /**
     * exec.library ReleaseSemaphore(). Undoes one hold; throws if the caller holds none, or another task
     * holds the lock exclusively. The last release hands the lock on: to an exclusive head waiter alone,
     * or to every shared waiter in the queue when the head is shared. May switch tasks.
     */
    public function releaseSemaphore(SignalSemaphore $semaphore): void
    {
        $semaphore->useBy($this->exec);
        $this->releaseAs($semaphore, $this->exec->running());
    }

    /**
     * Release on behalf of $task. The unwind path uses it directly, because a fiber collected with its
     * Exec may unwind while no task is running.
     */
    private function releaseAs(SignalSemaphore $semaphore, Task $task): void
    {
        [$abandoned, $granted] = Exec::atomic(static function () use ($semaphore, $task): array {
            $semaphore->assertReleasableBy($task);
            $abandoned = $semaphore->dropAbandoned();
            $granted = $semaphore->release($task);
            foreach ($abandoned as $waiter) {
                $waiter->bid?->grantTo(null);
            }
            foreach ($granted as $waiter) {
                $waiter->grant();
                $waiter->bid?->grantTo($semaphore);
            }

            return [$abandoned, $granted];
        });
        $failure = $this->exec->forbidden(function () use ($abandoned, $granted): ?\Throwable {
            $failure = null;
            foreach ([...$abandoned, ...$granted] as $waiter) {
                try {
                    if ($waiter->bid !== null) {
                        $this->exec->ports->replyMsg($waiter->bid);
                    } elseif ($waiter->granted) {
                        $this->exec->signal($waiter->task, self::SIGF_SINGLE);
                    }
                } catch (\Throwable $e) {
                    $failure ??= $e;
                }
            }

            return $failure;
        });
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * exec.library ObtainSemaphoreList(). Locks every semaphore on $list exclusively: takes the free
     * ones at once, queues on the busy ones, then waits for those, so two list callers can't deadlock
     * each other over lock order. Throws, without the locks, if the wait is cut short.
     *
     * @param NodeList<SignalSemaphore> $list
     */
    public function obtainSemaphoreList(NodeList $list): void
    {
        $task = $this->exec->running();
        foreach ($list->toArray() as $semaphore) {
            $semaphore->useBy($this->exec);
        }
        $locked = [];
        $pending = [];
        foreach ($list->toArray() as $semaphore) {
            if ($semaphore->tryObtain($task, false)) {
                $locked[] = $semaphore;
            } else {
                $pending[] = [$semaphore, new SemaphoreWaiter($task, false)];
            }
        }
        $this->await($task, $pending, $locked);
    }

    /**
     * exec.library ReleaseSemaphoreList(). Stops at the first release that throws, leaving the rest held.
     *
     * @param NodeList<SignalSemaphore> $list
     */
    public function releaseSemaphoreList(NodeList $list): void
    {
        foreach ($list->toArray() as $semaphore) {
            $this->releaseSemaphore($semaphore);
        }
    }

    /** exec.library AddSemaphore(). Makes $semaphore findable by name, in priority order. */
    public function addSemaphore(SignalSemaphore $semaphore): void
    {
        $this->public->enqueue($semaphore);
    }

    /** exec.library RemSemaphore(). */
    public function remSemaphore(SignalSemaphore $semaphore): void
    {
        $this->public->remove($semaphore);
    }

    /** exec.library FindSemaphore(). The first public semaphore called $name. */
    public function findSemaphore(string $name): ?SignalSemaphore
    {
        return $this->public->findName($name);
    }

    /**
     * exec.library Procure(). Bids for $semaphore without blocking. The bid is replied as soon as
     * the caller holds the lock: at once if it is available, otherwise when it is handed over. May
     * switch tasks.
     */
    public function procure(SignalSemaphore $semaphore, SemaphoreMessage $bid): void
    {
        if ($bid->queuedOn !== null) {
            throw new \LogicException('Bid is still on a port');
        }
        if ($bid->pendingOn !== null || $bid->semaphore !== null) {
            throw new \LogicException('Bid is already queued on, or holding, a semaphore; Vacate() it first');
        }
        $semaphore->useBy($this->exec);
        if ($bid->replyPort !== null) {
            $this->exec->ports->assertDeliverable($bid->replyPort);
        }
        $task = $this->exec->running();
        if ($semaphore->tryObtain($task, $bid->shared)) {
            $bid->grantTo($semaphore);
            $this->exec->ports->replyMsg($bid);

            return;
        }
        Exec::atomic(static function () use ($semaphore, $task, $bid): void {
            $semaphore->queue(new SemaphoreWaiter($task, $bid->shared, $bid));
            $bid->queueOn($semaphore);
        });
    }

    /**
     * exec.library Vacate(). Withdraws a bid still queued (replying it with no semaphore), or
     * releases the lock a granted bid obtained. May switch tasks.
     */
    public function vacate(SignalSemaphore $semaphore, SemaphoreMessage $bid): void
    {
        $semaphore->useBy($this->exec);
        $waiter = $semaphore->waiterFor($bid);
        if ($waiter === null && $bid->semaphore !== $semaphore) {
            throw new \LogicException('Bid has neither a queued request nor a lock on this semaphore');
        }
        if ($waiter === null) {
            // Clear the bid once the release is known to be allowed, before anyone is notified.
            $semaphore->assertReleasableBy($this->exec->running());
            $bid->grantTo(null);
            $this->releaseSemaphore($semaphore);

            return;
        }
        Exec::atomic(static function () use ($semaphore, $waiter, $bid): void {
            $bid->grantTo(null);
            $semaphore->withdraw($waiter);
        });
        $this->exec->ports->replyMsg($bid);
    }

    private function obtain(SignalSemaphore $semaphore, bool $shared): void
    {
        $semaphore->useBy($this->exec);
        $task = $this->exec->running();
        if (!$semaphore->tryObtain($task, $shared)) {
            $this->await($task, [[$semaphore, new SemaphoreWaiter($task, $shared)]], []);
        }
    }

    /**
     * Queue the $pending requests and sleep until all are granted. If the wait is cut short (the task
     * is removed and its fiber unwinds through here, or wait() throws, for example from the task's
     * exception handler), give up the places still queued and release whatever this call had locked.
     * If this runs in the task's exception handler while another of its obtains is asleep, SIGF_SINGLE
     * is posted again at the end, so a grant for that one that this call cleared or took isn't lost. A
     * spare SIGF_SINGLE only makes that waiter check its request again. If that other obtain is granted
     * a semaphore this call is queued on, this call nests on it instead of waiting behind its own task.
     *
     * @param list<array{SignalSemaphore, SemaphoreWaiter}> $pending requests of $task
     * @param list<SignalSemaphore> $locked
     */
    private function await(Task $task, array $pending, array $locked): void
    {
        $nested = isset($this->asleep[$task]);
        Exec::atomic(static function () use ($pending, $task): void {
            foreach ($pending as [$semaphore, $waiter]) {
                $semaphore->queue($waiter);
            }
            // Straight on the task, not Exec::setSignal(): that could run exception code before the try below.
            $task->setSignal(0, self::SIGF_SINGLE);
        });
        $done = false;
        try {
            foreach ($pending as [$semaphore, $waiter]) {
                while (!$waiter->granted) {
                    if ($semaphore->owner === $task) {
                        // Handed to another obtain of this task while its exception handler ran this one.
                        Exec::atomic(static function () use ($semaphore, $waiter, $task): void {
                            $semaphore->withdraw($waiter);
                            $semaphore->tryObtain($task, $waiter->shared);
                            $waiter->grant();
                        });
                        break;
                    }
                    $this->sleep($task);
                }
            }
            $done = true;
        } finally {
            if ($nested) {
                $task->setSignal(self::SIGF_SINGLE, self::SIGF_SINGLE);
            }
            if (!$done) {
                foreach ($pending as [$semaphore, $waiter]) {
                    if ($waiter->granted) {
                        $locked[] = $semaphore;
                    } else {
                        $semaphore->withdraw($waiter);
                    }
                }
                $failure = null;
                foreach ($locked as $semaphore) {
                    try {
                        $this->releaseAs($semaphore, $task);
                    } catch (\Throwable $e) {
                        $failure ??= $e;
                    }
                }
                if ($failure !== null) {
                    throw $failure;
                }
            }
        }
    }

    /** Wait for SIGF_SINGLE, counted in $asleep meanwhile. */
    private function sleep(Task $task): void
    {
        $this->asleep[$task] = ($this->asleep[$task] ?? 0) + 1;
        try {
            $this->exec->wait(self::SIGF_SINGLE);
        } finally {
            if (--$this->asleep[$task] === 0) {
                unset($this->asleep[$task]);
            }
        }
    }
}

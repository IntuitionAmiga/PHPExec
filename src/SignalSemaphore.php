<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's struct SignalSemaphore. Free (nest count 0), held exclusively by $owner, or held shared
 * ($owner null, nest count = number of shared holds). Constructing one is InitSemaphore().
 * Name and priority may be set before AddSemaphore(), as in exec.
 */
final class SignalSemaphore implements Node
{
    public private(set) ?Task $owner = null;

    public private(set) int $nestCount = 0;

    /** @var list<SemaphoreWaiter> queued requests, in arrival order */
    private array $waiters = [];

    /**
     * The Exec whose tasks use the semaphore: one that can wake every waiter.
     *
     * @var \WeakReference<Exec>|null
     */
    private ?\WeakReference $exec = null;

    public function __construct(
        public ?string $name = null,
        public int $priority = 0,
    ) {}

    /** @internal Tie the semaphore to the first Exec that uses it; throws for any other. */
    public function useBy(Exec $exec): void
    {
        $user = $this->exec?->get();
        if ($user !== null && $user !== $exec) {
            throw new \LogicException('Semaphore belongs to another Exec');
        }
        $this->exec = \WeakReference::create($exec);
    }

    /**
     * @internal Grant the lock to $task now if exec's rules allow: free; held shared and a shared
     * lock is wanted; or held exclusively by $task itself (either kind nests).
     */
    public function tryObtain(Task $task, bool $shared): bool
    {
        $grant = $this->nestCount === 0
            || ($shared && $this->owner === null)
            || $this->owner === $task;
        if ($grant) {
            if ($this->nestCount === 0) {
                $this->owner = $shared ? null : $task;
            }
            ++$this->nestCount;
        }

        return $grant;
    }

    /** @internal Queue a waiter, FIFO. */
    public function queue(SemaphoreWaiter $waiter): void
    {
        $this->waiters[] = $waiter;
    }

    /** @internal The queued waiter that carries $bid, if any. */
    public function waiterFor(SemaphoreMessage $bid): ?SemaphoreWaiter
    {
        foreach ($this->waiters as $waiter) {
            if ($waiter->bid === $bid) {
                return $waiter;
            }
        }

        return null;
    }

    /**
     * @internal Drop a queued waiter without granting it. One no longer queued is left alone: a release
     * may already have dropped it as abandoned before its task's fiber unwound.
     */
    public function withdraw(SemaphoreWaiter $waiter): void
    {
        $this->waiters = array_values(array_filter($this->waiters, static fn(SemaphoreWaiter $w): bool => $w !== $waiter));
    }

    /**
     * @internal Take out the queued requests of task runs that have ended (the task was removed, or
     * removed and added again since), so the lock never goes to a run that can't release it. Returns
     * them, for their bids to be replied as withdrawn.
     *
     * @return list<SemaphoreWaiter>
     */
    public function dropAbandoned(): array
    {
        $abandoned = array_values(array_filter($this->waiters, static fn(SemaphoreWaiter $w): bool => !$w->isLive()));
        $this->waiters = array_values(array_filter($this->waiters, static fn(SemaphoreWaiter $w): bool => $w->isLive()));

        return $abandoned;
    }

    /** @internal Throws unless $by may release one hold now. */
    public function assertReleasableBy(Task $by): void
    {
        if ($this->nestCount === 0) {
            throw new \LogicException('Semaphore released more times than obtained');
        }
        if ($this->owner !== null && $this->owner !== $by) {
            throw new \LogicException("Only the semaphore's owner can release it");
        }
    }

    /**
     * @internal The bookkeeping step of ReleaseSemaphore(); call dropAbandoned() first. Undo one hold.
     * On the last one, hand the lock over: to an exclusive head waiter alone, or to every shared waiter
     * in the queue when the head is shared. Returns the waiters granted, for the caller to wake.
     *
     * @return list<SemaphoreWaiter>
     */
    public function release(Task $by): array
    {
        $this->assertReleasableBy($by);
        if (--$this->nestCount > 0) {
            return [];
        }
        $this->owner = null;
        $head = $this->waiters[0] ?? null;
        if ($head === null) {
            return [];
        }
        if (!$head->shared) {
            array_shift($this->waiters);
            $this->owner = $head->task;
            $this->nestCount = 1;

            return [$head];
        }
        $granted = array_values(array_filter($this->waiters, static fn(SemaphoreWaiter $w): bool => $w->shared));
        $this->waiters = array_values(array_filter($this->waiters, static fn(SemaphoreWaiter $w): bool => !$w->shared));
        $this->nestCount = count($granted);

        return $granted;
    }
}

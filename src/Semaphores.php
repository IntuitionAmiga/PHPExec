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
 *
 * @phpstan-type SemaphoreRequest array{SignalSemaphore, SemaphoreWaiter}
 * @phpstan-type SemaphoreRequests list<SemaphoreRequest>
 * @phpstan-type SemaphoreWait \Closure(int, SemaphoreRequest, SemaphoreRequests): int
 * @phpstan-type SemaphoreListScan \Closure(SemaphoreRequests): void
 * @phpstan-type SemaphoreHandoff array{queue: SignalSemaphore, destination: SignalSemaphore, waiter: SemaphoreWaiter}
 * @phpstan-type SemaphoreHandoffNotify \Closure(SemaphoreHandoff, list<SemaphoreWaiter>, bool): (SemaphoreHandoff|null)
 */
final class Semaphores
{
    public const int SIGF_SINGLE = 1 << 4;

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
     * @param SemaphoreWait|null $wait Wait vector for a 68k caller.
     */
    public function obtainSemaphore(SignalSemaphore $semaphore, ?\Closure $wait = null): void
    {
        $this->obtain($semaphore, false, $wait);
    }

    /**
     * exec.library ObtainSemaphoreShared(). Blocks until the caller holds a shared lock; if it already
     * holds the lock exclusively, that hold nests instead. Throws, without the lock, if the wait is cut
     * short.
     * @param SemaphoreWait|null $wait Wait vector for a 68k caller.
     */
    public function obtainSemaphoreShared(SignalSemaphore $semaphore, ?\Closure $wait = null): void
    {
        $this->obtain($semaphore, true, $wait);
    }

    /**
     * @internal Complete an obtain whose guest instructions already linked its request and cleared SIGF_SINGLE.
     * @param SemaphoreRequest $request
     * @param SemaphoreWait $wait
     */
    public function awaitLinkedGuestRequest(array $request, \Closure $wait): void
    {
        $request[0]->useBy($this->exec);
        $this->await($this->exec->running(), [$request], [], $wait, waitOnce: true, alreadyQueued: true);
    }

    /**
     * @internal Keep native cleanup around a guest's wait scan over its already linked requests.
     * @param SemaphoreRequests $pending
     * @param list<array{SignalSemaphore, int}> $locked
     * @param SemaphoreListScan $scan
     */
    public function awaitLinkedGuestList(array $pending, array $locked, \Closure $scan): void
    {
        $this->await($this->exec->running(), $pending, $locked, wait: null, scan: $scan, alreadyQueued: true);
    }

    /** exec.library AttemptSemaphore(). Like ObtainSemaphore, but returns false instead of blocking. */
    public function attemptSemaphore(SignalSemaphore $semaphore, bool $guest = false): bool
    {
        $semaphore->useBy($this->exec);

        return $semaphore->tryObtain($this->exec->running(), false, $guest);
    }

    /** exec.library AttemptSemaphoreShared(). Like ObtainSemaphoreShared, but never blocks. */
    public function attemptSemaphoreShared(SignalSemaphore $semaphore, bool $guest = false): bool
    {
        $semaphore->useBy($this->exec);

        return $semaphore->tryObtain($this->exec->running(), true, $guest);
    }

    /**
     * exec.library ReleaseSemaphore(). Undoes one hold; throws if the caller holds none, or another task
     * holds the lock exclusively. The last release hands the lock on: to an exclusive head waiter alone,
     * or to every shared waiter in the queue when the head is shared. May switch tasks.
     * @param SemaphoreHandoffNotify|null $notify Notify a 68k waiter and select the next from live state.
     *        The waiter it is handed already holds the grant, so it must deliver that waiter even when it throws.
     */
    public function releaseSemaphore(SignalSemaphore $semaphore, ?\Closure $notify = null, bool $guest = false): void
    {
        $semaphore->useBy($this->exec);
        $this->releaseAs($semaphore, $this->exec->running(), $notify, $guest);
    }

    /** @internal
     * The guest has decremented both counts and cleared the owner before entering this handoff.
     * @param SemaphoreHandoffNotify $notify Same contract as releaseSemaphore()'s.
     */
    public function handOffGuestRelease(SignalSemaphore $semaphore, \Closure $notify, ?SemaphoreWaiter $selected = null): void
    {
        $semaphore->useBy($this->exec);
        [$abandoned, $waiters] = Exec::atomic(static function () use ($semaphore, $selected): array {
            $abandoned = $semaphore->dropAbandoned();
            foreach ($abandoned as $waiter) {
                $waiter->bid?->grantTo(null);
            }

            return [$abandoned, $selected !== null && $selected->queuedOn === $semaphore
                ? [$selected]
                : $semaphore->queuedHandoffCandidates()];
        });
        $this->completeReleaseNotifications($semaphore, $abandoned, $waiters, $notify, guestHandoff: true);
    }

    /**
     * Release on behalf of $task. The unwind path uses it directly, because a fiber collected with its
     * Exec may unwind while no task is running.
     * @param SemaphoreHandoffNotify|null $notify
     */
    private function releaseAs(SignalSemaphore $semaphore, Task $task, ?\Closure $notify = null, bool $guest = false): void
    {
        [$abandoned, $waiters] = Exec::atomic(function () use ($semaphore, $task, $notify, $guest): array {
            $semaphore->assertReleasableBy($task, $guest);
            $abandoned = $semaphore->dropAbandoned();
            $candidates = $semaphore->releaseCandidates($task, $guest);
            foreach ($abandoned as $waiter) {
                $waiter->bid?->grantTo(null);
            }
            if ($notify !== null) {
                return [$abandoned, $candidates];
            }
            $ready = $abandoned;
            foreach ($candidates as $waiter) {
                if ($this->grantWaiter($semaphore, $waiter)) {
                    $ready[] = $waiter;
                }
            }

            return [[], $ready];
        });
        $this->completeReleaseNotifications($semaphore, $abandoned, $waiters, $notify);
    }

    /**
     * @param list<SemaphoreWaiter> $abandoned
     * @param list<SemaphoreWaiter> $waiters
     * @param SemaphoreHandoffNotify|null $notify
     */
    private function completeReleaseNotifications(
        SignalSemaphore $semaphore,
        array $abandoned,
        array $waiters,
        ?\Closure $notify,
        bool $guestHandoff = false,
    ): void {
        $hostNotify = $this->notifyWaiter(...);
        $failure = $this->exec->forbidden(function () use ($waiters, $abandoned, $notify, $hostNotify, $semaphore, $guestHandoff): ?\Throwable {
            $next = 0;
            if ($notify === null) {
                return $this->notifyWaiters($waiters, $next, $hostNotify);
            }
            try {
                $failure = $this->notifyGuestWaiters($semaphore, $waiters, $notify, $guestHandoff);
            } finally {
                $withdrawn = $this->notifyWaiters($abandoned, $next, $hostNotify);
            }

            return $failure ?? $withdrawn;
        });
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param list<SemaphoreWaiter> $candidates
     * @param SemaphoreHandoffNotify $notify
     */
    private function notifyGuestWaiters(SignalSemaphore $semaphore, array $candidates, \Closure $notify, bool $guestHandoff): ?\Throwable
    {
        if ($candidates === []) {
            return null;
        }
        $queue = $destination = $semaphore;
        $handoff = ['queue' => $queue, 'destination' => $destination, 'waiter' => $candidates[0]];
        $first = true;
        $completed = false;
        $failure = $undelivered = null;
        try {
            while ($handoff !== null) {
                ['queue' => $queue, 'destination' => $destination, 'waiter' => $waiter] = $handoff;
                $queued = $queue->waiters();
                $position = array_search($waiter, $queued, true);
                if ($position === false) {
                    break;
                }
                $following = array_slice($queued, $position + 1);
                $candidates = $queue->handoffCandidates($waiter, $following);
                $additionalHold = !$first && !$waiter->shared && $waiter->bid !== null;
                if (!Exec::atomic(fn(): bool => $this->grantWaiter($queue, $waiter, $first ? null : $destination, $additionalHold, $guestHandoff))) {
                    break;
                }
                $handoff = $notify($handoff, $following, $first);
                $first = false;
            }
            $completed = true;
        } catch (\Throwable $error) {
            $failure = $error;
        } finally {
            if (!$completed) {
                // A callback can wait or remove its caller. Finish its remaining handoff in PHP.
                $next = 0;
                $undelivered = $this->notifyWaiters($candidates, $next, $this->notifyWaiter(...), $queue, $destination, continuing: !$first);
            }
        }

        return $failure ?? $undelivered;
    }

    /**
     * @param list<SemaphoreWaiter> $waiters
     * @param \Closure(SemaphoreWaiter): void $notify
     */
    private function notifyWaiters(array $waiters, int &$next, \Closure $notify, ?SignalSemaphore $staged = null, ?SignalSemaphore $destination = null, bool $continuing = false): ?\Throwable
    {
        $failure = null;
        while (($waiter = $waiters[$next] ?? null) !== null) {
            ++$next;
            try {
                // A later exclusive bid in a guest handoff adds an extra hold without a queue entry.
                $continued = $continuing || $next > 1;
                $additionalHold = $continued && !$waiter->shared && $waiter->bid !== null;
                if ($staged === null || Exec::atomic(fn(): bool => $this->grantWaiter($staged, $waiter, $continued ? $destination : null, $additionalHold))) {
                    $notify($waiter);
                }
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }

        return $failure;
    }

    private function grantWaiter(
        SignalSemaphore $queue,
        SemaphoreWaiter $waiter,
        ?SignalSemaphore $destination = null,
        bool $additionalHold = false,
        bool $guestHandoff = false,
    ): bool {
        if (!$waiter->isLive()) {
            if (!$queue->withdraw($waiter)) {
                return false;
            }
            $waiter->bid?->grantTo(null);

            return $waiter->bid !== null;
        }
        $granted = $destination === null ? $queue->grantQueued($waiter) : $queue->grantHandoffTo($waiter, $destination, $additionalHold ? 2 : 1);
        if (!$granted) {
            return false;
        }
        $destination ??= $queue;
        $waiter->grant($destination);
        if ($guestHandoff) {
            $waiter->bid?->grantFromGuestHandoff($destination);
        } else {
            $waiter->bid?->grantTo($destination);
        }

        return true;
    }

    /** @internal Deliver a semaphore handoff through the native scheduler. */
    public function notifyWaiter(SemaphoreWaiter $waiter): void
    {
        if ($waiter->bid !== null) {
            $this->exec->ports->replyMsg($waiter->bid);
        } elseif ($waiter->grantedLock !== null) {
            $this->exec->signal($waiter->recipient(), self::SIGF_SINGLE);
        }
    }

    /**
     * exec.library ObtainSemaphoreList(). Locks every semaphore on $list exclusively: takes the free
     * ones at once, queues on the busy ones, then waits for those, so two list callers can't deadlock
     * each other over lock order. Throws, without the locks, if the wait is cut short.
     *
     * @param NodeList<SignalSemaphore> $list
     * @param SemaphoreListScan|null $scan Wait scan for a 68k caller.
     */
    public function obtainSemaphoreList(NodeList $list, ?\Closure $scan = null): void
    {
        $task = $this->exec->running();
        $semaphores = $list->toArray();
        foreach ($semaphores as $semaphore) {
            $semaphore->useBy($this->exec);
        }
        $locked = [];
        $pending = [];
        foreach ($semaphores as $semaphore) {
            if ($semaphore->tryObtain($task, false, guest: $scan !== null)) {
                $locked[] = [$semaphore, $semaphore->resetGeneration];
            } else {
                $pending[] = [$semaphore, new SemaphoreWaiter($task, false)];
            }
        }
        $this->await($task, $pending, $locked, null, scan: $scan);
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

    /** @internal Mirror the position already selected by the guest's Enqueue. */
    public function insertPublicSemaphore(SignalSemaphore $semaphore, ?SignalSemaphore $predecessor): void
    {
        $this->public->insert($semaphore, $predecessor);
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

    /** @internal Whether guest storage must stay registered for a public semaphore. */
    public function isPublic(SignalSemaphore $semaphore): bool
    {
        return $this->public->contains($semaphore);
    }

    /**
     * @internal Semaphores in the shared public list's order.
     * @return list<SignalSemaphore>
     */
    public function publicSemaphores(): array
    {
        return $this->public->toArray();
    }

    /**
     * exec.library Procure(). Bids for $semaphore without blocking. The bid is replied as soon as
     * the caller holds the lock: at once if it is available, otherwise when it is handed over. May
     * switch tasks.
     */
    public function procure(SignalSemaphore $semaphore, SemaphoreMessage $bid): void
    {
        if ($this->submitBid($semaphore, $bid)) {
            $this->exec->ports->replyMsg($bid);
        }
    }

    /** @internal Register a bid and report whether it was granted immediately. */
    public function submitBid(SignalSemaphore $semaphore, SemaphoreMessage $bid): bool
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
        if ($bid->tryObtain($semaphore, $task)) {
            $bid->grantTo($semaphore);

            return true;
        }
        Exec::atomic(static function () use ($semaphore, $task, $bid): void {
            $semaphore->queue(new SemaphoreWaiter($task, $bid->shared, $bid));
            $bid->queueOn($semaphore);
        });

        return false;
    }

    /**
     * exec.library Vacate(). Withdraws a bid still queued (replying it with no semaphore), or
     * releases the lock a granted bid obtained. May switch tasks.
     */
    public function vacate(SignalSemaphore $semaphore, SemaphoreMessage $bid, bool $guest = false): void
    {
        if ($this->clearBid($semaphore, $bid, $guest)) {
            $this->exec->ports->replyMsg($bid);
        } else {
            $this->releaseSemaphore($semaphore, guest: $guest);
        }
    }

    /** @internal Clear the bid. Returns true for a withdrawn request, false for a held semaphore. */
    public function clearBid(SignalSemaphore $semaphore, SemaphoreMessage $bid, bool $guest = false): bool
    {
        $semaphore->useBy($this->exec);
        $waiter = $semaphore->waiterFor($bid);
        if ($waiter === null && $bid->semaphore !== $semaphore) {
            throw new \LogicException('Bid has neither a queued request nor a lock on this semaphore');
        }
        if ($waiter === null) {
            // Clear the bid once the release is known to be allowed, before anyone is notified.
            $semaphore->assertReleasableBy($this->exec->running(), $guest);
            $bid->grantTo(null);

            return false;
        }
        Exec::atomic(static function () use ($semaphore, $waiter, $bid): void {
            $bid->grantTo(null);
            $semaphore->withdraw($waiter);
        });

        return true;
    }

    /** @param SemaphoreWait|null $wait */
    private function obtain(SignalSemaphore $semaphore, bool $shared, ?\Closure $wait): void
    {
        $semaphore->useBy($this->exec);
        $task = $this->exec->running();
        if (!$semaphore->tryObtain($task, $shared, guest: $wait !== null)) {
            $this->await($task, [[$semaphore, new SemaphoreWaiter($task, $shared)]], [], $wait, waitOnce: $wait !== null);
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
     * @param list<array{SignalSemaphore, int}> $locked Semaphores and their generation when acquired
     * @param SemaphoreWait|null $wait
     * @param SemaphoreListScan|null $scan
     */
    private function await(
        Task $task,
        array $pending,
        array $locked,
        ?\Closure $wait,
        bool $waitOnce = false,
        ?\Closure $scan = null,
        bool $alreadyQueued = false,
    ): void {
        $nested = isset($this->asleep[$task]);
        if (!$alreadyQueued) {
            Exec::atomic(static function () use ($pending, $task, $scan): void {
                foreach ($pending as [$semaphore, $waiter]) {
                    $semaphore->queue($waiter);
                }
                if ($scan === null) {
                    $task->setSignal(0, self::SIGF_SINGLE);
                }
            });
        }
        $done = false;
        try {
            if ($scan !== null) {
                $this->sleep($task, static fn() => $scan($pending));
            } else {
                $this->waitForRequests($task, $pending, $wait ?? $this->exec->wait(...), $waitOnce);
            }
            $done = true;
        } finally {
            if ($nested) {
                $task->setSignal(self::SIGF_SINGLE, self::SIGF_SINGLE);
            }
            if (!$done) {
                foreach ($pending as [, $waiter]) {
                    if ($waiter->grantedLock === null) {
                        $waiter->queuedOn?->withdraw($waiter);
                    } elseif ($waiter->recipient() === $task) {
                        $locked[] = $waiter->grantedLock;
                    }
                }
                $failure = null;
                foreach ($locked as [$semaphore, $generation]) {
                    if ($semaphore->resetGeneration !== $generation) {
                        continue;
                    }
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

    /**
     * @param SemaphoreRequests $pending
     * @param SemaphoreWait $wait
     */
    private function waitForRequests(Task $task, array $pending, \Closure $wait, bool $waitOnce): void
    {
        foreach ($pending as $request) {
            [, $waiter] = $request;
            $waitForSignal = static fn(): int => $wait(self::SIGF_SINGLE, $request, $pending);
            if ($waitOnce) {
                $this->sleep($task, $waitForSignal);
                // A single guest obtain returns after Wait. Drop any request still queued for that call.
                $waiter->queuedOn?->withdraw($waiter);
                continue;
            }
            while ($waiter->grantedLock === null) {
                $semaphore = $waiter->queuedOn;
                if ($semaphore?->owner === $task) {
                    // Handed to another obtain of this task while its exception handler ran this one.
                    Exec::atomic(static function () use ($semaphore, $waiter, $task): void {
                        $semaphore->withdraw($waiter);
                        $semaphore->tryObtain($task, $waiter->shared);
                        $waiter->grant($semaphore);
                    });
                    break;
                }
                $this->sleep($task, $waitForSignal);
            }
        }
    }

    /** @param \Closure(): mixed $wait */
    private function sleep(Task $task, \Closure $wait): void
    {
        $this->asleep[$task] = ($this->asleep[$task] ?? 0) + 1;
        try {
            $wait();
        } finally {
            if (--$this->asleep[$task] === 0) {
                unset($this->asleep[$task]);
            }
        }
    }
}

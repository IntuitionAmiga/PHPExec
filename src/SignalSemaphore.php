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

    /** @internal Guest owner address with no corresponding task in the scheduler. */
    public private(set) int $unmappedGuestOwner = 0;

    public private(set) int $nestCount = 0;

    public private(set) int $resetGeneration = 0;

    /** @var array<int, SemaphoreWaiter> Queued requests by object ID, in arrival order. */
    private array $waiters = [];

    /** @var \WeakMap<SemaphoreMessage, true> */
    private readonly \WeakMap $grantedBids;

    /**
     * The Exec whose tasks use the semaphore: one that can wake every waiter.
     *
     * @var \WeakReference<Exec>|null
     */
    private ?\WeakReference $exec = null;
    private int $queueCountAdjustment = 0;

    public function __construct(
        public ?string $name = null,
        public int $priority = 0,
    ) {
        $this->grantedBids = new \WeakMap();
    }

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
     * lock is wanted; or held exclusively by $task itself (either kind nests). Guest calls use
     * the queue-count word for the idle test.
     */
    public function tryObtain(Task $task, bool $shared, bool $guest = false): bool
    {
        $free = $guest ? $this->queueCount() === -1 : $this->nestCount === 0;
        $grant = $free
            || ($shared && $this->owner === null && $this->unmappedGuestOwner === 0)
            || $this->owner === $task;
        if ($grant) {
            if ($free && (!$shared || !$guest)) {
                $this->owner = $shared ? null : $task;
                $this->unmappedGuestOwner = 0;
            }
            ++$this->nestCount;
        }

        return $grant;
    }

    /** @internal Procure compares the requested owner against the current owner. */
    public function tryGuestBid(Task $task, bool $shared): bool
    {
        $owner = $shared ? null : $task;
        if ($this->queueCount() !== -1 && ($this->owner !== $owner || $this->unmappedGuestOwner !== 0)) {
            return false;
        }
        $this->owner = $owner;
        $this->unmappedGuestOwner = 0;
        ++$this->nestCount;

        return true;
    }

    /** @internal The signed ss_QueueCount word exposed to a guest. */
    public function queueCount(): int
    {
        $count = $this->nestCount + count($this->waiters) + $this->queueCountAdjustment - 1;

        return (($count & 0xFFFF) ^ 0x8000) - 0x8000;
    }

    /** @internal Apply a change to the guest counter independently of its waiters or holds. */
    public function adjustGuestQueueCount(int $delta): void
    {
        $this->queueCountAdjustment = ($this->queueCountAdjustment + $delta) & 0xFFFF;
    }

    /** @internal Apply a guest write to ss_NestCount without changing ss_QueueCount. */
    public function setGuestNestCount(int $count): void
    {
        $this->adjustGuestQueueCount($this->nestCount - $count);
        $this->nestCount = $count;
    }

    /** @internal Import the owner pointer, which can refer to a task outside the shared scheduler. */
    public function setGuestOwner(?Task $task, int $address): void
    {
        $this->owner = $task;
        $this->unmappedGuestOwner = $task === null ? $address : 0;
    }

    /** @internal Track a bid that holds this semaphore. */
    public function rememberGrant(SemaphoreMessage $bid): void
    {
        $this->grantedBids[$bid] = true;
    }

    /** @internal Stop tracking a bid after its hold has been cleared. */
    public function forgetGrant(SemaphoreMessage $bid): void
    {
        unset($this->grantedBids[$bid]);
    }

    /**
     * Reinitialise the lock when recovering from a guest's over-release.
     * This operation abandons requests without signalling or replying to them.
     * @return list<SemaphoreMessage> Bids detached from the old lock state.
     * @internal
     */
    public function resetGuestState(): array
    {
        $bids = [];
        foreach ($this->grantedBids as $bid => $_) {
            $bids[] = $bid;
        }
        foreach ($this->waiters as $waiter) {
            $waiter->setQueue(null);
            if ($waiter->bid !== null) {
                $bids[] = $waiter->bid;
            }
        }
        $this->waiters = [];
        $this->owner = null;
        $this->unmappedGuestOwner = 0;
        $this->nestCount = 0;
        $this->queueCountAdjustment = 0;
        ++$this->resetGeneration;
        foreach ($bids as $bid) {
            $bid->discardSemaphoreState();
        }

        return $bids;
    }

    /** @internal Queue a waiter, FIFO. */
    public function queue(SemaphoreWaiter $waiter): bool
    {
        if ($waiter->queuedOn !== null) {
            return false;
        }
        $this->waiters[spl_object_id($waiter)] = $waiter;
        $waiter->setQueue($this);

        return true;
    }

    /**
     * Reorder the requests visible to the guest while keeping the slots of
     * native requests that have no guest representation.
     * @param array<int, SemaphoreWaiter> $order
     * @internal
     */
    public function reorderGuestWaiters(array $order): void
    {
        $visible = [];
        foreach ($order as $waiter) {
            $id = spl_object_id($waiter);
            if (isset($this->waiters[$id])) {
                $visible[$id] = $waiter;
            }
        }
        $remaining = array_reverse($visible);
        $reordered = [];
        foreach ($this->waiters as $id => $waiter) {
            if (isset($visible[$id])) {
                $waiter = array_pop($remaining) ?? $waiter;
            }
            $reordered[spl_object_id($waiter)] = $waiter;
        }
        $this->waiters = $reordered;
    }

    /**
     * @internal The current wait queue, in arrival order.
     * @return list<SemaphoreWaiter>
     */
    public function waiters(): array
    {
        return array_values($this->waiters);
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
     * may already have dropped it as abandoned before its task's fiber unwound. Returns true if removed.
     */
    public function withdraw(SemaphoreWaiter $waiter): bool
    {
        if ($waiter->queuedOn !== $this) {
            return false;
        }
        unset($this->waiters[spl_object_id($waiter)]);
        $waiter->setQueue(null);

        return true;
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
        $abandoned = [];
        foreach ($this->waiters as $waiter) {
            if (!$waiter->isLive()) {
                $abandoned[] = $waiter;
                $this->withdraw($waiter);
            }
        }

        return $abandoned;
    }

    /** @internal Throws unless $by may release one hold now. */
    public function assertReleasableBy(Task $by, bool $guest = false): void
    {
        if ($this->nestCount === 0) {
            throw new \LogicException('Semaphore released more times than obtained');
        }
        if (!$guest && ($this->unmappedGuestOwner !== 0 || ($this->owner !== null && $this->owner !== $by))) {
            throw new \LogicException("Only the semaphore's owner can release it");
        }
    }

    /**
     * @internal Undo one hold and select the requests eligible for handoff. An exclusive bid
     * also selects nested requests from its owner. Selected requests stay queued until granted.
     *
     * @return list<SemaphoreWaiter>
     */
    public function releaseCandidates(Task $by, bool $guest = false): array
    {
        $this->assertReleasableBy($by, $guest);
        $canHandOff = !$guest || $this->queueCount() > 0;
        if (--$this->nestCount > 0) {
            return [];
        }
        $this->owner = null;
        $this->unmappedGuestOwner = 0;
        if (!$canHandOff) {
            return [];
        }

        return $this->queuedHandoffCandidates();
    }

    /** @return list<SemaphoreWaiter> Requests eligible after release of the final hold. */
    public function queuedHandoffCandidates(): array
    {
        $first = array_key_first($this->waiters);
        if ($first === null) {
            return [];
        }
        return $this->handoffCandidates($this->waiters[$first], array_slice($this->waiters, 1));
    }

    /** @internal Grant a selected request if it is still queued and the semaphore allows it. */
    public function grantQueued(SemaphoreWaiter $waiter): bool
    {
        return $waiter->queuedOn === $this
            && $this->tryObtain($waiter->recipient(), $waiter->shared)
            && $this->withdraw($waiter);
    }

    /** @internal Grant a continued 68k handoff using the current queue and destination. */
    public function grantHandoffTo(SemaphoreWaiter $waiter, SignalSemaphore $destination, int $holds): bool
    {
        if (!$this->withdraw($waiter)) {
            return false;
        }
        // The release already updated the queue-count word. Moving a request and adding
        // holds leave both queue counts as the guest callback last saw them.
        $this->adjustGuestQueueCount(1);
        $destination->nestCount += $holds;
        $destination->adjustGuestQueueCount(-$holds);

        return true;
    }

    /**
     * @param list<SemaphoreWaiter> $following
     * @return non-empty-list<SemaphoreWaiter>
     * @internal
     */
    public function handoffCandidates(SemaphoreWaiter $head, array $following): array
    {
        $candidates = [$head];
        if ($head->shared) {
            foreach ($following as $waiter) {
                if ($waiter->shared) {
                    $candidates[] = $waiter;
                }
            }

            return $candidates;
        }
        if ($head->bid === null) {
            return $candidates;
        }
        foreach ($following as $waiter) {
            if ($waiter->shared || $waiter->recipient() !== $head->recipient()) {
                continue;
            }
            $candidates[] = $waiter;
            if ($waiter->bid === null) {
                break;
            }
        }

        return $candidates;
    }
}

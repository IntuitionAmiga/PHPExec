<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use PHPExec\SemaphoreMessage;
use PHPExec\SemaphoreWaiter;
use PHPExec\Semaphores;
use PHPExec\SignalSemaphore;
use PHPExec\Task;
use PHPExec\TaskState;

/** @internal Guest addresses and live records for the shared semaphore scheduler. */
final class GuestSemaphores
{
    public const int RECORD_SIZE = 46;
    public const int PUBLIC_LIST = GuestExec::SYS_BASE + 0x214;
    public const int NEST_COUNT = 14;
    public const int WAIT_QUEUE = 16;
    public const int MULTIPLE_LINK = 28;
    public const int OWNER = 40;
    public const int QUEUE_COUNT = 44;
    public const int REQUEST_SIZE = 12;

    private readonly GuestLists $lists;
    /** @var \WeakMap<SignalSemaphore, int> */
    private readonly \WeakMap $addresses;
    /** @var \WeakMap<SignalSemaphore, array{count: int, marker: object}> Guest nest-count decrements awaiting reinitialisation. */
    private readonly \WeakMap $releaseUnderflows;
    /** @var \WeakMap<SemaphoreWaiter, int> Requests in guest-owned storage. */
    private readonly \WeakMap $guestRequests;
    /** @var \WeakMap<SemaphoreWaiter, int> Requests linked by guest code without an Exec obtain call. */
    private readonly \WeakMap $rawRequests;
    /** @var array<int, SignalSemaphore> */
    private array $records = [];
    /** @var array<int, GuestSemaphoreMessage> */
    private array $bids = [];
    /** @var array<int, int|null> Record address to pinned block, or null for static RAM. */
    private array $backing = [];
    /** @var array<int, array{references: int, name: string|null, nameBlock: int, priority: int}> */
    private array $nativeViews = [];
    /** @var array<int, true> */
    private array $publicViews = [];
    /** @var array<int, SignalSemaphore> In list order. */
    private array $publicNodes = [];
    /** @var array<int, array<int, int>> Semaphore address to live waiter IDs and their records. */
    private array $requests = [];
    /** @var array<int, array{nest: int, owner: int, queue: int}> Last visible values of independently writable fields. */
    private array $visibleFields = [];
    /** @var array<int, array<int, SemaphoreWaiter>> Last list published for each semaphore. */
    private array $projectedWaiters = [];
    /** @var array<int, int> Guest unlink operations with potentially partial link stores. */
    private array $guestUnlinks = [];
    /** @var array<int, true> Semaphore grant fields currently being written by the guest CPU. */
    private array $publishingGrants = [];
    /** @var array<int, array<int, \WeakReference<SemaphoreWaiter>>> Detached requests in live guest obtain calls. */
    private array $detachedRequests = [];

    public function __construct(
        private readonly Memory $memory,
        private readonly GuestTasks $tasks,
        private readonly Semaphores $semaphores,
        private readonly GuestPorts $ports,
    ) {
        $this->lists = new GuestLists($memory);
        $this->addresses = new \WeakMap();
        $this->releaseUnderflows = new \WeakMap();
        $this->guestRequests = new \WeakMap();
        $this->rawRequests = new \WeakMap();
        $this->lists->initialise(self::PUBLIC_LIST);
        $this->memory->writeByte(self::PUBLIC_LIST + 12, 15); // NT_SIGNALSEM
    }

    public function initialise(int $address, bool $guestInitialised = false): void
    {
        if (isset($this->records[$address])) {
            $this->assertUnused($this->records[$address], guestNest: $guestInitialised);
        }
        $storage = $this->memory->blockContaining($address, self::RECORD_SIZE);
        if ($storage !== null) {
            $this->memory->pin($storage);
        }
        if (isset($this->records[$address])) {
            $this->forget($address);
        }
        $this->backing[$address] = $storage;
        $semaphore = new SignalSemaphore();
        $this->bind($address, $semaphore, initialiseLayout: !$guestInitialised);
        if ($guestInitialised) {
            $this->readFields($address, $semaphore, ['nest' => 0, 'owner' => 0, 'queue' => 0xFFFF]);
        } else {
            $this->refreshRecord($address, $semaphore);
        }
    }

    public function resolve(int $address): SignalSemaphore
    {
        return $this->mapped($address) ?? throw new \DomainException(sprintf('Unknown 68k semaphore $%08X', $address));
    }

    public function mapped(int $address): ?SignalSemaphore
    {
        return $this->records[$address] ?? null;
    }

    /** @param \Closure(): void $writeLinks */
    public function unlinkGuestWaiter(int $address, \Closure $writeLinks): void
    {
        $this->guestUnlinks[$address] = ($this->guestUnlinks[$address] ?? 0) + 1;
        try {
            $writeLinks();
        } finally {
            $depth = ($this->guestUnlinks[$address] ?? 1) - 1;
            if ($depth === 0) {
                unset($this->guestUnlinks[$address]);
            } else {
                $this->guestUnlinks[$address] = $depth;
            }
        }
    }

    public function addressOf(SignalSemaphore $semaphore): int
    {
        return $this->addresses[$semaphore] ?? throw new \DomainException('Semaphore has no 68k record');
    }

    public function guestNestCount(SignalSemaphore $semaphore): int
    {
        return $semaphore->nestCount - ($this->releaseUnderflows[$semaphore]['count'] ?? 0);
    }

    /**
     * Keep the owner and nest count in guest RAM until the grant writes finish.
     * @template T
     * @param \Closure(): T $write
     * @return T
     */
    public function publishGuestGrant(int $address, SignalSemaphore $semaphore, \Closure $write): mixed
    {
        $alreadyPublishing = isset($this->publishingGrants[$address]);
        $this->publishingGrants[$address] = true;
        try {
            $result = $write();
        } finally {
            if (!$alreadyPublishing) {
                unset($this->publishingGrants[$address]);
            }
        }
        if (!$alreadyPublishing && $this->mapped($address) === $semaphore) {
            $this->readFields($address, $semaphore, [
                'nest' => $this->guestNestCount($semaphore) & 0xFFFF,
                'owner' => $this->ownerAddress($semaphore),
                'queue' => $this->visibleFields[$address]['queue'] ?? $this->memory->readWord($address + self::QUEUE_COUNT),
            ]);
        }

        return $result;
    }

    private function ownerAddress(SignalSemaphore $semaphore): int
    {
        return $semaphore->owner === null ? $semaphore->unmappedGuestOwner : $this->tasks->addressOf($semaphore->owner);
    }

    public function rememberBid(GuestSemaphoreMessage $bid): void
    {
        $this->ports->rememberMessage($bid);
        $this->bids[$bid->guestAddress()] = $bid;
    }

    public function bidAt(int $address): ?GuestSemaphoreMessage
    {
        return $this->bids[$address] ?? null;
    }

    /** @return array<int, GuestSemaphoreMessage> */
    public function bidsFor(Task $task): array
    {
        return array_filter($this->bids, static fn(GuestSemaphoreMessage $bid): bool => $bid->bidder === $task);
    }

    public function forgetBid(GuestSemaphoreMessage $bid): void
    {
        $address = $bid->guestAddress();
        if (($this->bids[$address] ?? null) === $bid) {
            unset($this->bids[$address]);
        }
        $this->ports->forgetMessage($bid);
    }

    public function placeRequest(SemaphoreWaiter $waiter, int $address): void
    {
        unset($this->rawRequests[$waiter]);
        $this->guestRequests[$waiter] = $address;
    }

    /** @return array{int, int} Predecessor and successor in the projected queue before a grant. */
    public function requestNeighbours(int $address, SemaphoreWaiter $waiter): array
    {
        $request = $this->requestAddress($address, $waiter);
        if ($request !== 0 && $this->lists->isLinked($request)) {
            return [$this->memory->readLong($request + 4), $this->memory->readLong($request)];
        }
        $queue = $address + self::WAIT_QUEUE;

        return [$queue, $this->memory->readLong($queue)];
    }

    public function requestAddress(int $address, SemaphoreWaiter $waiter): int
    {
        return $waiter->bid instanceof GuestSemaphoreMessage ? $waiter->bid->guestAddress()
            : ($this->guestRequests[$waiter] ?? $this->rawRequests[$waiter] ?? $this->requests[$address][spl_object_id($waiter)] ?? 0);
    }

    public function queueContainingRequest(int $request): ?SignalSemaphore
    {
        foreach ($this->projectedWaiters as $address => $waiters) {
            if (isset($waiters[$request])) {
                return $this->resolve($address);
            }
        }

        return null;
    }

    /** @return array{SignalSemaphore, SemaphoreWaiter}|null */
    public function linkedRequestAt(int $request): ?array
    {
        $semaphore = $this->queueContainingRequest($request);

        if ($semaphore === null) {
            return null;
        }
        $waiter = $this->projectedWaiters[$this->addressOf($semaphore)][$request]
            ?? throw new \LogicException('Linked guest request has no projected waiter');

        return [$semaphore, $waiter];
    }

    public function redirectReleaseHead(
        int $address, SignalSemaphore $destination, SemaphoreWaiter $removed,
        int $request, ?SignalSemaphore $source, SemaphoreWaiter $selected,
    ): ?GuestSemaphoreMessage {
        $discarded = $this->unlinkWaiter($address, $this->requestAddress($address, $removed), $destination, $removed);
        if ($source !== null && $source !== $destination) {
            $this->moveWaiter($request, $selected, $source, $destination, $address);
        }

        return $discarded;
    }

    public function stageReleaseRequest(SignalSemaphore $destination, SemaphoreWaiter $waiter, int $request): void
    {
        if (!$destination->queue($waiter)) {
            throw new \LogicException('Expected an unqueued guest semaphore request');
        }
        // The native handoff consumes the temporary entry before any guest list update.
        $destination->adjustGuestQueueCount(-1);
        if ($waiter->bid instanceof GuestSemaphoreMessage) {
            $this->rememberBid($waiter->bid);
        } else {
            $this->rawRequests[$waiter] = $request;
        }
    }

    /** @param \Closure(): void $alert */
    public function recoverReleaseUnderflow(int $address, \Closure $alert): void
    {
        $semaphore = $this->mapped($address);
        if ($semaphore === null) {
            $alert();

            return;
        }
        // The guest already decremented RAM. Move that subtraction into the
        // underflow count so a native waiter still sees the previous ledger.
        $semaphore->setGuestNestCount(($semaphore->nestCount + 1) & 0xFFFF);
        $previous = $this->releaseUnderflows[$semaphore] ?? null;
        $underflow = ['count' => ($previous['count'] ?? 0) + 1, 'marker' => new \stdClass()];
        $this->releaseUnderflows[$semaphore] = $underflow;
        try {
            $alert();
        } catch (\Throwable $error) {
            // A nested alert can already have reinitialised this record.
            if (($this->records[$address] ?? null) === $semaphore
                && $this->releaseUnderflows->offsetExists($semaphore)
                && $this->releaseUnderflows[$semaphore] === $underflow
            ) {
                if ($previous === null) {
                    unset($this->releaseUnderflows[$semaphore]);
                } else {
                    $this->releaseUnderflows[$semaphore] = $previous;
                }
                $nest = $this->guestNestCount($semaphore) & 0xFFFF;
                $this->memory->writeWord($address + self::NEST_COUNT, $nest);
                $this->visibleFields[$address]['nest'] = $nest;
            }
            throw $error;
        }
    }

    /** @return list<SemaphoreMessage>|null Bids removed by guest initialisation, or null for a new record. */
    public function importResetRecord(int $address): ?array
    {
        $semaphore = $this->records[$address] ?? null;
        if ($semaphore === null) {
            return null;
        }
        unset($this->releaseUnderflows[$semaphore]);
        $bids = $semaphore->resetGuestState();
        unset($this->projectedWaiters[$address], $this->detachedRequests[$address]);
        $this->readFields($address, $semaphore, ['nest' => 0, 'owner' => 0, 'queue' => 0xFFFF]);

        return $bids;
    }

    private function publicAddress(SignalSemaphore $semaphore): int
    {
        $address = $this->addresses[$semaphore] ?? 0;
        if ($address === 0) {
            $name = $semaphore->name;
            $address = $this->memory->allocate(self::RECORD_SIZE + ($name === null ? 0 : strlen($name) + 1));
            if ($address === 0) {
                return 0;
            }
            $this->memory->writeLong($address + 10, $name === null ? 0 : $address + self::RECORD_SIZE);
            if ($name !== null) {
                $this->memory->write($address + self::RECORD_SIZE, $name . "\0");
            }
            $this->nativeViews[$address] = ['references' => 0, 'name' => $name, 'nameBlock' => 0, 'priority' => $semaphore->priority];
            $this->bind($address, $semaphore);
            $this->memory->writeByte($address + 9, $semaphore->priority);
        }
        if (isset($this->nativeViews[$address]) && !$this->refreshNativeView($address, $semaphore)) {
            return 0;
        }

        return $address;
    }

    private function refreshNativeView(int $address, SignalSemaphore $semaphore): bool
    {
        $view = $this->nativeViews[$address] ?? throw new \LogicException('Unknown native semaphore view');
        $name = $semaphore->name;
        if ($view['name'] !== $name) {
            $nameBlock = 0;
            if ($name !== null) {
                $nameBlock = $this->memory->allocate(strlen($name) + 1);
                if ($nameBlock === 0) {
                    return false;
                }
                $this->memory->write($nameBlock, $name . "\0");
            }
            $this->memory->writeLong($address + 10, $nameBlock);
            $this->nativeViews[$address]['name'] = $name;
            $this->nativeViews[$address]['nameBlock'] = $nameBlock;
            if ($view['nameBlock'] !== 0) {
                $this->memory->release($view['nameBlock']);
            }
        }
        if ($view['priority'] !== $semaphore->priority) {
            $this->memory->writeByte($address + 9, $semaphore->priority);
        } else {
            $priority = $this->memory->readByte($address + 9);
            $semaphore->priority = $priority < 128 ? $priority : $priority - 256;
        }
        $this->nativeViews[$address]['priority'] = $semaphore->priority;

        return true;
    }

    /** @param array<int, true> $views */
    public function retainView(int $address, array &$views): void
    {
        if (isset($this->nativeViews[$address]) && !isset($views[$address])) {
            ++$this->nativeViews[$address]['references'];
            $views[$address] = true;
        }
    }

    /** @param array<int, true> $views */
    public function releaseViews(array $views): void
    {
        foreach (array_keys($views) as $address) {
            $view = $this->nativeViews[$address] ?? throw new \LogicException('Unknown native semaphore view');
            if (--$view['references'] === 0 && !$this->inUse($this->resolve($address))) {
                $this->forget($address);
            } else {
                $this->nativeViews[$address] = $view;
            }
        }
    }

    public function removedNode(int $address): ?GuestSemaphoreMessage
    {
        $semaphore = $this->records[$address] ?? null;
        if ($semaphore !== null && $this->semaphores->isPublic($semaphore)) {
            $this->semaphores->remSemaphore($semaphore);
        }
        foreach ($this->records as $semaphoreAddress => $semaphore) {
            foreach ($semaphore->waiters() as $waiter) {
                if ($this->requestAddress($semaphoreAddress, $waiter) !== $address) {
                    continue;
                }
                return $this->unlinkWaiter($semaphoreAddress, $address, $semaphore, $waiter);
            }
        }

        return null;
    }

    private function unlinkWaiter(int $address, int $request, SignalSemaphore $semaphore, SemaphoreWaiter $waiter): ?GuestSemaphoreMessage
    {
        if (!$semaphore->withdraw($waiter)) {
            return null;
        }
        unset($this->projectedWaiters[$address][$request]);
        // The list links and ss_QueueCount are independently writable.
        $semaphore->adjustGuestQueueCount(1);
        if ($waiter->bid === null && isset($this->guestRequests[$waiter])) {
            $this->detachedRequests[$address][$request] = \WeakReference::create($waiter);
        }
        $waiter->bid?->discardSemaphoreState();

        return $waiter->bid instanceof GuestSemaphoreMessage ? $waiter->bid : null;
    }

    /** Retire an entire allocation or the records in a released pool suballocation. */
    public function retireBlock(int $block, int $start = 0, int $end = 0x100000000): void
    {
        $retire = [];
        foreach ($this->backing as $address => $storage) {
            if ($storage === $block && $address < $end && $address + self::RECORD_SIZE > $start) {
                $this->assertUnused($this->resolve($address));
                $retire[] = $address;
            }
        }
        foreach ($retire as $address) {
            $this->forget($address);
        }
    }

    public function endTask(Task $task): void
    {
        if (count($this->rawRequests) !== 0) {
            foreach ($this->records as $semaphore) {
                foreach ($semaphore->waiters() as $waiter) {
                    if ($waiter->task === $task && isset($this->rawRequests[$waiter])) {
                        $semaphore->withdraw($waiter);
                    }
                }
            }
        }
        $this->collectRetired();
    }

    public function removePublicGuestRecords(): void
    {
        foreach (array_keys($this->backing) as $address) {
            $semaphore = $this->resolve($address);
            if ($this->semaphores->isPublic($semaphore)) {
                $this->semaphores->remSemaphore($semaphore);
            }
        }
    }

    public function refresh(): void
    {
        $this->collectRetired();
        $this->refreshPublicList();
        foreach ($this->records as $address => $semaphore) {
            $this->refreshRecord($address, $semaphore);
        }
    }

    /** @return list<GuestSemaphoreMessage> Bids detached by guest writes to list links. */
    public function readGuestRecords(): array
    {
        $layouts = [];
        foreach ($this->visibleFields as $address => $previous) {
            $semaphore = $this->resolve($address);
            $this->readFields($address, $semaphore, $previous);
            if (isset($this->guestUnlinks[$address])) {
                continue;
            }
            $layout = $this->linkedRequests($address + self::WAIT_QUEUE);
            if ($layout !== null) {
                $layouts[$address] = $layout;
            }
        }

        $known = $this->readKnownWaiters();
        $queues = [];
        foreach ($layouts as $address => $layout) {
            $linked = $this->resolveWaitQueue($address, $layout, $layouts, $known);
            if ($linked !== null) {
                $queues[$address] = $linked;
            }
        }
        // Move requests while both queues still refer to the original waiter or bid. The
        // removal pass would otherwise treat a transferred bid as a withdrawn bid.
        foreach ($queues as $address => $linked) {
            $semaphore = $this->resolve($address);
            foreach ($linked as $request => $waiter) {
                $source = $waiter->queuedOn;
                if ($source !== null && $source !== $semaphore) {
                    $this->moveWaiter($request, $waiter, $source, $semaphore, $address);
                }
            }
        }

        $discarded = [];
        foreach ($queues as $address => $linked) {
            foreach ($this->reconcileWaitQueue($address, $linked, $known) as $bid) {
                $discarded[] = $bid;
            }
        }

        return $discarded;
    }

    /** @return array<int, SemaphoreWaiter> */
    private function readKnownWaiters(): array
    {
        $known = [];
        foreach ($this->projectedWaiters as $waiters) {
            $known += $waiters;
        }
        foreach ($this->detachedRequests as $address => $requests) {
            foreach ($requests as $node => $reference) {
                $waiter = $reference->get();
                if ($waiter === null || !$waiter->isLive() || $waiter->grantedLock !== null || $waiter->queuedOn !== null) {
                    unset($this->detachedRequests[$address][$node]);
                    continue;
                }
                $known[$node] ??= $waiter;
            }
        }
        foreach ($known as $request => $waiter) {
            if ($waiter->grantedLock !== null || !$this->memory->isRamRange($request, self::REQUEST_SIZE)) {
                continue;
            }
            $encoded = $this->memory->readLong($request + 8);
            $waiter->setGuestShared(($encoded & 1) !== 0);
            $taskAddress = $waiter->bid instanceof GuestSemaphoreMessage
                ? $this->memory->readLong($request + GuestSemaphoreMessage::RESULT)
                : ($encoded & ~1);
            if ($waiter->bid instanceof GuestSemaphoreMessage) {
                $this->ports->refreshReplyPort($waiter->bid);
            }
            $recipient = $this->tasks->mappedTask($taskAddress);
            if ($recipient !== null && $recipient->state !== TaskState::Removed) {
                $waiter->setGuestRecipient($recipient);
            }
        }

        return $known;
    }

    /**
     * @param array<int, true> $requests
     * @param array<int, array<int, true>> $layouts
     * @param array<int, SemaphoreWaiter> $known
     * @return array<int, SemaphoreWaiter>|null
     */
    private function resolveWaitQueue(int $address, array $requests, array $layouts, array $known): ?array
    {
        $semaphore = $this->resolve($address);
        $linked = [];
        foreach ($requests as $request => $_) {
            $waiter = $known[$request] ?? $this->readRawWaiter($request);
            if ($waiter === null) {
                return null;
            }
            $source = $waiter->queuedOn;
            if ($source !== null && $source !== $semaphore) {
                $sourceAddress = $this->addressOf($source);
                if (!isset($layouts[$sourceAddress]) || isset($layouts[$sourceAddress][$request])) {
                    return null;
                }
            }
            $linked[$request] = $waiter;
        }

        return $linked;
    }

    private function moveWaiter(int $request, SemaphoreWaiter $waiter, SignalSemaphore $source, SignalSemaphore $destination, int $address): void
    {
        $sourceAddress = $this->addressOf($source);
        $source->withdraw($waiter);
        $source->adjustGuestQueueCount(1);
        unset($this->projectedWaiters[$sourceAddress][$request]);
        $destination->queue($waiter);
        $destination->adjustGuestQueueCount(-1);
        $waiter->bid?->queueOn($destination);

        $id = spl_object_id($waiter);
        if (isset($this->requests[$sourceAddress][$id])) {
            $this->requests[$address][$id] = $this->requests[$sourceAddress][$id];
            unset($this->requests[$sourceAddress][$id]);
        }
    }

    /**
     * @param array<int, SemaphoreWaiter> $linked
     * @param array<int, SemaphoreWaiter> $known
     * @return list<GuestSemaphoreMessage>
     */
    private function reconcileWaitQueue(int $address, array $linked, array $known): array
    {
        $published = $this->projectedWaiters[$address] ?? [];
        if ($linked === $published) {
            return [];
        }
        $semaphore = $this->resolve($address);
        $discarded = [];
        foreach (array_diff_key($published, $linked) as $request => $waiter) {
            $bid = $this->unlinkWaiter($address, $request, $semaphore, $waiter);
            if ($bid !== null) {
                $discarded[] = $bid;
            }
        }
        foreach (array_diff_key($linked, $published) as $request => $waiter) {
            if (!isset($known[$request])) {
                if ($waiter->bid instanceof GuestSemaphoreMessage) {
                    $this->rememberBid($waiter->bid);
                    $waiter->bid->queueOn($semaphore);
                } else {
                    $this->rawRequests[$waiter] = $request;
                }
            }
            if ($semaphore->queue($waiter)) {
                $semaphore->adjustGuestQueueCount(-1);
            }
            unset($this->detachedRequests[$address][$request]);
        }
        $semaphore->reorderGuestWaiters($linked);
        $this->projectedWaiters[$address] = $linked;

        return $discarded;
    }

    /**
     * A guest may still be writing the other half of a link. Read the queue
     * once both directions and the sentinels agree.
     * @return array<int, true>|null
     */
    private function linkedRequests(int $list): ?array
    {
        $linked = [];
        $previous = $list;
        $tail = $list + 4;
        for ($node = $this->memory->readLong($list); $node !== $tail; $node = $this->memory->readLong($node)) {
            if (isset($linked[$node]) || !$this->memory->isRamRange($node, self::REQUEST_SIZE) || $this->memory->readLong($node + 4) !== $previous) {
                return null;
            }
            $linked[$node] = true;
            $previous = $node;
        }

        return $this->memory->readLong($tail) === 0 && $this->memory->readLong($list + 8) === $previous ? $linked : null;
    }

    public function readRawWaiter(int $request, ?int $encoded = null, ?int $bidOwner = null): ?SemaphoreWaiter
    {
        $encoded ??= $this->memory->readLong($request + 8);
        $taskAddress = $encoded & ~1;
        $shared = ($encoded & 1) !== 0;
        if ($taskAddress === 0) {
            return $this->readRawBidWaiter($request, $shared, $bidOwner);
        }
        $task = $this->tasks->mappedTask($taskAddress);
        if ($task === null || $task->state === TaskState::Removed) {
            return null;
        }

        return new SemaphoreWaiter($task, $shared);
    }

    private function readRawBidWaiter(int $request, bool $shared, ?int $owner): ?SemaphoreWaiter
    {
        if (!$this->memory->isRamRange($request, GuestSemaphoreMessage::RECORD_SIZE) || $this->ports->message($request) !== null) {
            return null;
        }
        $address = $owner ?? $this->memory->readLong($request + GuestSemaphoreMessage::RESULT);
        $task = $this->tasks->mappedTask($address);
        if ($task === null || $task->state === TaskState::Removed) {
            return null;
        }
        $replyAddress = $this->memory->readLong($request + 14);
        $reply = $this->ports->resolveOrDiscover($replyAddress);
        if ($replyAddress !== 0 && $reply === null) {
            return null;
        }
        $bid = new GuestSemaphoreMessage($this->memory, $request, $task, $address, $this, $reply, $shared);

        return new SemaphoreWaiter($task, $shared, $bid);
    }

    public function publishLinked(int $address): void
    {
        $semaphore = $this->records[$address] ?? null;
        if ($semaphore === null || $this->semaphores->isPublic($semaphore)) {
            return;
        }
        $previous = $this->memory->readLong($address + 4);
        $predecessor = $this->publicNodes[$previous] ?? null;
        if ($previous !== self::PUBLIC_LIST && $predecessor === null) {
            return;
        }
        $name = $this->memory->readLong($address + 10);
        try {
            $semaphore->name = $name === 0 ? null : $this->memory->readString($name);
        } catch (BusFault|\DomainException) {
            // Enqueue never dereferences ln_Name. Leave the guest's pointer intact.
            $semaphore->name = null;
        }
        $priority = $this->memory->readByte($address + 9);
        $semaphore->priority = $priority < 128 ? $priority : $priority - 256;
        $this->semaphores->insertPublicSemaphore($semaphore, $predecessor);
        $this->refreshPublicList(alreadyLinked: true);
    }

    public function refreshPublicList(bool $alreadyLinked = false): void
    {
        foreach (array_keys($this->publicViews) as $address) {
            if (!$this->semaphores->isPublic($this->resolve($address))) {
                unset($this->publicViews[$address]);
                $this->releaseViews([$address => true]);
            }
        }
        $nodes = [];
        foreach ($this->semaphores->publicSemaphores() as $semaphore) {
            $address = $this->publicAddress($semaphore);
            if ($address !== 0) {
                $this->retainView($address, $this->publicViews);
                $nodes[$address] = $semaphore;
            }
        }
        if ($nodes === $this->publicNodes) {
            return;
        }
        if (!$alreadyLinked) {
            $this->lists->initialise(self::PUBLIC_LIST);
            foreach (array_keys($nodes) as $address) {
                $this->lists->addTail(self::PUBLIC_LIST, $address);
            }
        }
        $this->publicNodes = $nodes;
    }

    /** @param array{nest: int, owner: int, queue: int} $previous */
    private function readFields(int $address, SignalSemaphore $semaphore, array $previous): void
    {
        $publishing = isset($this->publishingGrants[$address]);
        $nest = $publishing ? $previous['nest'] : $this->memory->readWord($address + self::NEST_COUNT);
        $owner = $publishing ? $previous['owner'] : $this->memory->readLong($address + self::OWNER);
        $queue = $this->memory->readWord($address + self::QUEUE_COUNT);
        if ($nest !== $previous['nest']) {
            $underflow = $this->releaseUnderflows[$semaphore]['count'] ?? 0;
            $semaphore->setGuestNestCount(($nest + $underflow) & 0xFFFF);
        }
        if ($owner !== $previous['owner']) {
            $semaphore->setGuestOwner($this->tasks->mappedTask($owner), $owner);
        }
        if ($queue !== $previous['queue']) {
            $semaphore->adjustGuestQueueCount($queue - $previous['queue']);
        }
        $this->visibleFields[$address] = ['nest' => $nest, 'owner' => $owner, 'queue' => $queue];
    }

    private function bind(int $address, SignalSemaphore $semaphore, bool $initialiseLayout = true): void
    {
        $this->records[$address] = $semaphore;
        $this->addresses[$semaphore] = $address;
        if ($initialiseLayout) {
            $this->memory->writeByte($address + 8, 15); // NT_SIGNALSEM
            $this->lists->initialise($address + self::WAIT_QUEUE);
        }
    }

    public function refreshRecord(int $address, SignalSemaphore $semaphore): void
    {
        $waiters = $semaphore->waiters();
        $queue = $semaphore->queueCount() & 0xFFFF;
        $visible = $this->visibleFields[$address] ?? null;
        if (isset($this->publishingGrants[$address]) && $visible !== null) {
            $nest = $visible['nest'];
            $owner = $visible['owner'];
        } else {
            $nest = $this->guestNestCount($semaphore) & 0xFFFF;
            $owner = $this->ownerAddress($semaphore);
            $this->memory->writeWord($address + self::NEST_COUNT, $nest);
            $this->memory->writeLong($address + self::OWNER, $owner);
        }
        $this->memory->writeWord($address + self::QUEUE_COUNT, $queue);
        $this->visibleFields[$address] = ['nest' => $nest, 'owner' => $owner, 'queue' => $queue];
        if (isset($this->guestUnlinks[$address])) {
            return;
        }

        $requests = $this->requests[$address] ?? [];
        $live = [];
        foreach ($waiters as $waiter) {
            if (!$waiter->bid instanceof GuestSemaphoreMessage && !isset($this->guestRequests[$waiter]) && !isset($this->rawRequests[$waiter])) {
                $live[spl_object_id($waiter)] = true;
            }
        }
        foreach (array_diff_key($requests, $live) as $id => $request) {
            $this->memory->release($request);
            unset($requests[$id]);
        }
        $this->requests[$address] = $requests;
        $nodes = [];
        foreach ($waiters as $waiter) {
            if ($waiter->bid instanceof GuestSemaphoreMessage) {
                $nodes[$waiter->bid->guestAddress()] = $waiter;

                continue;
            }
            if (isset($this->rawRequests[$waiter])) {
                $nodes[$this->rawRequests[$waiter]] = $waiter;

                continue;
            }
            $id = spl_object_id($waiter);
            $task = $this->tasks->addressOf($waiter->recipient());
            if ($task === 0) {
                continue;
            }
            $request = $this->guestRequests[$waiter] ?? 0;
            if ($request === 0) {
                $request = $this->requests[$address][$id] ?? $this->memory->allocate(self::REQUEST_SIZE);
                if ($request === 0) {
                    continue;
                }
                $this->requests[$address][$id] = $request;
            }
            if (($this->projectedWaiters[$address][$request] ?? null) !== $waiter) {
                $this->memory->writeLong($request + 8, $task | ($waiter->shared ? 1 : 0));
            }
            $nodes[$request] = $waiter;
        }
        if ($nodes !== ($this->projectedWaiters[$address] ?? [])) {
            $list = $address + self::WAIT_QUEUE;
            $this->lists->initialise($list);
            foreach (array_keys($nodes) as $node) {
                $this->lists->addTail($list, $node);
                unset($this->detachedRequests[$address][$node]);
            }
            $this->projectedWaiters[$address] = $nodes;
        }
    }

    private function assertUnused(SignalSemaphore $semaphore, bool $guestNest = false): void
    {
        if ($this->inUse($semaphore, $guestNest)) {
            throw new \LogicException('68k semaphore is public, held or has waiters');
        }
    }

    private function inUse(SignalSemaphore $semaphore, bool $guestNest = false): bool
    {
        $nest = $guestNest ? $this->guestNestCount($semaphore) : $semaphore->nestCount;

        return $nest !== 0 || $semaphore->waiters() !== [] || $this->semaphores->isPublic($semaphore);
    }

    public function collectRetired(): void
    {
        foreach ($this->backing as $address => $storage) {
            if ($storage !== null && $this->memory->releasedWhilePinned($storage) && !$this->inUse($this->resolve($address))) {
                $this->forget($address);
            }
        }
        foreach ($this->nativeViews as $address => $view) {
            if ($view['references'] === 0 && !$this->inUse($this->resolve($address))) {
                $this->forget($address);
            }
        }
    }

    private function forget(int $address): void
    {
        $semaphore = $this->resolve($address);
        foreach ($this->requests[$address] ?? [] as $request) {
            $this->memory->release($request);
        }
        unset($this->records[$address], $this->addresses[$semaphore], $this->requests[$address], $this->visibleFields[$address], $this->releaseUnderflows[$semaphore]);
        unset($this->projectedWaiters[$address], $this->detachedRequests[$address]);
        $view = $this->nativeViews[$address] ?? null;
        if ($view !== null) {
            unset($this->nativeViews[$address]);
            if ($view['nameBlock'] !== 0) {
                $this->memory->release($view['nameBlock']);
            }
            $this->memory->release($address);
        } else {
            $storage = $this->backing[$address] ?? null;
            unset($this->backing[$address]);
            if ($storage !== null) {
                $this->memory->unpin($storage);
            }
        }
    }
}

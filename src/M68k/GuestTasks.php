<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use PHPExec\Exec;
use PHPExec\Task;
use PHPExec\TaskState;

/** @internal Guest addresses for tasks owned by the shared PHP scheduler. */
final class GuestTasks
{
    public const int RECORD_SIZE = 92;
    public const int FLAGS = 14;
    public const int INTERRUPT_DISABLE_NEST = 16;
    private const int SIG_ALLOC = 18;
    public const int SIG_WAIT = 22;
    public const int SIG_RECVD = 26;
    public const int SIG_EXCEPT = 30;
    public const int EXCEPT_DATA = 38;
    public const int EXCEPT_CODE = 42;
    public const int TRAP_CODE = 50;
    public const int MEMORY_LIST = 74;
    public const int EXCEPTION_PENDING = 0x20;
    public const int LAUNCH_HOOK = 0x80;
    public const int EXTENDED_TASK = 8;
    public const int EXTENSION_SIZE = 86;
    private const int EXTENSION_PARENT = 20;
    private const int EXTENSION_CHILDREN = 28;
    public const int SAVED_FRAME_SIZE = 66;
    private const array SAVED_REGISTERS = ['d0', 'd1', 'd2', 'd3', 'd4', 'd5', 'd6', 'd7', 'a0', 'a1', 'a2', 'a3', 'a4', 'a5', 'a6'];
    public const int READY_LIST = GuestExec::SYS_BASE + 0x196;
    public const int WAIT_LIST = GuestExec::SYS_BASE + 0x1A4;

    /** @var \WeakMap<Task, int> */
    private readonly \WeakMap $addresses;
    private readonly GuestLists $lists;

    /** @var array<int, \WeakReference<Task>> */
    private array $tasks = [];

    /** @var array<int, true> */
    private array $callerRecords = [];

    /** @var array<int, true> */
    private array $guestTeardowns = [];

    /** @var array<int, array{data: int, parentBlock: int|null, release: (\Closure(): void)|null}> */
    private array $extensions = [];
    private ?int $singleTaskBoot = null;
    private ?int $bootRegistration = null;
    /** @var array{task: Task, earlier: \WeakMap<Task, true>|null}|null */
    private ?array $readyBootTask = null;
    /** @var array<int, list<int>> */
    private array $projectedQueues = [];
    /** @var array<int, true> Ready tasks whose guest insertion is in progress. */
    private array $guestReadyInsertions = [];
    /** @var array<int, array{canonical: bool, linked: bool, earlier: \WeakMap<Task, true>}> */
    private array $scheduledReadyInsertions = [];
    /** @var array<int, true> Ready tasks whose links belong to an alternate ExecBase. */
    private array $alternateReadyNodes = [];
    /** @var array<int, true> Tasks whose guest wait-list insertion is in progress. */
    private array $guestWaitInsertions = [];

    public function __construct(private readonly Memory $memory, private readonly ?Exec $exec = null)
    {
        $this->addresses = new \WeakMap();
        $this->lists = new GuestLists($memory);
        foreach ([self::READY_LIST, self::WAIT_LIST] as $list) {
            $this->lists->initialise($list);
            $this->memory->writeByte($list + 12, 1); // NT_TASK
            $this->projectedQueues[$list] = [];
        }
    }

    public function addressOf(Task $task): int
    {
        $address = $this->addresses[$task] ?? 0;
        if ($address === 0) {
            $this->collectRemoved();
            $name = $task->name;
            $address = $this->memory->allocate(self::RECORD_SIZE + ($name === null ? 0 : strlen($name) + 1));
            if ($address === 0) {
                return 0;
            }
            $this->addresses[$task] = $address;
            $this->tasks[$address] = \WeakReference::create($task);
            $this->memory->writeByte($address + 8, 1); // NT_TASK
            $this->memory->writeWord($address + self::INTERRUPT_DISABLE_NEST, 0xFFFF);
            $this->initialiseTaskHandlers($address, $address + 34);
            if ($name !== null) {
                $this->memory->writeLong($address + 10, $address + self::RECORD_SIZE);
                $this->memory->write($address + self::RECORD_SIZE, $name . "\0");
            }
            // An empty tc_MemEntry list has its head and tail predecessor on the sentinels.
            $this->memory->writeLong($address + 74, $address + 78);
            $this->memory->writeLong($address + 82, $address + 74);
        }
        $this->sync($address, $task);

        return $address;
    }

    public function mappedTask(int $address): ?Task
    {
        return ($this->tasks[$address] ?? null)?->get();
    }

    public function resolve(int $address): Task
    {
        $task = $this->mappedTask($address);
        if ($task === null || $task->state === TaskState::Removed) {
            throw new \DomainException(sprintf('Unknown 68k task address $%08X', $address));
        }

        return $task;
    }

    /** @param (\Closure(): void)|null $releaseExtension Host-side fallback for task removal. */
    public function attach(Task $task, int $address, int $extension, ?\Closure $releaseExtension = null): void
    {
        $this->collectRemoved();
        if (isset($this->tasks[$address]) && !($this->isBootRegistration($address) && ($this->addresses[$task] ?? 0) === $address)) {
            throw new \LogicException('The guest Task record is already in use');
        }
        if ($extension !== 0) {
            $parent = $this->memory->readLong($extension + self::EXTENSION_PARENT);
            $parentBlock = $this->memory->blockContaining($parent, self::RECORD_SIZE);
            if ($parentBlock !== null) {
                $this->memory->pin($parentBlock);
            }
            $this->lists->initialise($extension + self::EXTENSION_CHILDREN);
            $this->extensions[$address] = ['data' => $extension, 'parentBlock' => $parentBlock, 'release' => $releaseExtension];
        }
        $this->registerCallerRecord($task, $address);
    }

    private function registerCallerRecord(Task $task, int $address): void
    {
        $this->addresses[$task] = $address;
        $this->tasks[$address] = \WeakReference::create($task);
        $this->callerRecords[$address] = true;
    }

    public function prepareBootTaskRecord(int $address, int $stack, int $top): void
    {
        $this->memory->writeByte($address + 8, 1); // NT_TASK
        $this->memory->writeLong($address + 10, GuestExec::LIB_NAME);
        $this->setStackBounds($address, $stack, $top);
        $this->setStackPointer($address, $top);
        $this->lists->initialise($address + self::MEMORY_LIST);
    }

    public function beginBootRegistration(Task $task, int $address): void
    {
        $this->bootRegistration = $address;
        $this->registerCallerRecord($task, $address);
    }

    public function isBootRegistration(int $address): bool
    {
        return $this->bootRegistration === $address;
    }

    public function queueBootTask(Task $task, int $address): void
    {
        $this->readyBootTask = ['task' => $task, 'earlier' => $this->exec?->snapshotReadyTasks()];
        $this->memory->writeByte($address + 15, 3); // TS_READY
        $this->activate($address);
    }

    public function markBootTaskRunning(int $address): void
    {
        $this->memory->writeByte($address + 15, 2); // TS_RUN
    }

    public function removeBootReadyNode(int $address): void
    {
        if ($this->isBootRegistration($address)) {
            $this->readyBootTask = null;
        }
    }

    public function finishBootRegistration(): void
    {
        $this->readyBootTask = null;
        $this->bootRegistration = null;
    }

    private function initialiseTaskHandlers(int $task, int $trapStorage): void
    {
        $this->memory->writeWord($trapStorage, $this->memory->readWord(GuestExec::TASK_TRAP_ALLOC));
        $this->memory->writeWord($trapStorage + 2, 0);
        if ($this->memory->readLong($task + self::TRAP_CODE) === 0) {
            $this->memory->writeLong($task + self::TRAP_CODE, $this->memory->readLong(GuestExec::TASK_TRAP_CODE));
        }
        if ($this->memory->readLong($task + self::EXCEPT_CODE) === 0) {
            $this->memory->writeLong($task + self::EXCEPT_CODE, $this->memory->readLong(GuestExec::TASK_EXCEPT_CODE));
        }
    }

    public function extensionOf(int $task): int
    {
        return ($this->memory->readByte($task + 14) & self::EXTENDED_TASK) !== 0
            ? $this->memory->readLong($task + 34)
            : 0;
    }

    private function orphanList(int $list): void
    {
        foreach ($this->lists->nodes($list) as $child) {
            $this->memory->writeLong($child + self::EXTENSION_PARENT, 0);
        }
        $this->lists->initialise($list);
    }

    /** @return array<int, int> Allocated address and byte count from each MemList and its entries. */
    public function memoryEntries(int $task): array
    {
        $entries = [];
        foreach ($this->memoryLists($task) as $current) {
            if (isset($entries[$current])) {
                throw new \DomainException('Invalid 68k task memory list');
            }
            $count = $this->memory->readWord($current + 14);
            $listSize = 16 + 8 * $count;
            $entries[$current] = $listSize;
            for ($offset = 16; $offset < $listSize; $offset += 8) {
                $block = $this->memory->readLong($current + $offset);
                $size = $this->memory->readLong($current + $offset + 4);
                if ($size === 0) {
                    continue;
                }
                if ($block === 0 || isset($entries[$block])) {
                    throw new \DomainException('Invalid or duplicate block in the task memory list');
                }
                $entries[$block] = $size;
            }
        }

        return $entries;
    }

    /** @return list<int> */
    private function memoryLists(int $task): array
    {
        $list = $task + self::MEMORY_LIST;
        if ($this->memory->readLong($list) === 0) {
            return [];
        }

        return iterator_to_array($this->lists->nodes($list), false);
    }

    /** @return array<int, int> */
    public function takeMemoryEntries(int $task): array
    {
        $entries = $this->memoryEntries($task);
        if ($entries !== []) {
            $this->memory->writeLong($task + self::MEMORY_LIST, 0);
        }

        return $entries;
    }

    public function setSingleTaskBoot(?int $address): void
    {
        $this->singleTaskBoot = $address;
        if ($address !== null) {
            $this->memory->writeLong(GuestExec::THIS_TASK, 0);
        }
    }

    public function activate(int $address, bool $publishCurrentTask = true): void
    {
        foreach ($this->tasks as $taskAddress => $reference) {
            $task = $reference->get();
            if ($task !== null) {
                if ($task->state === TaskState::Running && isset($this->alternateReadyNodes[$taskAddress])) {
                    $this->unlinkAlternateReadyNode($taskAddress);
                }
                $this->sync($taskAddress, $task);
            }
        }
        if ($publishCurrentTask) {
            $this->memory->writeLong(GuestExec::THIS_TASK, $address === $this->singleTaskBoot ? 0 : $address);
        }
        $this->refreshQueues();
    }

    public function restoreWaitMask(Task $task, int $mask): void
    {
        $task->setWaitMask($mask);
        $address = $this->addresses[$task] ?? 0;
        if ($address !== 0) {
            $this->memory->writeLong($address + self::SIG_WAIT, $mask);
        }
    }

    public function readSignalMasks(): void
    {
        foreach ($this->tasks as $address => $reference) {
            $task = $reference->get();
            if ($task === null || $task->state === TaskState::Removed) {
                continue;
            }
            $task->restoreGuestSignalState(
                $this->memory->readLong($address + self::SIG_ALLOC),
                $this->memory->readLong($address + self::SIG_WAIT),
                $this->memory->readLong($address + self::SIG_RECVD),
                $this->memory->readLong($address + self::SIG_EXCEPT),
                $this->hasPendingException($address),
            );
        }
    }

    public function beginGuestWaitInsertion(Task $task): void
    {
        $this->guestWaitInsertions[$this->addresses[$task]] = true;
    }

    public function finishGuestWaitInsertion(Task $task, int $address, bool $systemList): void
    {
        unset($this->guestWaitInsertions[$this->addresses[$task]]);
        if ($systemList && $this->mappedTask($address) === $task) {
            $this->projectedQueues[self::WAIT_LIST][] = $address;
        }
    }

    /** Record a guest unlink so refreshing the queues preserves its link writes. */
    public function acknowledgeWaitUnlink(int $address): void
    {
        $this->acknowledgeQueueUnlink(self::WAIT_LIST, $address);
    }

    public function acknowledgeReadyUnlink(int $address): void
    {
        $this->acknowledgeQueueUnlink(self::READY_LIST, $address);
    }

    /** Keep the existing guest links until RemTask performs the unlink. */
    public function acknowledgeTaskRemoval(int $address, TaskState $previousState): void
    {
        $this->acknowledgeQueueUnlink($previousState === TaskState::Waiting ? self::WAIT_LIST : self::READY_LIST, $address);
        unset($this->alternateReadyNodes[$address], $this->guestReadyInsertions[$address]);
    }

    private function acknowledgeQueueUnlink(int $list, int $address): void
    {
        $this->projectedQueues[$list] = array_values(array_filter(
            $this->projectedQueues[$list] ?? [],
            static fn(int $node): bool => $node !== $address,
        ));
    }

    /** Prepare the scheduler mirror for a requeue that guest code will perform. */
    public function acknowledgeReadyRequeue(int $address): void
    {
        $this->acknowledgeQueueUnlink(self::READY_LIST, $address);
        $this->finishGuestReadyInsertion($address);
    }

    public function beginGuestReadyInsertion(int $address): void
    {
        $this->guestReadyInsertions[$address] = true;
    }

    public function finishNewTaskInsertion(int $address, bool $canonical): void
    {
        if ($canonical) {
            $this->finishGuestReadyInsertion($address);
        } else {
            $this->alternateReadyNodes[$address] = true;
        }
    }

    private function unlinkAlternateReadyNode(int $address): void
    {
        $this->lists->remove($address);
        unset($this->alternateReadyNodes[$address], $this->guestReadyInsertions[$address]);
    }

    public function finishGuestReadyInsertion(int $address): void
    {
        unset($this->guestReadyInsertions[$address]);
        $ready = $this->includeReadyBootTask($this->exec?->guestTaskQueues()[0] ?? []);
        $ready = $this->includeScheduledReadyTasks($ready) ?? $ready;
        $addresses = $this->queueAddresses(self::READY_LIST, $ready);
        $before = array_values(array_filter($addresses, static fn(int $node): bool => $node !== $address));
        if (in_array($address, $addresses, true) && $before === ($this->projectedQueues[self::READY_LIST] ?? [])) {
            $this->projectedQueues[self::READY_LIST] = $addresses;
        } else {
            unset($this->projectedQueues[self::READY_LIST]);
        }
    }

    public function cancelGuestReadyInsertion(int $address): void
    {
        unset($this->guestReadyInsertions[$address]);
        unset($this->projectedQueues[self::READY_LIST]);
    }

    /** @param \WeakMap<Task, true> $earlier */
    public function beginScheduledReadyInsertion(int $address, bool $canonical, \WeakMap $earlier): void
    {
        $this->scheduledReadyInsertions[$address] = ['canonical' => $canonical, 'linked' => false, 'earlier' => $earlier];
    }

    public function linkScheduledReadyInsertion(int $address): void
    {
        $insertion = $this->scheduledReadyInsertions[$address] ?? throw new \LogicException('Ready insertion was never staged');
        $insertion['linked'] = true;
        $this->scheduledReadyInsertions[$address] = $insertion;
        if (!$insertion['canonical'] || !isset($this->projectedQueues[self::READY_LIST])) {
            return;
        }
        $previous = $this->memory->readLong($address + 4);
        $position = $previous === self::READY_LIST ? 0 : array_search($previous, $this->projectedQueues[self::READY_LIST], true);
        if ($position === false) {
            unset($this->projectedQueues[self::READY_LIST]);

            return;
        }
        array_splice($this->projectedQueues[self::READY_LIST], $position + (int) ($previous !== self::READY_LIST), 0, [$address]);
    }

    public function finishScheduledReadyInsertion(int $address, bool $committed): void
    {
        $insertion = $this->scheduledReadyInsertions[$address] ?? null;
        unset($this->scheduledReadyInsertions[$address]);
        if ($insertion === null) {
            return;
        }
        if ($committed && $insertion['canonical']) {
            $this->acknowledgeReadyRequeue($address);
        } else {
            if ($insertion['linked']) {
                $this->lists->remove($address);
            }
            if ($insertion['canonical']) {
                unset($this->projectedQueues[self::READY_LIST]);
            }
        }
    }

    public function refreshQueues(bool $includeUnmapped = false): void
    {
        if ($this->exec !== null) {
            [$ready, $waiting] = $this->exec->guestTaskQueues();
            $ready = $this->includeReadyBootTask($ready);
            if ($includeUnmapped) {
                foreach ([...$ready, ...$waiting] as $task) {
                    if (!isset($this->addresses[$task])) {
                        $this->addressOf($task);
                    }
                }
            }
            $this->projectQueue(self::READY_LIST, $ready);
            $this->projectQueue(self::WAIT_LIST, $waiting);
        }
    }

    public function publishReadyHead(): int
    {
        // Early boot only exposes tasks already represented in guest memory.
        if ($this->bootRegistration === null && $this->singleTaskBoot === null) {
            $head = $this->exec?->guestReadyHead();
            if ($head !== null) {
                $this->addressOf($head);
            }
        }
        $this->refreshQueues();

        return $this->memory->readLong(self::READY_LIST);
    }

    /**
     * @param list<Task> $ready
     * @return list<Task>
     */
    private function includeReadyBootTask(array $ready): array
    {
        $registration = $this->readyBootTask;
        if ($registration === null || in_array($registration['task'], $ready, true)) {
            return $ready;
        }
        $boot = $registration['task'];
        array_splice($ready, Exec::readyInsertionIndex($ready, $boot, $registration['earlier']), 0, [$boot]);

        return $ready;
    }

    /**
     * @param list<Task> $ready
     * @return list<Task>|null
     */
    private function includeScheduledReadyTasks(array $ready): ?array
    {
        foreach ($this->scheduledReadyInsertions as $address => $insertion) {
            if (!$insertion['canonical']) {
                continue;
            }
            if (!$insertion['linked']) {
                return null;
            }
            $task = $this->mappedTask($address);
            if ($task !== null && !in_array($task, $ready, true)) {
                array_splice($ready, Exec::readyInsertionIndex($ready, $task, $insertion['earlier']), 0, [$task]);
            }
        }

        return $ready;
    }

    /**
     * @param list<Task> $tasks
     * @return list<int>
     */
    private function queueAddresses(int $list, array $tasks): array
    {
        $addresses = [];
        foreach ($tasks as $task) {
            $address = $this->addresses[$task] ?? 0;
            if ($address !== 0 && ($list !== self::READY_LIST || !isset($this->guestReadyInsertions[$address]))) {
                $addresses[] = $address;
            }
        }
        return $addresses;
    }

    /** @param list<Task> $tasks */
    private function projectQueue(int $list, array $tasks): void
    {
        if ($list === self::READY_LIST && $this->scheduledReadyInsertions !== []) {
            $tasks = $this->includeScheduledReadyTasks($tasks);
            if ($tasks === null) {
                return;
            }
        }
        $addresses = $this->queueAddresses($list, $tasks);
        if (($this->projectedQueues[$list] ?? null) !== $addresses) {
            $this->lists->initialise($list);
            foreach ($addresses as $address) {
                $this->lists->addTail($list, $address);
            }
            $this->projectedQueues[$list] = $addresses;
        }
    }

    /** @param array<string, int> $registers */
    public function saveSchedulerFrame(int $task, array $registers): bool
    {
        $stack = (($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) === 0 ? 'a7' : 'usp';
        $sp = $registers[$stack] ?? 0;
        $frame = $sp - self::SAVED_FRAME_SIZE;
        if (!$this->schedulerFrameFits($task, $sp)) {
            $this->setStackPointer($task, $sp);

            return false;
        }
        $status = (($registers['sr'] ?? 0) << 8) | ($registers['ccr'] ?? 0);
        $values = array_map(static fn(string $name): int => $registers[$name] ?? 0, self::SAVED_REGISTERS);
        $this->memory->write($frame, pack('NnN*', $registers['pc'] ?? 0, $status, ...$values));
        $this->setStackPointer($task, $frame);

        return true;
    }

    public function schedulerFrameFits(int $task, int $stackTop): bool
    {
        return $stackTop - self::SAVED_FRAME_SIZE >= $this->memory->readLong($task + 58)
            && $stackTop <= $this->memory->readLong($task + 62);
    }

    /** @param array<string, int> $registers */
    public function restoreSchedulerFrame(int $task, int $frame, array &$registers): void
    {
        $sp = $frame + self::SAVED_FRAME_SIZE;
        if (!$this->schedulerFrameFits($task, $sp)) {
            throw new \DomainException('The saved task frame lies outside its stack');
        }
        $status = $this->memory->readWord($frame + 4);
        $registers['pc'] = $this->memory->readLong($frame);
        $registers['sr'] = $status >> 8;
        $registers['ccr'] = $status & 0x1F;
        $registers['usp'] = $sp;
        $registers['a7'] = ($registers['sr'] & GuestSupervisor::SUPERVISOR) === 0 ? $sp : ($registers['ssp'] ?? GuestInterrupts::STACK_TOP);
        foreach (self::SAVED_REGISTERS as $index => $name) {
            $registers[$name] = $this->memory->readLong($frame + 6 + 4 * $index);
        }
    }

    public function schedulerHook(int $task, bool $launch): int
    {
        $flag = $launch ? self::LAUNCH_HOOK : 0x40;
        if (($this->memory->readByte($task + self::FLAGS) & $flag) === 0) {
            return 0;
        }

        return $this->memory->readLong($task + ($launch ? 70 : 66));
    }

    public function hasPendingException(int $task): bool
    {
        return $task !== 0 && ($this->memory->readByte($task + self::FLAGS) & self::EXCEPTION_PENDING) !== 0;
    }

    public function setStackPointer(int $address, int $sp): void
    {
        $this->memory->writeLong($address + 54, $sp);
    }

    public function stackPointer(int $address): int
    {
        return $this->memory->readLong($address + 54);
    }

    public function setStackBounds(int $address, int $lower, int $upper): void
    {
        $this->memory->writeLong($address + 58, $lower);
        $this->memory->writeLong($address + 62, $upper);
    }

    public function forget(Task $task): void
    {
        $address = $this->addresses[$task] ?? 0;
        if ($address !== 0) {
            unset($this->addresses[$task]);
            $this->release($address);
        }
    }

    /** @param \Closure(): void $teardown */
    public function keepRecordDuringTeardown(int $address, \Closure $teardown): void
    {
        $this->guestTeardowns[$address] = true;
        try {
            $teardown();
        } finally {
            unset($this->guestTeardowns[$address]);
        }
    }

    private function sync(int $address, Task $task): void
    {
        $this->memory->writeByte($address + 9, $task->priority);
        $flags = $this->memory->readByte($address + self::FLAGS) & ~self::EXCEPTION_PENDING;
        $this->memory->writeByte($address + self::FLAGS, $flags | ($task->exceptionPending ? self::EXCEPTION_PENDING : 0));
        if (!$this->isBootRegistration($address) && !isset($this->guestTeardowns[$address])
            && !isset($this->guestWaitInsertions[$address]) && !isset($this->scheduledReadyInsertions[$address])
        ) {
            $this->memory->writeByte($address + 15, match ($task->state) {
                TaskState::Invalid => 0,
                TaskState::Running => 2,
                TaskState::Ready => 3,
                TaskState::Waiting => 4,
                TaskState::Removed => 6,
            });
        }
        $this->memory->writeLong($address + self::SIG_ALLOC, $task->sigAlloc);
        $this->memory->writeLong($address + self::SIG_WAIT, $task->sigWait);
        $this->memory->writeLong($address + self::SIG_RECVD, $task->sigRecvd);
        $this->memory->writeLong($address + self::SIG_EXCEPT, $task->sigExcept);
    }

    private function collectRemoved(): void
    {
        $running = $this->exec?->findTask();
        foreach ($this->tasks as $address => $reference) {
            $task = $reference->get();
            if ($task === null) {
                $this->release($address);
            } elseif ($task->state === TaskState::Removed && $task !== $running && !isset($this->guestTeardowns[$address])) {
                $this->forget($task);
            }
        }
    }

    private function release(int $address): void
    {
        if (isset($this->alternateReadyNodes[$address])) {
            $this->unlinkAlternateReadyNode($address);
        }
        if ($this->memory->readLong(GuestExec::THIS_TASK) === $address) {
            $this->memory->writeLong(GuestExec::THIS_TASK, 0);
        }
        unset(
            $this->tasks[$address],
            $this->guestWaitInsertions[$address],
            $this->guestReadyInsertions[$address],
        );
        $this->memory->writeByte($address + 15, 6); // TS_REMOVED
        $releaseExtension = $this->extensions[$address]['release'] ?? null;
        $this->detachExtension($address);
        $releaseExtension?->__invoke();
        if (isset($this->callerRecords[$address])) {
            unset($this->callerRecords[$address]);

            return;
        }
        $this->memory->release($address);
    }

    public function detachExtension(int $address): int
    {
        $extension = $this->extensions[$address] ?? null;
        if ($extension === null) {
            return 0;
        }
        unset($this->extensions[$address]);
        $data = $extension['data'];
        if ($this->memory->readLong($data + self::EXTENSION_PARENT) !== 0 && $this->lists->isLinked($data)) {
            $this->lists->remove($data);
        }
        $this->orphanList($data + self::EXTENSION_CHILDREN);
        if ($extension['parentBlock'] !== null) {
            $this->memory->unpin($extension['parentBlock']);
        }

        return $data;
    }
}

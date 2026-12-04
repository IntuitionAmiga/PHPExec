<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * ExecBase: owns the task lists and runs tasks as fibers under exec's priority rules.
 * The scheduler is preemptive at preemption points: a task gives up the CPU when it waits or ends, when
 * a call it makes readies a higher-priority task, or at a rescheduling call or checkpoint() once its
 * quantum is used up and another task of its priority is ready.
 *
 * When a task is removed before its code ends, PHP unwinds its fiber: its `finally` blocks run at
 * once, as that task (findTask() returns it, its Forbid() nesting is its own). They can't Wait().
 * @phpstan-import-type SoftInterruptOrder from Interrupts
 */
final class Exec
{
    public readonly Ports $ports;

    public readonly Interrupts $interrupts;

    public readonly Semaphores $semaphores;

    public readonly Libraries $libraries;

    public readonly Resources $resources;

    public readonly Devices $devices;

    public readonly Residents $residents;

    /** @var NodeList<Task> */
    private NodeList $ready;

    /** @var \WeakMap<Task, \Closure(): (SoftInterruptOrder|null)> */
    private readonly \WeakMap $interruptDispatchers;

    /** @var \WeakMap<\WeakMap<Task, true>, true>|null */
    private ?\WeakMap $readyTaskSnapshots = null;

    /** @var NodeList<Task> */
    private NodeList $waiting;

    /** @var \WeakMap<Task, \Fiber<null, null, void, null>> */
    private \WeakMap $fibers;

    /** @var \WeakMap<Task, \Closure(): void> */
    private \WeakMap $unstartedCleanup;

    /** @var \WeakMap<Task, list<\Closure(): void>>|null */
    private ?\WeakMap $taskExit = null;

    /** @var \WeakMap<Task, object> */
    private \WeakMap $eventWaits;

    /** @var \WeakMap<Task, true>|null */
    private ?\WeakMap $nativeSignalWaits = null;

    /** @var \WeakMap<Task, \Throwable>|null */
    private ?\WeakMap $suspendedTaskErrors = null;

    /**
     * The fibers of removed tasks while PHP unwinds them, so their cleanup still counts as their own code.
     *
     * @var \WeakMap<Task, \WeakReference<\Fiber<null, null, void, null>>>
     */
    private \WeakMap $unwinding;

    private ?Task $current = null;
    private bool $idle = false;

    /** @var \WeakMap<\Closure(?Task): void, true>|null */
    private ?\WeakMap $idleObservers = null;

    /** @var (\Closure(Task): bool)|null */
    private ?\Closure $guestDispatch = null;
    /** A task selected by the guest ready list for the next ordinary dispatch. */
    private ?Task $guestDispatchChoice = null;

    /**
     * While removed tasks' cleanups run, the tasks that removed them, innermost last. Each is running,
     * but isn't current.
     *
     * @var list<Task>
     */
    private array $removers = [];

    /** Forbid() nesting of the running task (TDNestCnt + 1). */
    private int $forbidCount = 0;

    /** Disable() nesting of the running task (IDNestCnt + 1). */
    private int $disableCount = 0;

    /** A task's cleanup runs inside any interrupt mask held by its remover. */
    private bool $maskedByRemover = false;

    /** A task's time slice when others of its priority are ready: four 50 Hz ticks, 80 ms. */
    public const int DEFAULT_QUANTUM = 80_000_000;

    private readonly Clock $clock;

    /** When the running task was dispatched, by $clock. */
    private int $sliceStart = 0;

    /** The Exec whose task is running right now, for checkpoint(). */
    private static ?Exec $dispatching = null;

    /** How deep Exec's own list updates are nested, across every Exec. No task is switched while above 0. */
    private static int $updating = 0;

    /**
     * @param int $quantum nanoseconds a task may run before another ready task of its priority gets a turn
     */
    public function __construct(
        ?Clock $clock = null,
        private readonly int $quantum = self::DEFAULT_QUANTUM,
    ) {
        if ($quantum < 1) {
            throw new \RangeException('The quantum must be at least 1 ns');
        }
        $this->clock = $clock ?? new HrtimeClock();
        $this->ready = new NodeList();
        $this->interruptDispatchers = new \WeakMap();
        $this->waiting = new NodeList();
        $this->fibers = new \WeakMap();
        $this->unstartedCleanup = new \WeakMap();
        $this->eventWaits = new \WeakMap();
        $this->unwinding = new \WeakMap();
        $this->ports = new Ports($this);
        $this->interrupts = new Interrupts($this);
        $this->semaphores = new Semaphores($this);
        $this->libraries = new Libraries($this);
        $this->resources = new Resources();
        $this->devices = new Devices($this);
        $this->residents = new Residents($this);
    }

    /**
     * Remove every task still in the system, ready ones first, then waiting ones, each in list order.
     * Each unwinds as itself, right now. Call this (or let the tasks finish) before dropping an Exec:
     * its subsystems refer back to it, so PHP can only free it through the cycle collector, at a time
     * and in an order of its choosing. A cleanup that throws doesn't stop the rest; the first failure
     * is rethrown at the end. Throws if called from inside a task.
     */
    public function shutdown(): void
    {
        if ($this->current !== null) {
            throw new \LogicException('shutdown() cannot be called from inside a task');
        }
        // Take the head each time: a task's cleanup may remove or add other tasks. A cleanup that throws
        // doesn't stop the rest; the first failure is rethrown at the end.
        $failure = null;
        while (($task = $this->ready->head() ?? $this->waiting->head()) !== null) {
            try {
                $this->remTask($task);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        $this->guestDispatch = null;
        $this->guestDispatchChoice = null;
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Best effort only: runs shutdown() when PHP frees the Exec. That happens in the cycle collector,
     * which may unwind the task fibers first, in any order, so don't rely on this; call shutdown() yourself.
     * A cleanup that throws here is reported as a warning: thrown, it would surface at whatever
     * statement happened to start the collector.
     */
    public function __destruct()
    {
        if ($this->current !== null) {
            return;
        }
        try {
            $this->shutdown();
        } catch (\Throwable $e) {
            self::reportAbandonedCleanup($e);
        }
    }

    private static function reportAbandonedCleanup(\Throwable $error): void
    {
        trigger_error('Exec was dropped without shutdown(), and a cleanup threw: ' . $error->getMessage(), E_USER_WARNING);
    }

    /**
     * Dispatch ready tasks, highest priority first, until none is ready (exec's idle loop). An exception
     * from a task ends that task and leaves run(); the other tasks stay ready. So does task code that
     * suspends its own fiber, which only Exec may do. Throws inside a task, in a soft interrupt handler,
     * and inside one of Exec's own updates (see atomic()). Where PHP refuses to switch fibers (a tick
     * function, for one), the FiberError leaves run() and the task stays ready.
     */
    public function run(): void
    {
        if ($this->current !== null) {
            throw new \LogicException('run() cannot be called from inside a task');
        }
        self::assertNotUpdating('run()');
        if (Interrupts::handling()) {
            throw new \LogicException('run() cannot be called from a soft interrupt handler');
        }
        $outside = $this->forbidCount;
        $outsideMask = $this->disableCount;
        $this->forbidCount = 0;
        $this->disableCount = 0;
        try {
            $outer = self::$dispatching;
            while (true) {
                $dispatcher = $this->interrupts->pendingOrder() === null ? null : $this->readyInterruptDispatcher();
                if ($dispatcher === null) {
                    $this->interrupts->dispatchPending();
                }
                $task = self::atomic(fn(): ?Task => $this->next($dispatcher));
                if ($task === null) {
                    break;
                }
                $this->updateIdle($task);
                $this->dispatch($task, $outer);
            }
            $this->updateIdle(null);
        } finally {
            $this->forbidCount = $outside;
            $this->disableCount = $outsideMask;
        }
    }

    /**
     * @internal Let a ready guest interrupt worker arbitrate PHP and 68k software interrupts
     * after the interrupted task sleeps or exits.
     * @param \Closure(): (SoftInterruptOrder|null) $pendingOrder
     */
    public function registerInterruptDispatcher(Task $task, \Closure $pendingOrder): void
    {
        $this->interruptDispatchers[$task] = $pendingOrder;
    }

    private function readyInterruptDispatcher(): ?Task
    {
        $dispatcher = null;
        $first = null;
        foreach ($this->interruptDispatchers as $task => $pendingOrder) {
            if ($task->state !== TaskState::Ready) {
                continue;
            }
            $order = $pendingOrder();
            if ($order !== null && ($first === null || Interrupts::runsBefore($order, $first))) {
                $dispatcher = $task;
                $first = $order;
            }
        }

        return $dispatcher;
    }

    /**
     * @internal Observe entry to idle and the first task to be dispatched on wake. The caller retains the closure.
     * @param \Closure(?Task): void $observer
     */
    public function observeIdle(\Closure $observer): void
    {
        $this->idleObservers ??= new \WeakMap();
        $this->idleObservers[$observer] = true;
    }

    /**
     * @internal Carry guest dispatcher state to the next task. The hook returns true once it is consumed.
     * @param (\Closure(Task): bool)|null $hook
     * @return (\Closure(Task): bool)|null
     */
    public function bindGuestDispatch(?\Closure $hook): ?\Closure
    {
        $previous = $this->guestDispatch;
        $this->guestDispatch = $hook;

        return $previous;
    }

    private function updateIdle(?Task $task): void
    {
        $idle = $task === null;
        if ($this->idle === $idle) {
            return;
        }
        $this->idle = $idle;
        foreach ($this->idleObservers ?? [] as $observer => $_) {
            $observer($task);
        }
    }

    /**
     * exec.library AddTask(). The code runs as the task's body; returning from it ends the task. The
     * task gets fresh signal state, and runs at once if it outranks the caller. A removed task may be
     * added again; one already in the system throws.
     *
     * @param \Closure(): void $code
     * @param (\Closure(): void)|null $discardUnstarted releases resources acquired before the task first runs
     */
    public function addTask(Task $task, \Closure $code, ?\Closure $discardUnstarted = null): Task
    {
        if ($task->state !== TaskState::Invalid && $task->state !== TaskState::Removed) {
            throw new \LogicException('Task is already in the system');
        }
        self::atomic(function () use ($task, $code, $discardUnstarted): void {
            $this->fibers[$task] = new \Fiber(function () use ($task, $code): void {
                $this->runTaskCode($task, $code);
            });
            if ($discardUnstarted !== null) {
                $this->unstartedCleanup[$task] = $discardUnstarted;
            }
            $task->reset($this);
            $task->enter(TaskState::Ready);
            $this->enqueueReady($task);
        });
        $this->reschedule();

        return $task;
    }

    /**
     * @internal Release adapter resources when the running task's code has unwound.
     * @param \Closure(): void $cleanup
     */
    public function onTaskExit(\Closure $cleanup): void
    {
        $task = $this->running();
        $this->assertOwnFiber($task);
        $this->taskExit ??= new \WeakMap();
        $this->taskExit[$task] = [...($this->taskExit[$task] ?? []), $cleanup];
    }

    /** @param \Closure(): void $code */
    private function runTaskCode(Task $task, \Closure $code): void
    {
        try {
            try {
                $code();
            } finally {
                $cleanups = $this->taskExit[$task] ?? [];
                unset($this->taskExit[$task]);
                $failure = null;
                foreach (array_reverse($cleanups) as $cleanup) {
                    try {
                        $cleanup();
                    } catch (\Throwable $e) {
                        $failure ??= $e;
                    }
                }
                if ($failure !== null) {
                    throw $failure;
                }
            }
        } catch (\Throwable $error) {
            // The collector can unwind a suspended Fiber before calling the Exec destructor.
            if ($this->current === null && ($task->state === TaskState::Ready || $task->state === TaskState::Waiting)) {
                self::reportAbandonedCleanup($error);

                return;
            }

            throw $error;
        }
    }

    /**
     * exec.library FindTask(). With no name, the running task, or the task being unwound (null
     * outside run()). With a name, the first match on the ready list, then the wait list, then the
     * running task, then the tasks removing the ones being unwound, innermost first.
     */
    public function findTask(?string $name = null): ?Task
    {
        if ($name === null) {
            return $this->current;
        }

        return $this->ready->findName($name)
            ?? $this->waiting->findName($name)
            ?? ($this->current?->name === $name ? $this->current : null)
            ?? array_find(array_reverse($this->removers), static fn(Task $remover): bool => $remover->name === $name);
    }

    /**
     * @internal Ready and waiting tasks in scheduler order, for the guest ExecBase lists.
     * @return array{list<Task>, list<Task>}
     */
    public function guestTaskQueues(): array
    {
        return [$this->ready->toArray(), $this->waiting->toArray()];
    }

    /**
     * @internal Tasks already queued before a guest-only insertion.
     * Re-enqueuing a task removes it from the snapshot.
     * @return \WeakMap<Task, true>
     */
    public function snapshotReadyTasks(): \WeakMap
    {
        $snapshot = new \WeakMap();
        foreach ($this->ready->toArray() as $task) {
            $snapshot[$task] = true;
        }
        $this->readyTaskSnapshots ??= new \WeakMap();
        $this->readyTaskSnapshots[$snapshot] = true;

        return $snapshot;
    }

    /**
     * @internal Find the position of a task that was linked in the guest before more tasks could become ready.
     * @param list<Task> $ready
     * @param \WeakMap<Task, true>|null $earlier
     */
    public static function readyInsertionIndex(array $ready, Task $task, ?\WeakMap $earlier): int
    {
        foreach ($ready as $position => $candidate) {
            if ($candidate->priority < $task->priority
                || ($candidate->priority === $task->priority && !isset($earlier[$candidate]))
            ) {
                return $position;
            }
        }

        return count($ready);
    }

    /** @param \WeakMap<Task, true>|null $earlier */
    private function enqueueReady(Task $task, ?\WeakMap $earlier = null): void
    {
        if ($earlier === null) {
            $this->ready->enqueue($task);
        } else {
            $ready = $this->ready->toArray();
            $index = self::readyInsertionIndex($ready, $task, $earlier);
            $this->ready->insert($task, $ready[$index - 1] ?? null);
        }
        foreach ($this->readyTaskSnapshots ?? [] as $snapshot => $_) {
            unset($snapshot[$task]);
        }
    }

    /** @internal The next task available to Dispatch(). */
    public function guestReadyHead(): ?Task
    {
        return $this->ready->head();
    }

    /** @internal Whether Exec's ready queue starts with this task. */
    public function isGuestReadyHead(Task $task): bool
    {
        return $this->guestReadyHead() === $task;
    }

    /**
     * exec.library RemTask(). Without a task, removes the caller, which never runs again. Removing
     * another task unwinds its fiber at once, as that task, and then may switch tasks. Throws if the
     * task is not in the system, or belongs to another Exec, and for the caller from a soft interrupt.
     * A removed task's cleanup can't remove a task that is removing it.
     */
    public function remTask(?Task $task = null): void
    {
        $task ??= $this->running();
        $this->assertOwns($task);
        if ($task === $this->current && $task->state === TaskState::Removed) {
            return; // already being removed: this is its own cleanup asking again
        }
        if ($task === $this->current) {
            $this->beginCurrentTaskRemoval();
            $this->suspend();

            return;
        }
        $this->removeOtherTask($task);
    }

    /**
     * @internal Mark a guest task removed before its guest cleanup, then discard its Fiber.
     * @param \Closure(): void $teardown
     */
    public function removeGuestTask(Task $task, \Closure $teardown): void
    {
        $this->assertOwns($task);
        $this->removeOtherTask($task, $teardown);
    }

    /** @param (\Closure(): void)|null $teardown */
    private function removeOtherTask(Task $task, ?\Closure $teardown = null): void
    {
        self::atomic(function () use ($task): void {
            match ($task->state) {
                TaskState::Ready => $this->ready->remove($task),
                TaskState::Waiting => $this->waiting->remove($task),
                default => throw new \LogicException(
                    in_array($task, $this->removers, true) ? 'Cannot RemTask() a task that is removing this one' : 'Task is not in the system',
                ),
            };
            $task->enter(TaskState::Removed);
        });
        try {
            try {
                $teardown?->__invoke();
            } finally {
                $held = $this->discard($task);
            }
        } finally {
            $this->reschedule();
        }
        if ($held) {
            throw self::heldElsewhere($task);
        }
    }

    /** @internal Mark the outgoing task before its guest Dispatch vector runs. */
    public function beginCurrentTaskRemoval(): void
    {
        $task = $this->running();
        $this->assertSelfRemovalContext($task);
        $task->enter(TaskState::Removed);
    }

    /** @internal Complete removal when the guest reaches the original Dispatch entry. */
    public function dispatchRemovedTask(?Task $selected = null): void
    {
        $task = $this->running();
        $this->assertSelfRemovalContext($task);
        if ($task->state !== TaskState::Removed) {
            throw new \LogicException('Dispatch requires a removed task');
        }
        if ($selected?->state === TaskState::Ready && $selected !== $this->ready->head()) {
            $this->guestDispatchChoice = $selected;
        }
        $this->suspend();
    }

    private function assertSelfRemovalContext(Task $task): void
    {
        if (Interrupts::handling()) {
            throw new \LogicException('A soft interrupt handler cannot RemTask() itself');
        }
        $this->assertOwnFiber($task);
        self::assertNotUpdating('RemTask() itself');
    }

    /**
     * exec.library SetTaskPri(). Returns the old priority; may switch tasks. Throws for a task that is not
     * in the system, or belongs to another Exec.
     */
    public function setTaskPri(Task $task, int $priority): int
    {
        $this->assertOwns($task);
        if (!in_array($task->state, [TaskState::Ready, TaskState::Running, TaskState::Waiting], true)) {
            throw new \LogicException('Task is not in the system');
        }
        $old = $task->priority;
        self::atomic(function () use ($task, $priority): void {
            $task->changePriority($priority);
            if ($task->state === TaskState::Ready) {
                $this->ready->remove($task);
                $this->enqueueReady($task);
            }
        });
        $this->reschedule();

        return $old;
    }

    /**
     * exec.library Wait(). Returns at once if any of $signals already arrived; otherwise sleeps
     * until one does. The returned signals are cleared. The task's exception handler runs each time it
     * is woken. Throws outside a task, in a soft interrupt handler, while the task is being removed,
     * and from a task of another Exec.
     */
    public function wait(int $signals): int
    {
        $task = $this->waitingTask();
        $waits = $this->nativeSignalWaits ??= new \WeakMap();
        $outerMask = isset($waits[$task]) ? $task->sigWait : null;
        $waits[$task] = true;
        $task->setWaitMask($signals);
        try {
            while (($task->sigRecvd & $task->sigWait) === 0) {
                $this->suspendWaiting($task, $task->sigWait);
            }

            return $task->take($task->sigWait);
        } finally {
            if ($outerMask === null) {
                unset($waits[$task]);
            } else {
                $task->setWaitMask($outerMask);
            }
        }
    }

    /** @internal Park the running guest once. The guest checks its live masks after waking. */
    public function sleepForGuestSignal(): void
    {
        $task = $this->waitingTask();
        $this->suspendWaiting($task, $task->sigWait);
    }

    /** @internal Park the running task for a device event without allocating a guest signal bit. */
    public function waitForEvent(object $event): void
    {
        $task = $this->waitingTask();
        $outerMask = isset($this->nativeSignalWaits[$task]) ? $task->sigWait : null;
        $this->eventWaits[$task] = $event;
        try {
            $this->suspendWaiting($task, 0);
        } finally {
            unset($this->eventWaits[$task]);
            if ($outerMask !== null) {
                $task->setWaitMask($outerMask);
            }
        }
    }

    /** @internal Device input makes tasks waiting for the same event runnable. */
    public function wakeForEvent(object $event): void
    {
        self::atomic(function () use ($event): void {
            foreach ($this->eventWaits as $task => $waitingFor) {
                if ($waitingFor === $event && $task->state === TaskState::Waiting) {
                    $this->wakeWaiting($task);
                }
            }
        });
        $this->reschedule();
    }

    /** @internal Unwind a suspended call when the task is next dispatched. */
    public function interruptSuspendedTask(Task $task, \Throwable $error): void
    {
        $this->assertOwns($task);
        self::atomic(function () use ($task, $error): void {
            if (($this->fibers[$task] ?? null)?->isSuspended() !== true) {
                return;
            }
            $this->suspendedTaskErrors ??= new \WeakMap();
            $this->suspendedTaskErrors[$task] ??= $error;
            if ($task->state === TaskState::Waiting) {
                $this->wakeWaiting($task);
            }
        });
    }

    private function waitingTask(): Task
    {
        $task = $this->running();
        if ($task->state === TaskState::Removed) {
            throw new \LogicException('A task that is being removed cannot Wait()');
        }
        if (Interrupts::handling()) {
            throw new \LogicException('A soft interrupt handler cannot Wait()');
        }
        $this->assertOwnFiber($task);
        self::assertNotUpdating('Wait()');

        return $task;
    }

    private function suspendWaiting(Task $task, int $signals): void
    {
        self::atomic(function () use ($task, $signals): void {
            $task->setWaitMask($signals);
            $task->enter(TaskState::Waiting);
            $this->waiting->addTail($task);
        });
        $this->suspend();
    }

    private function wakeWaiting(Task $task): void
    {
        $this->waiting->remove($task);
        $task->enter(TaskState::Ready);
        $this->enqueueReady($task);
    }

    /**
     * exec.library Signal(). Posts $signals to $task; if it was waiting for one of them, or for an
     * exception signal, it becomes ready, and runs at once if it outranks the caller (not under Forbid,
     * and not when called from outside a task). Signalling the running task runs its exception handler
     * at once; under Forbid() (a soft interrupt handler included), at the last Permit(); and if the caller
     * is a task of another Exec that it runs, at its next scheduling point back in its own code.
     * A scheduling point even when nobody wakes, so it ends an expired quantum. Throws, changing
     * nothing, for a task of another Exec. Only exec's 32 signal bits are kept.
     */
    public function signal(Task $task, int $signals): void
    {
        $this->postSignal($task, $signals);
        if ($task === $this->current) {
            $this->deliverException($task);
        }
        $this->reschedule();
    }

    /** @internal Post signals without dispatching. Returns true if the task moved to the ready queue. */
    public function postSignal(Task $task, int $signals): bool
    {
        $this->assertOwns($task);

        return self::atomic(function () use ($task, $signals): bool {
            if (!$task->receive($signals)) {
                return false;
            }
            $this->wakeWaiting($task);

            return true;
        });
    }

    /** @internal Wake a waiting task after the guest has posted a matching signal. */
    public function wakeForGuestSignal(Task $task): bool
    {
        $this->assertOwns($task);

        return self::atomic(function () use ($task): bool {
            if ($task->state !== TaskState::Waiting) {
                return false;
            }
            $this->wakeWaiting($task);

            return true;
        });
    }

    /** exec.library Disable(). Defer software interrupts and task preemption until Enable() or a wait. */
    public function disable(): void
    {
        ++$this->disableCount;
    }

    /** exec.library Enable(). Restore interrupt delivery after the last matching call. */
    public function enable(): void
    {
        if ($this->disableCount === 0) {
            throw new \LogicException('Enable() without Disable()');
        }
        if (--$this->disableCount === 0) {
            $this->forbidden($this->interrupts->dispatchPending(...));
        }
    }

    /** @internal Whether software interrupt delivery is masked in this execution context. */
    public function interruptsDisabled(): bool
    {
        return $this->nativeInterruptsDisabled() || $this->current?->guestSoftwareInterruptsMasked === true;
    }

    private function nativeInterruptsDisabled(): bool
    {
        return $this->disableCount > 0 || $this->maskedByRemover;
    }

    /**
     * exec.library Forbid(). Stops other tasks being scheduled until the last Permit(), or until this
     * task waits.
     */
    public function forbid(): void
    {
        ++$this->forbidCount;
    }

    /**
     * exec.library Permit(). Undoes one Forbid(); the last one makes any deferred switch happen now.
     * Throws without a Forbid().
     */
    public function permit(): void
    {
        if ($this->forbidCount === 0) {
            throw new \LogicException('Permit() without Forbid()');
        }
        if (--$this->forbidCount === 0) {
            $this->reschedule();
        }
    }

    /**
     * A preemption point. Instrumented task code calls this at the top of every loop and function body;
     * any task may call it. If a higher-priority task is ready, or the running task's quantum is used up
     * and another task of its priority is ready, the running task gives up the CPU here. Outside a task,
     * under Forbid(), and inside one of Exec's own updates (see atomic()), it does nothing.
     */
    public static function checkpoint(): void
    {
        self::$dispatching?->reschedule();
    }

    /**
     * @internal exec.library Schedule(). The guest dispatcher has already checked whether it may schedule.
     * @param \WeakMap<Task, true>|null $earlierReadyTasks
     */
    public function scheduleGuestTask(
        bool $quantumExpired,
        int $guestNestingHolds,
        bool $exceptionPending,
        bool $switchVectorEntered = false,
        ?\WeakMap $earlierReadyTasks = null,
    ): void {
        $this->reschedule(
            rotateReadyQueue: $quantumExpired,
            switchVectorEntered: $switchVectorEntered,
            allowedForbidCount: $guestNestingHolds,
            redispatch: $exceptionPending,
            earlierReadyTasks: $earlierReadyTasks,
        );
    }

    /** @internal exec.library Switch(). Requeue the guest without checking its remaining quantum. */
    public function switchGuestTask(int $guestNestingHolds): void
    {
        $this->reschedule(rotateReadyQueue: true, switchVectorEntered: true, allowedForbidCount: $guestNestingHolds);
    }

    /**
     * @internal Run $update, one of Exec's own multi-step changes to its lists and the state that goes
     * with them, with no task switch inside it, whatever PHP code it happens to run (a property hook, a
     * destructor). A switch that code asks for is left to the next scheduling point. Exec's Disable(),
     * in effect, for PHP code that runs where it isn't expected.
     *
     * @template R
     * @param \Closure(): R $update
     * @return R
     */
    public static function atomic(\Closure $update): mixed
    {
        ++self::$updating;
        try {
            return $update();
        } finally {
            --self::$updating;
        }
    }

    /**
     * @internal Run $code between Forbid() and Permit(), even if it throws.
     * A guest callback can balance Permit() and defer preemption to the instruction boundary.
     *
     * @template R
     * @param \Closure(): R $code
     * @return R
     */
    public function forbidden(\Closure $code, bool $deferPreemption = false): mixed
    {
        $this->forbid();
        try {
            return $code();
        } finally {
            if ($deferPreemption) {
                self::atomic($this->permit(...));
            } else {
                $this->permit();
            }
        }
    }

    /** exec.library AllocSignal(), for the running task. */
    public function allocSignal(int $number = -1): int
    {
        return $this->running()->allocSignal($number);
    }

    /** exec.library FreeSignal(), for the running task. */
    public function freeSignal(int $number): void
    {
        $this->running()->freeSignal($number);
    }

    /**
     * exec.library SetSignal(), for the running task. Like Signal, it runs the task's exception handler
     * at once (or at its next scheduling point) if that leaves an enabled exception signal pending.
     */
    public function setSignal(int $new, int $mask): int
    {
        $task = $this->running();
        $old = $task->setSignal($new, $mask);
        $this->deliverException($task);

        return $old;
    }

    /**
     * exec.library SetExcept(), for the running task. Runs the task's exception handler at once (or at its
     * next scheduling point, as for Signal) if an enabled exception signal is pending.
     */
    public function setExcept(int $new, int $mask): int
    {
        $task = $this->running();
        $old = $task->setExcept($new, $mask);
        $this->deliverException($task);

        return $old;
    }

    /** @internal The running task; throws outside one. */
    public function running(): Task
    {
        return $this->current ?? throw new \LogicException('Only a running task can do this');
    }

    /** @internal The Exec whose task is running right now, if any. */
    public static function active(): ?self
    {
        return self::$dispatching;
    }

    /**
     * True when the code running now is $task's own (its cleanup included, while it is removed), not a
     * task of another Exec that it is running.
     */
    private function inOwnFiber(Task $task): bool
    {
        $fiber = \Fiber::getCurrent();

        return $fiber !== null && $fiber === ($this->fibers[$task] ?? ($this->unwinding[$task] ?? null)?->get());
    }

    private function assertOwns(Task $task): void
    {
        if ($task->isForeignTo($this)) {
            throw new \LogicException('Task belongs to another Exec');
        }
    }

    private function assertOwnFiber(Task $task): void
    {
        if (!$this->inOwnFiber($task)) {
            throw new \LogicException('Only code running as the task itself can do this');
        }
    }

    /**
     * Take the next ready task off the list and make it the running one, or return null when none is
     * ready. The clock is read first, so a clock that throws leaves the task ready.
     */
    private function next(?Task $interruptDispatcher): ?Task
    {
        $selected = $this->guestDispatchChoice;
        if ($selected !== null && $selected->state !== TaskState::Ready) {
            $this->guestDispatchChoice = $selected = null;
        }
        $task = $interruptDispatcher ?? $selected ?? $this->ready->head();
        if ($task !== null) {
            if (!isset($this->fibers[$task])) {
                throw new \LogicException('Task has no code');
            }
            $this->sliceStart = $this->clock->nanoseconds();
            if ($interruptDispatcher === null) {
                $this->guestDispatchChoice = null;
            }
            $this->ready->remove($task);
            $this->current = $task;
            $task->enter(TaskState::Running);
            self::$dispatching = $this;
            if ($this->guestDispatch !== null && ($this->guestDispatch)($task)) {
                $this->guestDispatch = null;
            }
        }

        return $task;
    }

    /** Run $task, made the running one by next(), until it switches away or ends. */
    private function dispatch(Task $task, ?Exec $outer): void
    {
        $fiber = $this->fibers[$task] ?? throw new \LogicException('Task has no code');
        // Still running but suspended: the task's code called Fiber::suspend() itself.
        $foreign = false;
        try {
            $fiber->isStarted() ? $fiber->resume() : $fiber->start();
            $foreign = !$fiber->isTerminated() && $task->state === TaskState::Running;
        } catch (\FiberError $e) {
            // Not from the task's code, which would have ended it: PHP refused to switch to it here.
            if (!$fiber->isTerminated()) {
                self::atomic(function () use ($task): void {
                    $task->enter(TaskState::Ready);
                    $this->ready->addHead($task);
                });
            }

            throw $e;
        } finally {
            self::$dispatching = $outer;
            $ended = $foreign || $fiber->isTerminated() || $task->state === TaskState::Removed;
            unset($fiber);
            $this->current = null;
            try {
                $held = $ended && $this->discard($task);
            } finally {
                $this->forbidCount = 0;
                $this->disableCount = 0;
            }
        }
        if ($foreign) {
            throw new \LogicException('Task code suspended its own fiber; only Exec may do that');
        }
        if ($held) {
            throw self::heldElsewhere($task);
        }
    }

    /**
     * Drop a removed task's fiber. If it was suspended, PHP unwinds it here, so run that as the task.
     * Task code that keeps its own fiber in a local variable only delays that to the cycle collector,
     * which is run here. If something else still holds the fiber, it can't be unwound now: this returns
     * true, for the caller to throw once its own bookkeeping is done, and the cleanup runs whenever the
     * fiber is let go, as nobody in particular.
     */
    private function discard(Task $task): bool
    {
        $task->enter(TaskState::Removed);
        $caller = $this->current;
        $callerNest = $this->forbidCount;
        $callerMask = $this->disableCount;
        $maskedByRemover = $this->maskedByRemover;
        $removers = $this->removers;
        if ($caller !== null) {
            $this->removers[] = $caller;
        }
        $fiber = isset($this->fibers[$task]) ? \WeakReference::create($this->fibers[$task]) : null;
        $cleanup = $fiber?->get()?->isStarted() === false ? ($this->unstartedCleanup[$task] ?? null) : null;
        if ($fiber !== null) {
            $this->unwinding[$task] = $fiber;
        }
        $removerMasked = $this->interruptsDisabled();
        $this->current = $task;
        $this->maskedByRemover = $removerMasked;
        $this->disableCount = 0;
        try {
            unset($this->fibers[$task], $this->unstartedCleanup[$task]);
            unset($this->suspendedTaskErrors[$task]);
            $cleanup?->__invoke();
            if (self::stillSuspended($fiber)) {
                gc_collect_cycles();
            }
        } finally {
            unset($this->unwinding[$task]);
            $this->current = $caller;
            $this->removers = $removers;
            $this->forbidCount = $callerNest;
            $this->disableCount = $callerMask;
            $this->maskedByRemover = $maskedByRemover;
        }
        return self::stillSuspended($fiber);
    }

    private static function heldElsewhere(Task $task): \LogicException
    {
        $name = $task->name ?? '(unnamed)';

        return new \LogicException("Task {$name} is removed, but its fiber is held elsewhere, so its cleanup runs only when that goes");
    }

    /** @param \WeakReference<\Fiber<null, null, void, null>>|null $fiber */
    private static function stillSuspended(?\WeakReference $fiber): bool
    {
        return $fiber?->get()?->isTerminated() === false;
    }

    /**
     * Give the CPU to a ready task that outranks the running one, or to the next ready task of the same
     * priority once the running one's quantum is used up. A preempted task goes behind its equals.
     * A supplied rotation decision takes precedence over the native time slice.
     * @param \WeakMap<Task, true>|null $earlierReadyTasks
     */
    private function reschedule(
        ?bool $rotateReadyQueue = null,
        bool $switchVectorEntered = false,
        int $allowedForbidCount = 0,
        bool $redispatch = false,
        ?\WeakMap $earlierReadyTasks = null,
    ): void {
        // atomic() by hand: this runs at every preemption point.
        if (self::$updating > 0) {
            return;
        }
        ++self::$updating;
        try {
            $switch = $this->preempt($rotateReadyQueue, $allowedForbidCount, $redispatch, $earlierReadyTasks);
        } finally {
            --self::$updating;
        }
        $task = $this->current;
        if ($switch) {
            $this->suspend(orStay: true, switchVectorEntered: $switchVectorEntered);
        } elseif ($task !== null && ($task->sigRecvd & $task->sigExcept) !== 0) {
            $this->deliverException($task);
        }
    }

    /**
     * Put the running task back on the ready list if it should give way.
     * @param \WeakMap<Task, true>|null $earlierReadyTasks
     */
    private function preempt(?bool $rotateReadyQueue, int $allowedForbidCount, bool $redispatch, ?\WeakMap $earlierReadyTasks): bool
    {
        $current = $this->current;
        if ($current?->state !== TaskState::Running || $this->forbidCount > $allowedForbidCount || $this->nativeInterruptsDisabled()) {
            return false;
        }
        if (!$redispatch) {
            $best = $this->ready->head();
            if ($best === null) {
                return false;
            }
            $outranked = $best->priority > $current->priority;
            $rotate = $rotateReadyQueue ?? ($best->priority === $current->priority
                && $this->clock->nanoseconds() - $this->sliceStart >= $this->quantum);
            if (!$outranked && !$rotate) {
                return false;
            }
        }
        // A task running another Exec can only switch once it gets back to its own code.
        if (!$this->inOwnFiber($current)) {
            return false;
        }
        $current->enter(TaskState::Ready);
        $this->enqueueReady($current, $earlierReadyTasks);

        return true;
    }

    private static function assertNotUpdating(string $call): void
    {
        if (self::$updating > 0) {
            throw new \LogicException("Cannot {$call} in the middle of one of Exec's own updates");
        }
    }

    /**
     * Switch away from the running task. Keep its Forbid() and Disable() nesting on its own stack.
     * Restore both when the task runs again or unwinds, so a Wait() breaks them only while it is away.
     * PHP refuses to switch fibers in some places, a tick function for one. Then the task stays running,
     * taken back off the list it was put on, and the FiberError is thrown, or, with $orStay, dropped.
     */
    private function suspend(bool $orStay = false, bool $switchVectorEntered = false): void
    {
        $task = $this->running();
        $cancelGuestSwitch = null;
        if ($task->state !== TaskState::Removed) {
            try {
                $cancelGuestSwitch = $task->runGuestSwitch(launch: false, switchVectorEntered: $switchVectorEntered);
            } catch (\Throwable $error) {
                $this->keepRunning($task);

                throw $error;
            }
        }
        $nest = $this->forbidCount;
        $mask = $this->disableCount;
        $this->forbidCount = 0;
        $this->disableCount = 0;
        try {
            try {
                \Fiber::suspend();
            } finally {
                // Late unwinding may run while a different task owns the scheduler.
                if ($this->current === $task) {
                    $this->forbidCount = $nest;
                    $this->disableCount = $mask;
                }
            }
        } catch (\FiberError $e) {
            $this->keepRunning($task);
            self::atomic(static fn() => $cancelGuestSwitch?->__invoke());
            if ($orStay) {
                return;
            }

            throw $e;
        }
        $interruption = $this->suspendedTaskErrors[$task] ?? null;
        if ($interruption !== null) {
            unset($this->suspendedTaskErrors[$task]);

            throw $interruption;
        }
        $task->launchGuest();
    }

    /**
     * Run $task's exception handler if one of its exception signals is pending, but only in its own code
     * (which includes its cleanup while it is removed) and not under Forbid(), which soft interrupt
     * handlers also run under. Otherwise the exception waits for the next scheduling point where it can
     * run: the last Permit(), or back in the task's own code if it is running another Exec.
     */
    private function deliverException(?Task $task): void
    {
        if (
            $task !== null
            && self::$updating === 0
            && $this->forbidCount === 0
            && !$this->nativeInterruptsDisabled()
            && ($task->sigRecvd & $task->sigExcept) !== 0
            && $this->inOwnFiber($task)
        ) {
            $task->runException();
        }
    }

    /** Undo what was done to switch $task away, when the switch didn't happen. */
    private function keepRunning(Task $task): void
    {
        self::atomic(function () use ($task): void {
            match ($task->state) {
                TaskState::Ready => $this->ready->remove($task),
                TaskState::Waiting => $this->waiting->remove($task),
                default => null,
            };
            $task->enter(TaskState::Running);
        });
    }
}

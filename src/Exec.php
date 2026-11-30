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

    /** @var NodeList<Task> */
    private NodeList $waiting;

    /** @var \WeakMap<Task, \Fiber<null, null, void, null>> */
    private \WeakMap $fibers;

    /**
     * The fibers of removed tasks while PHP unwinds them, so their cleanup still counts as their own code.
     *
     * @var \WeakMap<Task, \WeakReference<\Fiber<null, null, void, null>>>
     */
    private \WeakMap $unwinding;

    private ?Task $current = null;

    /**
     * While removed tasks' cleanups run, the tasks that removed them, innermost last. Each is running,
     * but isn't current.
     *
     * @var list<Task>
     */
    private array $removers = [];

    /** Forbid() nesting of the running task (TDNestCnt + 1). */
    private int $forbidCount = 0;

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
        $this->waiting = new NodeList();
        $this->fibers = new \WeakMap();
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
            trigger_error('Exec was dropped without shutdown(), and a cleanup threw: ' . $e->getMessage(), E_USER_WARNING);
        }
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
        $this->forbidCount = 0;
        try {
            $outer = self::$dispatching;
            while (($task = self::atomic($this->next(...))) !== null) {
                $this->dispatch($task, $outer);
            }
        } finally {
            $this->forbidCount = $outside;
        }
    }

    /**
     * exec.library AddTask(). The code runs as the task's body; returning from it ends the task. The
     * task gets fresh signal state, and runs at once if it outranks the caller. A removed task may be
     * added again; one already in the system throws.
     *
     * @param \Closure(): void $code
     */
    public function addTask(Task $task, \Closure $code): Task
    {
        if ($task->state !== TaskState::Invalid && $task->state !== TaskState::Removed) {
            throw new \LogicException('Task is already in the system');
        }
        self::atomic(function () use ($task, $code): void {
            $this->fibers[$task] = new \Fiber($code);
            $task->reset($this);
            $task->enter(TaskState::Ready);
            $this->ready->enqueue($task);
        });
        $this->reschedule();

        return $task;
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
            if (Interrupts::handling()) {
                throw new \LogicException('A soft interrupt handler cannot RemTask() itself');
            }
            $this->assertOwnFiber($task);
            self::assertNotUpdating('RemTask() itself');
            $task->enter(TaskState::Removed);
            $this->suspend();

            return;
        }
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
            $held = $this->discard($task);
        } finally {
            $this->reschedule();
        }
        if ($held) {
            throw self::heldElsewhere($task);
        }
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
                $this->ready->enqueue($task);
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
        $task = $this->running();
        if ($task->state === TaskState::Removed) {
            throw new \LogicException('A task that is being removed cannot Wait()');
        }
        if (Interrupts::handling()) {
            throw new \LogicException('A soft interrupt handler cannot Wait()');
        }
        $this->assertOwnFiber($task);
        self::assertNotUpdating('Wait()');
        while (($task->sigRecvd & $signals) === 0) {
            self::atomic(function () use ($task, $signals): void {
                $task->waitFor($signals);
                $this->waiting->addTail($task);
            });
            $this->suspend();
        }

        return $task->take($signals);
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
        $this->assertOwns($task);
        self::atomic(function () use ($task, $signals): void {
            // receive() is true only for a waiting task, so never for the running one.
            if ($task->receive($signals)) {
                $this->waiting->remove($task);
                $task->enter(TaskState::Ready);
                $this->ready->enqueue($task);
            }
        });
        if ($task === $this->current) {
            $this->deliverException($task);
        }
        $this->reschedule();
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
     *
     * @template R
     * @param \Closure(): R $code
     * @return R
     */
    public function forbidden(\Closure $code): mixed
    {
        $this->forbid();
        try {
            return $code();
        } finally {
            $this->permit();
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
    private function next(): ?Task
    {
        $task = $this->ready->head();
        if ($task !== null) {
            if (!isset($this->fibers[$task])) {
                throw new \LogicException('Task has no code');
            }
            $this->sliceStart = $this->clock->nanoseconds();
            $this->ready->remove($task);
            $this->current = $task;
            $task->enter(TaskState::Running);
            self::$dispatching = $this;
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
        $removers = $this->removers;
        if ($caller !== null) {
            $this->removers[] = $caller;
        }
        $fiber = isset($this->fibers[$task]) ? \WeakReference::create($this->fibers[$task]) : null;
        if ($fiber !== null) {
            $this->unwinding[$task] = $fiber;
        }
        $this->current = $task;
        try {
            unset($this->fibers[$task]);
            if (self::stillSuspended($fiber)) {
                gc_collect_cycles();
            }
        } finally {
            unset($this->unwinding[$task]);
            $this->current = $caller;
            $this->removers = $removers;
            $this->forbidCount = $callerNest;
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
     */
    private function reschedule(): void
    {
        // atomic() by hand: this runs at every preemption point.
        if (self::$updating > 0) {
            return;
        }
        ++self::$updating;
        try {
            $switch = $this->preempt();
        } finally {
            --self::$updating;
        }
        $task = $this->current;
        if ($switch) {
            $this->suspend(orStay: true);
        } elseif ($task !== null && ($task->sigRecvd & $task->sigExcept) !== 0) {
            $this->deliverException($task);
        }
    }

    /** Put the running task back on the ready list if it should give way; true if it was. */
    private function preempt(): bool
    {
        $current = $this->current;
        $best = $this->ready->head();
        if ($current?->state !== TaskState::Running || $this->forbidCount > 0 || $best === null) {
            return false;
        }
        $outranked = $best->priority > $current->priority;
        $sliceOver = $best->priority === $current->priority
            && $this->clock->nanoseconds() - $this->sliceStart >= $this->quantum;
        // Only the task's own fiber can be suspended. If it is running another Exec right now, the switch
        // waits for its next scheduling point back in its own code.
        if ((!$outranked && !$sliceOver) || !$this->inOwnFiber($current)) {
            return false;
        }
        $current->enter(TaskState::Ready);
        $this->ready->enqueue($current);

        return true;
    }

    private static function assertNotUpdating(string $call): void
    {
        if (self::$updating > 0) {
            throw new \LogicException("Cannot {$call} in the middle of one of Exec's own updates");
        }
    }

    /**
     * Switch away from the running task. Its Forbid() nesting is kept on its own stack and restored
     * when it next runs, or while it is unwound, so a Wait() breaks a Forbid() only while it is away.
     * PHP refuses to switch fibers in some places, a tick function for one. Then the task stays running,
     * taken back off the list it was put on, and the FiberError is thrown, or, with $orStay, dropped.
     */
    private function suspend(bool $orStay = false): void
    {
        $task = $this->current;
        $nest = $this->forbidCount;
        $this->forbidCount = 0;
        try {
            \Fiber::suspend();
        } catch (\FiberError $e) {
            $this->keepRunning($this->running());
            if ($orStay) {
                return;
            }

            throw $e;
        } finally {
            // Not if the task is unwound late, while some other task runs: that one's nesting stays.
            if ($this->current === $task) {
                $this->forbidCount = $nest;
            }
        }
        $this->running()->runException();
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
            && $this->forbidCount === 0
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

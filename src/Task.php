<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's task control block (struct Task). Scheduling state is changed only by Exec.
 */
final class Task implements Node
{
    public private(set) TaskState $state = TaskState::Invalid;

    /** Signals received and not yet taken (tc_SigRecvd). */
    public private(set) int $sigRecvd = 0;

    /** Signals the task is waiting for (tc_SigWait). */
    public private(set) int $sigWait = 0;

    /** Signals that raise a task exception (tc_SigExcept). */
    public private(set) int $sigExcept = 0;

    /**
     * The task's exception handler (tc_ExceptCode). Called in the task with the signals that raised it;
     * returns the signals to enable for exceptions again.
     *
     * @var (\Closure(int): int)|null
     */
    public ?\Closure $exceptCode = null;

    /** Allocated signal bits (tc_SigAlloc). The low 16 are reserved for the system (SYS_SIGALLOC in exec/tasks.h). */
    public private(set) int $sigAlloc = 0xFFFF;

    /** Counts the times the task has been added, so a request left by an earlier run can be told apart. */
    public private(set) int $run = 0;

    /**
     * The Exec the task was last added to. Weak, so a task kept by its user doesn't keep the Exec alive.
     *
     * @var \WeakReference<Exec>|null
     */
    private ?\WeakReference $exec = null;

    /** Exec's signal masks are 32 bits wide (ULONG). */
    private const int ALL_SIGNALS = 0xFFFF_FFFF;

    public function __construct(
        public readonly ?string $name = null,
        public private(set) int $priority = 0,
    ) {
        Priority::check($this->priority);
    }

    /** @internal Called by Exec when it moves the task between states. */
    public function enter(TaskState $state): void
    {
        $this->state = $state;
    }

    /** @internal Called by Exec::addTask(): a task starts with no signals and only the system ones allocated. */
    public function reset(Exec $exec): void
    {
        $this->exec = \WeakReference::create($exec);
        ++$this->run;
        $this->sigRecvd = 0;
        $this->sigWait = 0;
        $this->sigExcept = 0;
        $this->sigAlloc = 0xFFFF;
    }

    /** @internal True when the task was last added to an Exec other than $exec. */
    public function isForeignTo(Exec $exec): bool
    {
        return $this->exec !== null && $this->exec->get() !== $exec;
    }

    /** @internal Called by Exec::setTaskPri(). */
    public function changePriority(int $priority): void
    {
        $this->priority = Priority::check($priority);
    }

    /**
     * @internal Record incoming signals. True when the task is waiting and they include one it waits
     * for, or one that raises an exception.
     */
    public function receive(int $signals): bool
    {
        $signals &= self::ALL_SIGNALS;
        $this->sigRecvd |= $signals;

        return $this->state === TaskState::Waiting && ($signals & ($this->sigWait | $this->sigExcept)) !== 0;
    }

    /**
     * @internal Use Exec::setExcept(). exec.library SetExcept(). Sets the exception bits in $mask to $new;
     * returns the previous exception signals.
     */
    public function setExcept(int $new, int $mask): int
    {
        $old = $this->sigExcept;
        $this->sigExcept = ($old & ~$mask) | ($new & $mask & self::ALL_SIGNALS);

        return $old;
    }

    /**
     * @internal Exec's task exception dispatch. If exception signals are pending and there is a handler,
     * take them out of both masks, call the handler, and re-enable the signals it returns.
     */
    public function runException(): void
    {
        // Loop: the handler may post and re-enable its own signals.
        while ($this->exceptCode !== null && ($signals = $this->sigRecvd & $this->sigExcept) !== 0) {
            $this->sigExcept &= ~$signals;
            $this->sigRecvd &= ~$signals;
            $this->sigExcept |= ($this->exceptCode)($signals) & self::ALL_SIGNALS;
        }
    }

    /** @internal Take (return and clear) the received signals in $mask. */
    public function take(int $mask): int
    {
        $taken = $this->sigRecvd & $mask;
        $this->sigRecvd &= ~$taken;

        return $taken;
    }

    /**
     * @internal Use Exec::allocSignal(). exec.library AllocSignal(). Claims bit $number, or the highest
     * free bit for -1, and clears it from the received, exception and wait masks. Returns the bit
     * number, or -1 when it is taken or none is free. Throws for a number outside -1..31.
     */
    public function allocSignal(int $number = -1): int
    {
        if ($number !== -1) {
            SignalBit::check($number);
        }
        $candidates = $number === -1 ? range(31, 0) : [$number];
        foreach ($candidates as $bit) {
            if (($this->sigAlloc & 1 << $bit) === 0) {
                $this->sigAlloc |= 1 << $bit;
                $this->sigRecvd &= ~(1 << $bit);
                $this->sigExcept &= ~(1 << $bit);
                $this->sigWait &= ~(1 << $bit);

                return $bit;
            }
        }

        return -1;
    }

    /** @internal Use Exec::freeSignal(). exec.library FreeSignal(). Freeing -1 does nothing. */
    public function freeSignal(int $number): void
    {
        if ($number === -1) {
            return;
        }
        $this->sigAlloc &= ~(1 << SignalBit::check($number));
    }

    /**
     * @internal Use Exec::setSignal(). exec.library SetSignal(). Sets the received bits in $mask to $new;
     * returns all previous bits.
     */
    public function setSignal(int $new, int $mask): int
    {
        $old = $this->sigRecvd;
        $this->sigRecvd = ($old & ~$mask) | ($new & $mask & self::ALL_SIGNALS);

        return $old;
    }

    /** @internal Start waiting for $mask. */
    public function waitFor(int $mask): void
    {
        $this->sigWait = $mask;
        $this->enter(TaskState::Waiting);
    }
}

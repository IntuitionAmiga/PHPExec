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
    public const int DEFAULT_SIGNAL_ALLOCATION = 0xFFFF;

    public private(set) TaskState $state = TaskState::Invalid;

    /** Signals received and not yet taken (tc_SigRecvd). */
    public private(set) int $sigRecvd = 0;

    /** Signals requested by the last wait (tc_SigWait). */
    public private(set) int $sigWait = 0;

    /** Signals that raise a task exception (tc_SigExcept). */
    public private(set) int $sigExcept = 0;

    /** The task's pending exception request (TF_EXCEPT). */
    public private(set) bool $exceptionPending = false;

    /**
     * The task's exception handler (tc_ExceptCode). Called in the task with the signals that raised it;
     * returns the signals to enable for exceptions again.
     *
     * @var (\Closure(int): int)|null
     */
    public ?\Closure $exceptCode = null;

    /** @var (\Closure(bool): bool)|null */
    private ?\Closure $guestException = null;

    /** @var (\Closure(bool, bool): ((\Closure(): void)|null))|null */
    private ?\Closure $guestSwitch = null;
    private bool $guestExceptionDeferred = false;

    /** Whether the current guest execution context defers PHP software interrupts. */
    public private(set) bool $guestSoftwareInterruptsMasked = false;

    /** Allocated signal bits (tc_SigAlloc). By default the system reserves the low 16 bits. */
    public private(set) int $sigAlloc;

    private readonly int $initialSignalAllocation;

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
        int $initialSignalAllocation = self::DEFAULT_SIGNAL_ALLOCATION,
    ) {
        Priority::check($this->priority);
        $this->initialSignalAllocation = $initialSignalAllocation & self::ALL_SIGNALS;
        $this->sigAlloc = $this->initialSignalAllocation;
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
        $this->exceptionPending = false;
        $this->guestExceptionDeferred = false;
        $this->guestSoftwareInterruptsMasked = false;
        $this->sigAlloc = $this->initialSignalAllocation;
    }

    /** @internal Publish the guest's software interrupt mask to Exec. */
    public function setGuestSoftwareInterruptMask(bool $masked): void
    {
        $this->guestSoftwareInterruptsMasked = $masked;
    }

    /** @internal True when the task was last added to an Exec other than $exec. */
    public function isForeignTo(Exec $exec): bool
    {
        return $this->exec !== null && $this->exec->get() !== $exec;
    }

    /** @internal Updates the task priority for Exec and the guest ABI. */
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
        $this->exceptionPending = $this->exceptionPending || ($signals & $this->sigExcept) !== 0;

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
        $this->exceptionPending = $this->exceptionPending || ($this->sigRecvd & $this->sigExcept) !== 0;

        return $old;
    }

    /**
     * @internal Exec's task exception dispatch. If exception signals are pending and there is a handler,
     * take them out of both masks, call the handler, and re-enable the signals it returns.
     */
    public function runException(bool $forceGuest = false, bool $guestLaunch = false): void
    {
        if ($this->guestException !== null) {
            if ($this->guestExceptionDeferred && !$forceGuest && !$guestLaunch) {
                return;
            }
            $this->guestExceptionDeferred = false;
            $this->exceptionPending = $this->exceptionPending || $forceGuest;
            if ($this->exceptionPending && ($this->guestException)($guestLaunch)) {
                return;
            }
        }
        // Loop: the handler may post and re-enable its own signals.
        $this->exceptionPending = false;
        while ($this->exceptCode !== null && ($this->sigRecvd & $this->sigExcept) !== 0) {
            $this->exceptionPending = false;
            $this->enableExceptionSignals(($this->exceptCode)($this->takeExceptionSignals()));
        }
    }

    /** @internal tc_Launch cleared the exception option for the current dispatch. */
    public function deferGuestException(): void
    {
        $this->guestExceptionDeferred = true;
    }

    /** @internal Take the delivered signals out of both masks while the exception handler runs. */
    public function takeExceptionSignals(): int
    {
        $signals = $this->sigRecvd & $this->sigExcept;
        $this->sigExcept &= ~$signals;
        $this->sigRecvd &= ~$signals;

        return $signals;
    }

    /** @internal Restore bits returned by the exception handler without posting signals. */
    public function enableExceptionSignals(int $signals): void
    {
        $this->sigExcept |= $signals & self::ALL_SIGNALS;
    }

    /**
     * @internal
     * @param (\Closure(bool): bool)|null $handler Receives whether the task is launching. Returns false if the guest has no handler.
     * @return (\Closure(bool): bool)|null
     */
    public function bindGuestException(?\Closure $handler): ?\Closure
    {
        $previous = $this->guestException;
        $this->guestException = $handler;

        return $previous;
    }

    /**
     * @internal
     * @param (\Closure(bool, bool): ((\Closure(): void)|null))|null $hook Receives whether the task is launching and whether Switch has run.
     * @return (\Closure(bool, bool): ((\Closure(): void)|null))|null
     */
    public function bindGuestSwitch(?\Closure $hook): ?\Closure
    {
        $previous = $this->guestSwitch;
        $this->guestSwitch = $hook;

        return $previous;
    }

    /**
     * @internal Run the guest scheduler hook without entering another scheduling operation.
     * @return (\Closure(): void)|null Optional guest launch, or rollback if the outgoing switch fails.
     */
    public function runGuestSwitch(bool $launch, bool $switchVectorEntered = false): ?\Closure
    {
        $hook = $this->guestSwitch;

        return $hook === null ? null : Exec::atomic(static fn(): ?\Closure => $hook($launch, $switchVectorEntered));
    }

    /** @internal Run the task's launch hook and pending exceptions before entering its saved context. */
    public function launchGuest(): void
    {
        $this->guestExceptionDeferred = false;
        $launch = $this->runGuestSwitch(launch: true);
        if ($launch === null) {
            $this->runException(guestLaunch: true);
        } else {
            $launch();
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
        $this->exceptionPending = $this->exceptionPending || ($this->sigRecvd & $this->sigExcept) !== 0;

        return $old;
    }

    /** @internal Record the wait mask, even if a signal was already received. */
    public function setWaitMask(int $mask): void
    {
        $this->sigWait = $mask;
    }

    /** @internal Import the signal fields and exception request from the running guest's RAM. */
    public function restoreGuestSignalState(int $allocated, int $waiting, int $received, int $exception, bool $exceptionPending): void
    {
        $this->sigAlloc = $allocated;
        if ($waiting !== ($this->sigWait & self::ALL_SIGNALS)) {
            $this->sigWait = $waiting;
        }
        $this->sigRecvd = $received;
        $this->sigExcept = $exception;
        $this->exceptionPending = $exceptionPending;
    }
}

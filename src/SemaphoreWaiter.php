<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * @internal A queued request for a semaphore (struct SemaphoreRequest): a blocked task, or a
 * Procure() bid to reply. It belongs to one run of its task.
 */
final class SemaphoreWaiter
{
    /** @var array{SignalSemaphore, int}|null The granted semaphore and its reset generation. */
    public private(set) ?array $grantedLock = null;

    public private(set) ?SignalSemaphore $queuedOn = null;

    /** The run of the task that queued it (Task::$run when it was made). */
    public readonly int $run;

    public private(set) bool $shared;

    /** @var array{Task, int}|null The task and run currently named by an edited guest request. */
    private ?array $redirectedRecipient = null;

    public function __construct(
        public readonly Task $task,
        bool $shared,
        public readonly ?SemaphoreMessage $bid = null,
    ) {
        $this->run = $task->run;
        $this->shared = $shared;
    }

    /** @internal Apply the live mode bit of a request projected into guest RAM. */
    public function setGuestShared(bool $shared): void
    {
        $this->shared = $shared;
    }

    public function recipient(): Task
    {
        return $this->redirectedRecipient[0] ?? $this->task;
    }

    /** @internal Apply the guest task pointer while preserving the original request's lifetime. */
    public function setGuestRecipient(Task $task): void
    {
        if ($this->recipient() !== $task) {
            $this->redirectedRecipient = $task === $this->task ? null : [$task, $task->run];
        }
    }

    public function grant(SignalSemaphore $semaphore): void
    {
        $this->grantedLock = [$semaphore, $semaphore->resetGeneration];
    }

    /** @internal Update the request's current queue, including after a guest relinks it. */
    public function setQueue(?SignalSemaphore $semaphore): void
    {
        $this->queuedOn = $semaphore;
    }

    /** False once the submitting or receiving task run has ended. */
    public function isLive(): bool
    {
        if ($this->task->state === TaskState::Removed || $this->task->run !== $this->run) {
            return false;
        }
        $recipient = $this->redirectedRecipient;

        return $recipient === null || ($recipient[0]->state !== TaskState::Removed && $recipient[0]->run === $recipient[1]);
    }
}

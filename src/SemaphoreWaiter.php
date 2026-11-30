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
    public private(set) bool $granted = false;

    /** The run of the task that queued it (Task::$run when it was made). */
    public readonly int $run;

    public function __construct(
        public readonly Task $task,
        public readonly bool $shared,
        public readonly ?SemaphoreMessage $bid = null,
    ) {
        $this->run = $task->run;
    }

    public function grant(): void
    {
        $this->granted = true;
    }

    /** False once the run that queued it has ended. */
    public function isLive(): bool
    {
        return $this->task->state !== TaskState::Removed && $this->task->run === $this->run;
    }
}

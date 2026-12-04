<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's struct SemaphoreMessage: a Procure() bid. When it is replied, $semaphore says whether the
 * bid was granted (the semaphore) or withdrawn (null). $shared replaces V39's SM_SHARED name marker.
 */
class SemaphoreMessage extends Message
{
    public private(set) ?SignalSemaphore $semaphore = null;

    /** The semaphore this bid is queued on, waiting to be granted. */
    public private(set) ?SignalSemaphore $pendingOn = null;

    public function __construct(
        ?string $name = null,
        int $priority = 0,
        ?MsgPort $replyPort = null,
        public readonly bool $shared = false,
    ) {
        parent::__construct($name, $priority, $replyPort);
    }

    /** @internal Try to obtain the semaphore without enqueuing the bid. */
    public function tryObtain(SignalSemaphore $semaphore, Task $task): bool
    {
        return $semaphore->tryObtain($task, $this->shared);
    }

    /** @internal The bid is now queued on $semaphore. */
    public function queueOn(SignalSemaphore $semaphore): void
    {
        $this->pendingOn = $semaphore;
    }

    /** @internal Record the outcome of the bid: granted ($semaphore) or withdrawn (null). It is no longer queued. */
    public function grantTo(?SignalSemaphore $semaphore): void
    {
        $this->discardSemaphoreState();
        $this->semaphore = $semaphore;
        $semaphore?->rememberGrant($this);
    }

    /** @internal Record the handoff before guest code publishes the outcome. */
    public function grantFromGuestHandoff(SignalSemaphore $semaphore): void
    {
        $this->grantTo($semaphore);
    }

    /** @internal Drop a bid's association without reporting an outcome or replying. */
    final public function discardSemaphoreState(): void
    {
        $this->semaphore?->forgetGrant($this);
        $this->semaphore = null;
        $this->pendingOn = null;
    }
}

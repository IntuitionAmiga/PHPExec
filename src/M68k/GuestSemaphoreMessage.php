<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use PHPExec\MsgPort;
use PHPExec\SemaphoreMessage;
use PHPExec\SignalSemaphore;
use PHPExec\Task;

/** @internal A Procure bid whose outcome is visible in the caller's SemaphoreMessage. */
final class GuestSemaphoreMessage extends SemaphoreMessage implements GuestMessageRecord
{
    use GuestMessageStorage;

    public const int RECORD_SIZE = 24;
    public const int RESULT = 20;

    public function __construct(
        Memory $memory,
        public readonly int $address,
        public readonly Task $bidder,
        private readonly int $taskAddress,
        private readonly GuestSemaphores $semaphores,
        ?MsgPort $replyPort,
        bool $shared,
    ) {
        parent::__construct(replyPort: $replyPort, shared: $shared);
        $this->memory = $memory;
    }

    public function tryObtain(SignalSemaphore $semaphore, Task $task): bool
    {
        return $semaphore->tryGuestBid($task, $this->shared);
    }

    public function queueOn(SignalSemaphore $semaphore): void
    {
        $alreadyQueued = $this->pendingOn !== null;
        parent::queueOn($semaphore);
        if (!$alreadyQueued) {
            $this->memory?->writeLong($this->address + 8, (int) $this->shared);
            $this->memory?->writeLong($this->address + self::RESULT, $this->taskAddress);
        }
    }

    public function grantTo(?SignalSemaphore $semaphore): void
    {
        parent::grantTo($semaphore);
        $this->memory?->writeLong($this->address + 8, 0);
        $this->memory?->writeLong($this->address + self::RESULT, $semaphore === null ? 0 : $this->semaphores->addressOf($semaphore));
    }

    public function recordGuestGrant(SignalSemaphore $semaphore): void
    {
        parent::grantTo($semaphore);
    }

    public function grantFromGuestHandoff(SignalSemaphore $semaphore): void
    {
        $this->recordGuestGrant($semaphore);
    }
}

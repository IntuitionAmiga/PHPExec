<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use PHPExec\MessageState;
use PHPExec\MsgPort;

/** @internal Common guest header updates for message types that use PHP Exec queues. */
trait GuestMessageStorage
{
    private ?Memory $memory;

    public function guestAddress(): int
    {
        return $this->address;
    }

    public function detach(): void
    {
        $this->memory = null;
        $this->replyPort = null;
    }

    /** @internal Publish the node type before the port action can wake its receiver. */
    public function queue(MsgPort $port, MessageState $state): void
    {
        parent::queue($port, $state);
        $this->memory?->writeByte($this->address + 8, $state === MessageState::Replied ? 7 : 5);
    }

    /** @internal A reply without a destination returns ownership to the sender. */
    public function mark(MessageState $state): void
    {
        parent::mark($state);
        if ($state === MessageState::Free) {
            $this->memory?->writeByte($this->address + 8, 6); // NT_FREEMSG
        }
    }
}

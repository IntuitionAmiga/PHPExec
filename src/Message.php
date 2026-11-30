<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's struct Message. Extend it to carry a payload. A message is on at most one port at a time.
 */
class Message implements Node
{
    public private(set) MessageState $state = MessageState::Unused;

    /** The port this message is queued on, if any. */
    public private(set) ?MsgPort $queuedOn = null;

    public function __construct(
        public readonly ?string $name = null,
        public readonly int $priority = 0,
        public ?MsgPort $replyPort = null,
    ) {}

    /** @internal Called by Ports when the message is put on $port. */
    public function queue(MsgPort $port, MessageState $state): void
    {
        if ($this->queuedOn !== null) {
            throw new \LogicException('Message is already on a port');
        }
        $this->queuedOn = $port;
        $this->state = $state;
    }

    /** @internal Called when the message is taken off its port. */
    public function dequeue(): void
    {
        $this->queuedOn = null;
    }

    /**
     * @internal Set the message's state without queuing it (a reply with no port, IO started or created,
     * or IO whose BeginIO threw).
     */
    public function mark(MessageState $state): void
    {
        $this->state = $state;
    }
}

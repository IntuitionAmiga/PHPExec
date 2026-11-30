<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's struct MsgPort: a queue of messages plus what to do when one arrives. Signal ports signal
 * $sigTask with bit $sigBit; SoftInt ports cause $softInt (exec keeps that in mp_SigTask).
 * Name and priority may be set before AddPort(), as in exec. Don't change them while the port is
 * public: the list is not re-sorted.
 */
final class MsgPort implements Node
{
    public int $sigBit {
        set {
            $this->sigBit = SignalBit::check($value);
        }
    }

    /** The signal mask for $sigBit, as Wait() and Signal() take it. */
    public int $sigMask {
        get => 1 << $this->sigBit;
    }

    /** The run of $sigTask that made the port with CreateMsgPort() (Task::$run then), or null. */
    public private(set) ?int $createdInRun = null;

    /** @var NodeList<Message> */
    private NodeList $messages;

    public function __construct(
        public ?string $name = null,
        public int $priority = 0,
        public ?Task $sigTask = null,
        int $sigBit = 0,
        public PortAction $action = PortAction::Signal,
        public ?Interrupt $softInt = null,
    ) {
        $this->sigBit = $sigBit;
        $this->messages = new NodeList();
    }

    /** @internal Called by CreateMsgPort() with the run of the task it made the port for. */
    public function createdBy(int $run): void
    {
        $this->createdInRun = $run;
    }

    /** @internal Append $message (already marked queued on this port). */
    public function add(Message $message): void
    {
        $this->messages->addTail($message);
    }

    /** @internal Remove and return the first message. */
    public function take(): ?Message
    {
        return Exec::atomic(function (): ?Message {
            $message = $this->messages->remHead();
            $message?->dequeue();

            return $message;
        });
    }

    /** @internal Unlink $message from this port wherever it is in the queue. */
    public function remove(Message $message): void
    {
        Exec::atomic(function () use ($message): void {
            $this->messages->remove($message);
            $message->dequeue();
        });
    }

    /** @internal The first message, left in place. */
    public function first(): ?Message
    {
        return $this->messages->head();
    }
}

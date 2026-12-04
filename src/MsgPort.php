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
 * @phpstan-type PortNotification array{Task|Interrupt|(\Closure(): void)|null, int}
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

    /** @var (\Closure(Message, MessageState): void)|null */
    private ?\Closure $projectEnqueue = null;
    /** @var (\Closure(Message): void)|null */
    private ?\Closure $projectDequeue = null;

    /** @var (\Closure(): PortNotification)|null */
    private ?\Closure $readNotification = null;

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

    /**
     * @internal Keep a guest port's list and delivery settings available to PHP Exec.
     * @param (\Closure(Message, MessageState): void)|null $enqueue
     * @param (\Closure(Message): void)|null $dequeue
     * @param (\Closure(): PortNotification)|null $readNotification
     */
    public function projectQueue(?\Closure $enqueue, ?\Closure $dequeue, ?\Closure $readNotification = null): void
    {
        if (!$this->messages->isEmpty()) {
            throw new \LogicException('Queue projection can only be changed on an empty port');
        }
        $this->projectEnqueue = $enqueue;
        $this->projectDequeue = $dequeue;
        $this->readNotification = $readNotification;
    }

    /**
     * @internal The current notification target and signal mask. The creation fields remain available for deletion.
     * @return PortNotification
     */
    public function notification(): array
    {
        if ($this->readNotification !== null) {
            return ($this->readNotification)();
        }
        $target = match ($this->action) {
            PortAction::Signal => $this->sigTask,
            PortAction::SoftInt => $this->softInt,
            PortAction::Ignore => null,
        };

        return [$target, $this->sigMask];
    }

    /** @internal Queue the message before the port action can wake its receiver. */
    public function enqueue(Message $message, MessageState $state, bool $project = true): void
    {
        if ($message->queuedOn !== null) {
            throw new \LogicException('Message is already on a port');
        }
        if ($project) {
            $this->projectEnqueue?->__invoke($message, $state);
            $message->queue($this, $state);
        } else {
            $message->rememberQueue($this, $state);
        }
        $this->messages->addTail($message);
    }

    /** @internal Remove and return the first message. */
    public function take(): ?Message
    {
        return Exec::atomic(function (): ?Message {
            $message = $this->messages->head();
            if ($message !== null) {
                $this->projectDequeue?->__invoke($message);
                $this->messages->remHead();
                $message->dequeue();
            }

            return $message;
        });
    }

    /** @internal Unlink $message from this port wherever it is in the queue. */
    public function remove(Message $message, bool $project = true): void
    {
        Exec::atomic(function () use ($message, $project): void {
            if ($project && $message->queuedOn === $this) {
                $this->projectDequeue?->__invoke($message);
            }
            $this->messages->remove($message);
            $message->dequeue();
        });
    }

    /** @internal The first message, left in place. */
    public function first(): ?Message
    {
        return $this->messages->head();
    }

    /**
     * @internal Snapshot of the native queue for a guest port view.
     * @return list<Message>
     */
    public function queuedMessages(): array
    {
        return $this->messages->toArray();
    }
}

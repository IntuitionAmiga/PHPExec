<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's message passing and the public port list.
 */
final class Ports
{
    /** @var NodeList<MsgPort> */
    private NodeList $public;

    public function __construct(
        private readonly Exec $exec,
    ) {
        $this->public = new NodeList();
    }

    /** exec.library AddPort(). Makes $port findable by name, in priority order. */
    public function addPort(MsgPort $port): void
    {
        $this->public->enqueue($port);
    }

    /** @internal Mirror the position already selected by the guest's Enqueue. */
    public function insertPublicPort(MsgPort $port, ?MsgPort $predecessor): void
    {
        $this->public->insert($port, $predecessor);
    }

    /** exec.library RemPort(). */
    public function remPort(MsgPort $port): void
    {
        $this->public->remove($port);
    }

    /** exec.library FindPort(). The first public port called $name. */
    public function findPort(string $name): ?MsgPort
    {
        return $this->public->findName($name);
    }

    /** @internal Whether guest storage must stay registered for a public port. */
    public function isPublic(MsgPort $port): bool
    {
        return $this->public->contains($port);
    }

    /**
     * @internal Ports in the shared public list's order.
     * @return list<MsgPort>
     */
    public function publicPorts(): array
    {
        return $this->public->toArray();
    }

    /**
     * exec.library CreateMsgPort(). A port that signals the caller on a newly allocated signal, or
     * null when the caller has no free signal.
     */
    public function createMsgPort(): ?MsgPort
    {
        $bit = $this->exec->allocSignal();
        if ($bit === -1) {
            return null;
        }

        $task = $this->exec->running();
        $port = new MsgPort(sigTask: $task, sigBit: $bit);
        $port->createdBy($task->run);

        return $port;
    }

    /**
     * exec.library DeleteMsgPort(). Frees the port's signal. The port must be the caller's, empty,
     * and not public. A port CreateMsgPort() made in an earlier run of the task (it was removed and
     * added again since) isn't the caller's: its bit may belong to a new port now.
     */
    public function deleteMsgPort(MsgPort $port): void
    {
        $this->assertCanDeleteMsgPort($port);
        $this->exec->freeSignal($port->sigBit);
        $port->sigTask = null; // a second delete must not free a bit that may belong to a new port
    }

    /** @internal Also used before dispatching a guest port's FreeSignal vector. */
    public function assertCanDeleteMsgPort(MsgPort $port): void
    {
        $task = $this->exec->running();
        if ($port->sigTask !== $task || ($port->createdInRun ?? $task->run) !== $task->run) {
            throw new \LogicException("Only the port's own task can delete it");
        }
        if ($port->first() !== null) {
            throw new \LogicException('Port still has messages');
        }
        if ($this->public->contains($port)) {
            throw new \LogicException('Port is still public; RemPort() it first');
        }
    }

    /**
     * exec.library PutMsg(). Queues $message at the end of $port, then performs the port's action: a
     * Signal port may switch to its task, and a SoftInt port runs the interrupt before this returns.
     * Throws if the message is still on a port.
     */
    public function putMsg(MsgPort $port, Message $message): void
    {
        $this->deliver($port, $message, MessageState::Queued);
    }

    /**
     * exec.library GetMsg(). Takes the first message off $port, or returns null at once.
     */
    public function getMsg(MsgPort $port): ?Message
    {
        return $port->take();
    }

    /**
     * exec.library ReplyMsg(). Sends $message back to its reply port, performing its action as PutMsg()
     * does, or marks it free if it has none. Throws if the message is still on a port.
     */
    public function replyMsg(Message $message): void
    {
        if ($message->replyPort === null) {
            if ($message->queuedOn !== null) {
                throw new \LogicException('Message is still on a port');
            }
            $message->mark(MessageState::Free);

            return;
        }
        $this->deliver($message->replyPort, $message, MessageState::Replied);
    }

    /**
     * exec.library WaitPort(). Waits on the port's signal until it holds a message, and returns the
     * first one without removing it.
     */
    public function waitPort(MsgPort $port): Message
    {
        while (true) {
            $first = $port->first();
            if ($first !== null) {
                return $first;
            }
            [, $mask] = $port->notification();
            $this->exec->wait($mask);
        }
    }

    /** @internal Throws if a message put on $port would have to signal a task of another Exec. */
    public function assertDeliverable(MsgPort $port): void
    {
        [$target] = $port->notification();
        if ($target instanceof Task && $target->isForeignTo($this->exec)) {
            throw new \LogicException('Task belongs to another Exec');
        }
    }

    private function deliver(MsgPort $port, Message $message, MessageState $state): void
    {
        $this->queueMessage($port, $message, $state);
        [$target, $mask] = $port->notification();
        if ($target instanceof Task) {
            $this->exec->signal($target, $mask);
        } elseif ($target instanceof Interrupt) {
            $this->exec->interrupts->cause($target);
        } elseif ($target instanceof \Closure) {
            $target();
        }
    }

    /** @internal Publish the message before carrying out the port's notification. */
    public function queueMessage(MsgPort $port, Message $message, MessageState $state): void
    {
        $this->assertDeliverable($port);
        Exec::atomic(static function () use ($port, $message, $state): void {
            $port->enqueue($message, $state);
        });
    }
}

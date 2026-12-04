<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Exec;
use PHPExec\M68k\GuestPorts;
use PHPExec\M68k\Memory;
use PHPExec\Message;
use PHPExec\MessageState;
use PHPExec\MsgPort;
use PHPExec\PortAction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(GuestPorts::class)]
#[UsesNamespace('PHPExec')]
final class GuestPortsTest extends TestCase
{
    public function testReusingNativeMessagePublishesItsCurrentReplyPort(): void
    {
        $exec = new Exec();
        try {
            $memory = new Memory(0x2200);
            $ports = new GuestPorts($memory);
            $address = $memory->reserve(GuestPorts::PORT_SIZE);
            $inbox = new MsgPort(action: PortAction::Ignore);
            $ports->register($address, $inbox);
            $original = new MsgPort(action: PortAction::Ignore);
            $replacement = new MsgPort(action: PortAction::Ignore);
            $message = new Message(replyPort: $original);
            $exec->ports->putMsg($inbox, $message);
            $pointer = $memory->readLong($address + 20);
            self::assertSame($original, $ports->resolve($memory->readLong($pointer + 14)));
            self::assertSame($message, $exec->ports->getMsg($inbox));

            $message->replyPort = $replacement;
            $exec->ports->putMsg($inbox, $message);

            self::assertSame($pointer, $memory->readLong($address + 20));
            self::assertSame($replacement, $ports->resolve($memory->readLong($pointer + 14)));
        } finally {
            $exec->shutdown();
        }
    }

    public function testNativeQueueRefreshUpdatesTheReplyPointerOnRequeue(): void
    {
        $exec = new Exec();
        try {
            $memory = new Memory(0x2200);
            $ports = new GuestPorts($memory);
            $port = new MsgPort('inbox', action: PortAction::Ignore);
            $initialReply = new MsgPort(action: PortAction::Ignore);
            $replacementReply = new MsgPort(action: PortAction::Ignore);
            $message = new Message(replyPort: $initialReply);
            $exec->ports->addPort($port);
            $exec->ports->putMsg($port, $message);
            $ports->refreshPublicList($exec->ports);
            $ports->refreshNativeQueues();

            $list = $memory->readLong(GuestPorts::PUBLIC_LIST) + 20;
            $address = $memory->readLong($list);
            self::assertSame($initialReply, $ports->resolve($memory->readLong($address + 14)));
            $memory->writeLong($address + 14, 0);
            $ports->refreshNativeQueues();
            self::assertSame(0, $memory->readLong($address + 14));

            self::assertSame($message, $exec->ports->getMsg($port));
            $message->replyPort = $replacementReply;
            $exec->ports->putMsg($port, $message);
            $ports->refreshNativeQueues();

            self::assertSame($address, $memory->readLong($list));
            self::assertSame($replacementReply, $ports->resolve($memory->readLong($address + 14)));
        } finally {
            $exec->shutdown();
        }
    }

    public function testNativeQueueProjectionRetriesAfterGuestRamIsFreed(): void
    {
        $exec = new Exec();
        try {
            $memory = new Memory(0x2100);
            $ports = new GuestPorts($memory);
            $port = new MsgPort('inbox', action: PortAction::Ignore);
            $exec->ports->addPort($port);
            $ports->refreshPublicList($exec->ports);
            $list = $memory->readLong(GuestPorts::PUBLIC_LIST) + 20;
            $free = $memory->available(false);
            $filler = $memory->reserve($free);
            $message = new Message(replyPort: new MsgPort(action: PortAction::Ignore));
            $exec->ports->putMsg($port, $message);
            $ports->refreshNativeQueues();

            self::assertSame($list + 4, $memory->readLong($list));
            self::assertSame($message, $port->first());
            $memory->release($filler);
            $ports->refreshNativeQueues();
            self::assertSame($message, $ports->message($memory->readLong($list)));

            self::assertSame($message, $exec->ports->getMsg($port));
            $ports->refreshNativeQueues();
            self::assertSame($list + 4, $memory->readLong($list));
            self::assertSame($free, $memory->available(false));
        } finally {
            $exec->shutdown();
        }
    }

    public function testNativeQueueProjectionFollowsTheReplyPortOfAQueuedMessage(): void
    {
        $exec = new Exec();
        try {
            $memory = new Memory(0x2200);
            $ports = new GuestPorts($memory);
            $inbox = new MsgPort('inbox', action: PortAction::Ignore);
            $replyPort = new MsgPort(action: PortAction::Ignore);
            $reply = new Message();
            $exec->ports->addPort($inbox);
            $exec->ports->putMsg($inbox, new Message(replyPort: $replyPort));
            $exec->ports->putMsg($replyPort, $reply);
            $ports->refreshPublicList($exec->ports);
            $ports->refreshNativeQueues();

            $inboxAddress = $memory->readLong(GuestPorts::PUBLIC_LIST);
            $messageAddress = $memory->readLong($inboxAddress + 20);
            $replyAddress = $memory->readLong($messageAddress + 14);
            self::assertSame($replyPort, $ports->resolve($replyAddress));
            self::assertSame($reply, $ports->message($memory->readLong($replyAddress + 20)));
        } finally {
            $exec->shutdown();
        }
    }

    public function testUnpublishingANativePortReclaimsItsSelfReplyQueueView(): void
    {
        $exec = new Exec();
        try {
            $memory = new Memory(0x2200);
            $ports = new GuestPorts($memory);
            $port = new MsgPort('inbox', action: PortAction::Ignore);
            $message = new Message(replyPort: $port);
            $free = $memory->available(false);
            $exec->ports->addPort($port);
            $exec->ports->putMsg($port, $message);
            $ports->refreshPublicList($exec->ports);
            $ports->refreshNativeQueues();
            $address = $memory->readLong(GuestPorts::PUBLIC_LIST);
            self::assertSame($address, $memory->readLong($memory->readLong($address + 20) + 14));

            $exec->ports->remPort($port);
            $ports->refreshPublicList($exec->ports);
            $ports->refreshNativeQueues();

            self::assertNull($ports->resolve($address));
            self::assertSame($message, $port->first());
            self::assertSame($free, $memory->available(false));
        } finally {
            $exec->shutdown();
        }
    }

    public function testNativeMessageAllocationFailureLeavesThePortAndMessageUnchanged(): void
    {
        $exec = new Exec();
        try {
            $memory = new Memory(0x2040);
            $ports = new GuestPorts($memory);
            $address = $memory->reserve(GuestPorts::PORT_SIZE);
            $port = new MsgPort(action: PortAction::Ignore);
            $ports->register($address, $port);
            $message = new Message(replyPort: new MsgPort(action: PortAction::Ignore));
            $free = $memory->available(false);

            try {
                $exec->ports->putMsg($port, $message);
                self::fail('Expected the native reply-port view to exhaust guest RAM');
            } catch (\OverflowException $error) {
                self::assertStringContainsString('native reply port', $error->getMessage());
            }

            self::assertSame($free, $memory->available(false));
            self::assertSame(MessageState::Unused, $message->state);
            self::assertNull($message->queuedOn);
            self::assertNull($exec->ports->getMsg($port));
            self::assertSame($address + 24, $memory->readLong($address + 20));
            self::assertSame($address + 20, $memory->readLong($address + 28));
        } finally {
            $exec->shutdown();
        }
    }
}

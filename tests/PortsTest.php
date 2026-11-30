<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Exec;
use PHPExec\Interrupt;
use PHPExec\Message;
use PHPExec\MessageState;
use PHPExec\MsgPort;
use PHPExec\PortAction;
use PHPExec\Ports;
use PHPExec\Task;
use PHPExec\TaskState;
use PHPExec\Tests\Fixture\RunsInTask;
use PHPExec\Tests\Fixture\ShutsDownExec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Ports::class)]
#[CoversClass(MsgPort::class)]
#[CoversClass(Message::class)]
final class PortsTest extends TestCase
{
    use RunsInTask;
    use ShutsDownExec;

    private Exec $exec;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->exec = new Exec();
    }

    public function testGetMsgReturnsMessagesInArrivalOrderThenNull(): void
    {
        $port = new MsgPort(action: PortAction::Ignore);
        [$a, $b] = [new Message(), new Message()];

        $this->exec->ports->putMsg($port, $a);
        $this->exec->ports->putMsg($port, $b);

        self::assertSame(MessageState::Queued, $a->state);
        self::assertSame($a, $this->exec->ports->getMsg($port));
        self::assertSame($b, $this->exec->ports->getMsg($port));
        self::assertNull($this->exec->ports->getMsg($port));
    }

    public function testPutMsgOnASignalPortSignalsItsTaskWithThePortBit(): void
    {
        $owner = $this->exec->addTask(new Task('owner'), function (): void {
            $this->log[] = 'got ' . $this->exec->wait(1 << 23);
        });
        $this->exec->run();
        $port = new MsgPort(sigTask: $owner, sigBit: 23);

        $this->exec->ports->putMsg($port, new Message());
        $this->exec->run();

        self::assertSame(['got ' . (1 << 23)], $this->log);
        self::assertSame(TaskState::Removed, $owner->state);
    }

    public function testPutMsgOnAnIgnorePortSignalsNobody(): void
    {
        $owner = $this->exec->addTask(new Task('owner'), function (): void {
            $this->exec->wait(1 << 23);
        });
        $this->exec->run();
        $port = new MsgPort(sigTask: $owner, sigBit: 23, action: PortAction::Ignore);

        $this->exec->ports->putMsg($port, new Message());

        self::assertSame(0, $owner->sigRecvd);
    }

    public function testAMessageCanBeOnOnlyOnePortAtATime(): void
    {
        $message = new Message();
        $this->exec->ports->putMsg(new MsgPort(action: PortAction::Ignore), $message);

        $this->expectException(\LogicException::class);
        $this->exec->ports->putMsg(new MsgPort(action: PortAction::Ignore), $message);
    }

    public function testReplyMsgPutsTheMessageOnItsReplyPortMarkedReplied(): void
    {
        $replyPort = new MsgPort(action: PortAction::Ignore);
        $message = new Message(replyPort: $replyPort);
        $port = new MsgPort(action: PortAction::Ignore);
        $this->exec->ports->putMsg($port, $message);

        $received = $this->exec->ports->getMsg($port) ?? self::fail('no message');
        $this->exec->ports->replyMsg($received);

        self::assertSame(MessageState::Replied, $message->state);
        self::assertSame($message, $this->exec->ports->getMsg($replyPort));
    }

    public function testReplyingAMessageThatIsStillOnAPortThrowsEvenWithoutAReplyPort(): void
    {
        $message = new Message();
        $this->exec->ports->putMsg(new MsgPort(action: PortAction::Ignore), $message);

        $this->expectException(\LogicException::class);
        $this->exec->ports->replyMsg($message);
    }

    public function testReplyMsgWithoutAReplyPortMarksTheMessageFree(): void
    {
        $message = new Message();

        $this->exec->ports->replyMsg($message);

        self::assertSame(MessageState::Free, $message->state);
    }

    public function testWaitPortReturnsTheFirstMessageWithoutRemovingIt(): void
    {
        $got = [];
        $client = $this->exec->addTask(new Task('client'), function () use (&$got): void {
            $self = $this->exec->findTask() ?? self::fail('no current task');
            $port = new MsgPort(sigTask: $self, sigBit: $this->exec->allocSignal());
            $this->exec->addTask(new Task('server', -1), function () use ($port): void {
                $this->exec->ports->putMsg($port, new Message('hello'));
            });
            $first = $this->exec->ports->waitPort($port);
            $got = [$first->name, $this->exec->ports->getMsg($port)];
        });

        $this->exec->run();

        self::assertSame('hello', $got[0] ?? null);
        self::assertInstanceOf(Message::class, $got[1] ?? null);
        self::assertSame(TaskState::Removed, $client->state);
    }

    public function testFindPortFindsPublicPortsByNameInPriorityOrder(): void
    {
        $low = new MsgPort('svc', 0);
        $high = new MsgPort('svc', 10);
        $this->exec->ports->addPort($low);
        $this->exec->ports->addPort($high);

        self::assertSame($high, $this->exec->ports->findPort('svc'));
        $this->exec->ports->remPort($high);
        self::assertSame($low, $this->exec->ports->findPort('svc'));
        $this->exec->ports->remPort($low);
        self::assertNull($this->exec->ports->findPort('svc'));
    }

    public function testCreateMsgPortGivesASignalPortForTheCallerOnAFreshSignal(): void
    {
        [$port, $self] = self::inTask($this->exec, fn(): array => [
            $this->exec->ports->createMsgPort(),
            $this->exec->findTask(),
        ]);

        self::assertInstanceOf(MsgPort::class, $port);
        self::assertSame($self, $port->sigTask);
        self::assertSame(31, $port->sigBit);
        self::assertSame(1 << 31, $port->sigMask);
        self::assertSame(PortAction::Signal, $port->action);
    }

    public function testCreateMsgPortReturnsNullWhenNoSignalIsFree(): void
    {
        $port = self::inTask($this->exec, function (): ?MsgPort {
            while ($this->exec->allocSignal() !== -1) {
            }

            return $this->exec->ports->createMsgPort();
        });

        self::assertNull($port);
    }

    public function testDeleteMsgPortFreesItsSignal(): void
    {
        $bit = self::inTask($this->exec, function (): int {
            $port = $this->exec->ports->createMsgPort() ?? self::fail('no port');
            $this->exec->ports->deleteMsgPort($port);

            return $this->exec->allocSignal();
        });

        self::assertSame(31, $bit);
    }

    public function testDeleteMsgPortWithMessagesStillQueuedThrows(): void
    {
        $this->expectException(\LogicException::class);
        self::inTask($this->exec, function (): void {
            $port = $this->exec->ports->createMsgPort() ?? self::fail('no port');
            $this->exec->ports->putMsg($port, new Message());
            $this->exec->ports->deleteMsgPort($port);
        });
    }

    public function testDeleteMsgPortOfAPublicPortThrows(): void
    {
        $this->expectException(\LogicException::class);
        self::inTask($this->exec, function (): void {
            $port = $this->exec->ports->createMsgPort() ?? self::fail('no port');
            $this->exec->ports->addPort($port);
            $this->exec->ports->deleteMsgPort($port);
        });
    }

    public function testDeleteMsgPortOfAnotherTasksPortThrows(): void
    {
        $owner = new Task('owner');
        $port = new MsgPort(sigTask: $owner, sigBit: 20);

        $this->expectException(\LogicException::class);
        self::inTask($this->exec, fn() => $this->exec->ports->deleteMsgPort($port));
    }

    public function testAPortLeftFromAnEarlierRunOfItsTaskCannotBeDeleted(): void
    {
        $task = new Task('t');
        $old = null;
        $this->exec->addTask($task, function () use (&$old): void {
            $old = $this->exec->ports->createMsgPort();
        });
        $this->exec->run();
        $got = '';
        $this->exec->addTask($task, function () use (&$old, &$got): void {
            $new = $this->exec->ports->createMsgPort() ?? self::fail('no port');
            try {
                $this->exec->ports->deleteMsgPort($old ?? self::fail('no old port'));
                $got = 'deleted';
            } catch (\LogicException $e) {
                $got = $e->getMessage();
            }
            $got .= ($this->exec->running()->sigAlloc & $new->sigMask) !== 0 ? ', new bit kept' : ', new bit freed';
        });
        $this->exec->run();

        self::assertSame("Only the port's own task can delete it, new bit kept", $got);
    }

    public function testDeletingAPortTwiceThrows(): void
    {
        $this->expectException(\LogicException::class);
        self::inTask($this->exec, function (): void {
            $port = $this->exec->ports->createMsgPort() ?? self::fail('no port');
            $this->exec->ports->deleteMsgPort($port);
            $this->exec->ports->deleteMsgPort($port);
        });
    }

    public function testDeleteMsgPortOutsideATaskSaysSo(): void
    {
        $port = new MsgPort(action: PortAction::Ignore);
        $this->exec->ports->putMsg($port, new Message());

        $this->expectExceptionMessage('Only a running task can do this');
        $this->exec->ports->deleteMsgPort($port);
    }

    #[TestWith([32])]
    #[TestWith([-1])]
    public function testPortSignalBitMustBeASignalNumber(int $bit): void
    {
        $this->expectException(\RangeException::class);
        $port = new MsgPort(sigBit: $bit);
        self::fail("accepted signal {$port->sigBit}");
    }

    public function testPutMsgOnASoftIntPortCausesItsInterrupt(): void
    {
        $port = new MsgPort(action: PortAction::SoftInt, softInt: new Interrupt(code: function (): void {
            $this->log[] = 'softint';
        }));

        $this->exec->ports->putMsg($port, new Message());

        self::assertSame(['softint'], $this->log);
    }

    public function testPuttingAMessageOnAPortOfAnotherExecsTaskThrowsAndChangesNothing(): void
    {
        $other = new Exec();
        try {
            $port = new MsgPort(sigBit: 23, sigTask: $other->addTask(new Task('F'), static function (): void {}));
            $message = new Message();
            try {
                $this->exec->ports->putMsg($port, $message);
                self::fail('put the message');
            } catch (\LogicException $e) {
                self::assertSame('Task belongs to another Exec', $e->getMessage());
            }

            self::assertNull($message->queuedOn);
            self::assertSame(MessageState::Unused, $message->state);
            self::assertNull($port->first());
        } finally {
            $other->shutdown();
        }
    }

    public function testWaitPortReturnsAtOnceWhenAMessageIsAlreadyThere(): void
    {
        $port = new MsgPort(action: PortAction::Ignore);
        $message = new Message();
        $this->exec->ports->putMsg($port, $message);

        $got = null;
        $this->exec->addTask(new Task('t'), function () use ($port, &$got): void {
            $got = $this->exec->ports->waitPort($port);
        });
        $this->exec->run();

        self::assertSame($message, $got);
    }
}

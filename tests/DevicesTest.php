<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Device;
use PHPExec\Devices;
use PHPExec\Exec;
use PHPExec\IORequest;
use PHPExec\MessageState;
use PHPExec\MsgPort;
use PHPExec\PortAction;
use PHPExec\Task;
use PHPExec\Tests\Fixture\RunsInTask;
use PHPExec\Tests\Fixture\TestDevice;
use PHPExec\Tests\Fixture\TestIORequest;
use PHPExec\Tests\Fixture\ShutsDownExec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Devices::class)]
#[CoversClass(Device::class)]
#[CoversClass(IORequest::class)]
final class DevicesTest extends TestCase
{
    use RunsInTask;
    use ShutsDownExec;

    private Exec $exec;

    private Devices $devices;

    private TestDevice $device;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->exec = new Exec();
        $this->devices = $this->exec->devices;
        $this->device = new TestDevice($this->exec);
        $this->devices->addDevice($this->device);
    }

    public function testOpenDeviceAttachesTheRequestToTheDeviceAndUnit(): void
    {
        $request = new IORequest();

        self::assertSame(0, $this->devices->openDevice('test.device', 3, $request, 0));
        self::assertSame($this->device, $request->device);
        self::assertSame(3, $request->unit);
        self::assertSame(1, $this->device->openCnt);
    }

    public function testOpenDeviceOfAnUnknownDeviceFails(): void
    {
        $request = new IORequest();

        self::assertSame(IORequest::OPENFAIL, $this->devices->openDevice('missing.device', 0, $request, 0));
        self::assertNull($request->device);
    }

    public function testADeviceMayRefuseToOpen(): void
    {
        $this->device->refuseOpenWith = -5;
        $request = new IORequest();

        self::assertSame(-5, $this->devices->openDevice('test.device', 0, $request, 0));
        self::assertSame(-5, $request->error);
        self::assertNull($request->device);
        self::assertSame(0, $this->device->openCnt);
    }

    public function testOpenDeviceResetsTheUnitBeforeAskingTheDevice(): void
    {
        $this->device->refuseOpenWith = -5;
        $request = new IORequest();
        $request->unit = 9;

        $this->devices->openDevice('test.device', 3, $request, 0);

        self::assertSame(0, $request->unit);
    }

    public function testCloseDeviceDetachesTheRequestAndIgnoresUnopenedOnes(): void
    {
        $request = new IORequest();
        $this->devices->openDevice('test.device', 0, $request, 0);

        $this->devices->closeDevice($request);
        $this->devices->closeDevice(new IORequest());

        self::assertNull($request->device);
        self::assertSame(0, $this->device->openCnt);
    }

    public function testRemDeviceOfAnOpenDeviceIsDelayedUntilTheLastClose(): void
    {
        $request = new IORequest();
        $this->devices->openDevice('test.device', 0, $request, 0);

        self::assertFalse($this->devices->remDevice($this->device));
        $this->devices->closeDevice($request);

        self::assertSame(IORequest::OPENFAIL, $this->devices->openDevice('test.device', 0, new IORequest(), 0));
    }

    public function testDoIOOfAQuickCommandReturnsWithoutWaiting(): void
    {
        $request = $this->opened(new MsgPort(action: PortAction::Ignore));
        $request->command = TestDevice::CMD_QUICK;

        self::assertSame(7, $this->devices->doIO($request));
        self::assertNull($this->exec->ports->getMsg($request->replyPort ?? self::fail('no port')));
    }

    public function testDoIOWaitsForTheDeviceToReplyAndTakesTheReplyOffThePort(): void
    {
        $this->exec->addTask(new Task('client'), function (): void {
            $port = $this->exec->ports->createMsgPort() ?? self::fail('no port');
            $request = $this->opened($port);
            $request->command = TestDevice::CMD_LATER;
            $this->exec->addTask(new Task('irq', -1), function () use ($request): void {
                $this->log[] = 'device completes';
                $this->device->complete($request, 3);
            });
            $this->log[] = 'doIO returned ' . $this->devices->doIO($request);
            $this->log[] = 'port empty: ' . ($this->exec->ports->getMsg($port) === null ? 'yes' : 'no');
        });

        $this->exec->run();

        self::assertSame(['device completes', 'doIO returned 3', 'port empty: yes'], $this->log);
    }

    public function testSendIOReturnsAtOnceAndCheckIOAndWaitIOTrackCompletion(): void
    {
        $got = self::inTask($this->exec, function (): array {
            $port = $this->exec->ports->createMsgPort() ?? self::fail('no port');
            $request = $this->opened($port);
            $request->command = TestDevice::CMD_LATER;

            $this->devices->sendIO($request);
            $before = $this->devices->checkIO($request);
            $this->device->complete($request, 9);
            $after = $this->devices->checkIO($request);
            $error = $this->devices->waitIO($request);

            return [$before, $after === $request, $error, $this->exec->ports->getMsg($port)];
        });

        self::assertSame([null, true, 9, null], $got);
    }

    public function testSendIOOfAQuickCommandStillRepliesToThePort(): void
    {
        $port = new MsgPort(action: PortAction::Ignore);
        $request = $this->opened($port);
        $request->command = TestDevice::CMD_QUICK;

        $this->devices->sendIO($request);

        self::assertSame($request, $this->devices->checkIO($request));
        self::assertSame(7, $this->devices->waitIO($request));
        self::assertNull($this->exec->ports->getMsg($port));
    }

    public function testCreateIORequestGivesARequestThatCountsAsComplete(): void
    {
        $port = new MsgPort(action: PortAction::Ignore);

        $request = $this->devices->createIORequest($port) ?? self::fail('no request');

        self::assertSame($port, $request->replyPort);
        self::assertSame(MessageState::Replied, $request->state);
        self::assertSame($request, $this->devices->checkIO($request));
        self::assertSame(0, $this->devices->waitIO($request));
        self::assertNull($this->devices->createIORequest(null));
    }

    public function testARequestWhoseDeviceThrowsInBeginIOCountsAsFinished(): void
    {
        $request = $this->opened(new MsgPort(action: PortAction::Ignore));
        $request->command = TestDevice::CMD_BROKEN;

        try {
            $this->devices->sendIO($request);
            self::fail('device failure was swallowed');
        } catch (\DomainException) {
        }

        self::assertSame($request, $this->devices->checkIO($request));
        self::assertSame(0, $this->devices->waitIO($request));
    }

    public function testARequestWhoseOpenThrowsIsLeftWithoutADevice(): void
    {
        $this->device->throwOnOpen = true;
        $request = new IORequest();

        try {
            $this->devices->openDevice('test.device', 0, $request, 0);
            self::fail('open failure was swallowed');
        } catch (\DomainException) {
        }

        self::assertNull($request->device);
    }

    public function testCreateIORequestCanMakeADeviceSpecificRequest(): void
    {
        $port = new MsgPort(action: PortAction::Ignore);

        $request = $this->devices->createIORequest($port, TestIORequest::class) ?? self::fail('no request');

        self::assertSame(0, $request->length);
        self::assertSame($port, $request->replyPort);
        self::assertSame($request, $this->devices->checkIO($request));
    }

    public function testOpeningARequestThatIsAlreadyOpenIsRefusedAndChangesNothing(): void
    {
        $request = $this->opened(new MsgPort(action: PortAction::Ignore));
        $device = $request->device;

        try {
            $this->devices->openDevice('missing.device', 0, $request, 0);
            self::fail('opened an open request again');
        } catch (\LogicException $e) {
            self::assertSame('Request is already open; CloseDevice() it first', $e->getMessage());
        }
        self::assertSame($device, $request->device);
        self::assertSame(0, $request->error);
    }

    public function testATaskAlreadyInWaitIOIsWokenWhenTheDeviceFails(): void
    {
        $port = new MsgPort(sigBit: 23);
        $request = $this->opened($port);
        $request->command = TestDevice::CMD_WAIT_THEN_FAIL;
        $starter = $this->exec->addTask(new Task('S'), function () use ($request): void {
            try {
                $this->devices->sendIO($request);
            } catch (\DomainException) {
                $this->log[] = 'S caught';
            }
        });
        $port->sigTask = $this->exec->addTask(new Task('W', -1), function () use ($request): void {
            $this->devices->waitIO($request);
            $this->log[] = 'W done';
        });
        $this->exec->run();

        $this->exec->signal($starter, 1 << 22);
        $this->exec->run();

        self::assertSame(['S caught', 'W done'], $this->log);
    }

    public function testCloseDeviceDetachesTheRequestBeforeAnyTaskItWakesRuns(): void
    {
        $request = $this->opened(new MsgPort(action: PortAction::Ignore));
        $this->device->onClose = function () use ($request): void {
            $this->exec->addTask(new Task('peek', 10), function () use ($request): void {
                $this->log[] = $request->device === null ? 'detached' : 'still attached';
            });
        };

        self::inTask($this->exec, fn() => $this->devices->closeDevice($request));

        self::assertSame(['detached'], $this->log);
    }

    public function testRemDeviceOfADeviceThatWasNeverAddedReportsNothingRemoved(): void
    {
        self::assertFalse($this->devices->remDevice(new TestDevice($this->exec, 'stray.device')));
    }

    public function testAbortIOAsksTheDevice(): void
    {
        $request = $this->opened(new MsgPort(action: PortAction::Ignore));
        $request->command = TestDevice::CMD_LATER;
        $this->devices->sendIO($request);

        $this->devices->abortIO($request);

        self::assertSame([$request], $this->device->aborted);
    }

    public function testStartingIOWithARequestStillOnAPortThrows(): void
    {
        $request = $this->opened(new MsgPort(action: PortAction::Ignore));
        $request->command = TestDevice::CMD_QUICK;
        $this->devices->sendIO($request);

        $this->expectException(\LogicException::class);
        $this->devices->sendIO($request);
    }

    public function testWaitIOOnAnUnfinishedRequestWithoutAReplyPortThrows(): void
    {
        $request = $this->opened(null);
        $request->command = TestDevice::CMD_LATER;
        $this->devices->sendIO($request);

        $this->expectException(\LogicException::class);
        self::inTask($this->exec, fn(): int => $this->devices->waitIO($request));
    }

    public function testARequestThatWasNeverSentCountsAsComplete(): void
    {
        $request = $this->opened(new MsgPort(sigBit: 23));

        self::assertSame($request, $this->devices->checkIO($request));
        self::assertSame(0, $this->devices->waitIO($request));
    }

    public function testADeviceFailureIsNotHiddenByAReplyPortOfAnotherExecsTask(): void
    {
        $other = new Exec();
        try {
            $port = new MsgPort(sigBit: 23, sigTask: $other->addTask(new Task('F'), static function (): void {}));
            $request = $this->opened($port);
            $request->command = TestDevice::CMD_BROKEN;

            $this->expectExceptionObject(new \DomainException('device failed'));
            $this->devices->sendIO($request);
        } finally {
            $other->shutdown();
        }
    }

    public function testIOWithoutAnOpenDeviceThrows(): void
    {
        $this->expectException(\LogicException::class);
        $this->devices->sendIO(new IORequest());
    }

    private function opened(?MsgPort $port): IORequest
    {
        $request = new IORequest(replyPort: $port);
        $this->devices->openDevice('test.device', 0, $request, 0);

        return $request;
    }
}

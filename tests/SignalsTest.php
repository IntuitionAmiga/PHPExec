<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Exec;
use PHPExec\Interrupt;
use PHPExec\SignalBit;
use PHPExec\Task;
use PHPExec\TaskState;
use PHPExec\Tests\Fixture\RunsInTask;
use PHPExec\Tests\Fixture\ShutsDownExec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Exec::class)]
#[CoversClass(Task::class)]
#[CoversClass(SignalBit::class)]
final class SignalsTest extends TestCase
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

    public function testNewTaskHasTheSystemSignalsPreallocated(): void
    {
        self::assertSame(0xFFFF, new Task()->sigAlloc);
    }

    public function testAllocSignalWithoutPreferenceTakesTheHighestFreeBit(): void
    {
        $got = self::inTask($this->exec, fn(): array => [$this->exec->allocSignal(), $this->exec->allocSignal()]);

        self::assertSame([31, 30], $got);
    }

    public function testAllocSignalOfASpecificBitFailsWhenItIsTaken(): void
    {
        $got = self::inTask($this->exec, fn(): array => [
            $this->exec->allocSignal(20),
            $this->exec->allocSignal(20),
            $this->exec->allocSignal(5),
        ]);

        self::assertSame([20, -1, -1], $got);
    }

    public function testAllocSignalFailsWhenAllUserSignalsAreTaken(): void
    {
        $got = self::inTask($this->exec, function (): int {
            for ($i = 0; $i < 16; ++$i) {
                $this->exec->allocSignal();
            }

            return $this->exec->allocSignal();
        });

        self::assertSame(-1, $got);
    }

    public function testAllocSignalClearsAnyPendingStateOfTheBit(): void
    {
        $got = self::inTask($this->exec, function (): int {
            $self = $this->exec->findTask() ?? self::fail('no current task');
            $this->exec->signal($self, 1 << 25 | 1 << 26);
            $this->exec->allocSignal(25);

            return $self->sigRecvd;
        });

        self::assertSame(1 << 26, $got);
    }

    #[TestWith([32])]
    #[TestWith([-2])]
    public function testAllocSignalRejectsNumbersOutsideTheSignalRange(int $number): void
    {
        $this->expectException(\RangeException::class);
        self::inTask($this->exec, fn(): int => $this->exec->allocSignal($number));
    }

    public function testFreeSignalMakesTheBitAvailableAgain(): void
    {
        $got = self::inTask($this->exec, function (): array {
            $first = $this->exec->allocSignal();
            $this->exec->freeSignal($first);
            $this->exec->freeSignal(-1);

            return [$first, $this->exec->allocSignal()];
        });

        self::assertSame([31, 31], $got);
    }

    public function testSetSignalChangesOnlyMaskedBitsAndReturnsThePreviousState(): void
    {
        $got = self::inTask($this->exec, function (): array {
            $self = $this->exec->findTask() ?? self::fail('no current task');
            $this->exec->signal($self, 1 << 20 | 1 << 21);
            $old = $this->exec->setSignal(1 << 22, 1 << 21 | 1 << 22);

            return [$old, $self->sigRecvd, $this->exec->setSignal(0, 0)];
        });

        self::assertSame([1 << 20 | 1 << 21, 1 << 20 | 1 << 22, 1 << 20 | 1 << 22], $got);
    }

    public function testSetExceptChangesOnlyMaskedBitsAndReturnsThePreviousMask(): void
    {
        $got = self::inTask($this->exec, function (): array {
            $this->exec->setExcept(1 << 20 | 1 << 21, 1 << 20 | 1 << 21);
            $old = $this->exec->setExcept(1 << 22, 1 << 21 | 1 << 22);

            return [$old, $this->exec->setExcept(0, 0)];
        });

        self::assertSame([1 << 20 | 1 << 21, 1 << 20 | 1 << 22], $got);
    }

    public function testExceptionSignalToTheRunningTaskRunsItsHandlerAtOnce(): void
    {
        $calls = [];
        $got = self::inTask($this->exec, function () use (&$calls): array {
            $self = $this->exec->findTask() ?? self::fail('no current task');
            $self->exceptCode = static function (int $signals) use ($self, &$calls): int {
                $calls[] = [$signals, $self->sigExcept, $self->sigRecvd];

                return $signals;
            };
            $this->exec->setExcept(1 << 20, 1 << 20);
            $this->exec->signal($self, 1 << 20 | 1 << 21);
            $calls[] = 'after signal';

            return [$self->sigExcept, $self->sigRecvd];
        });

        self::assertSame([[1 << 20, 0, 1 << 21], 'after signal'], $calls);
        self::assertSame([1 << 20, 1 << 21], $got);
    }

    public function testAHandlerThatPostsAndReenablesItsOwnSignalIsCalledAgain(): void
    {
        $calls = self::inTask($this->exec, function (): int {
            $self = $this->exec->running();
            $calls = 0;
            $self->exceptCode = function (int $signals) use ($self, &$calls): int {
                if (++$calls === 1) {
                    $this->exec->signal($self, $signals);
                }

                return $signals;
            };
            $this->exec->setExcept(1 << 20, 1 << 20);
            $this->exec->signal($self, 1 << 20);

            return $calls;
        });

        self::assertSame(2, $calls);
    }

    public function testSetExceptForAnAlreadyReceivedSignalRunsTheHandlerAtOnce(): void
    {
        $calls = [];
        self::inTask($this->exec, function () use (&$calls): void {
            $self = $this->exec->findTask() ?? self::fail('no current task');
            $self->exceptCode = static function (int $signals) use (&$calls): int {
                $calls[] = $signals;

                return 0;
            };
            $this->exec->signal($self, 1 << 20);
            $this->exec->setExcept(1 << 20, 1 << 20);
            $calls[] = 'after setExcept, mask ' . $self->sigExcept;
        });

        self::assertSame([1 << 20, 'after setExcept, mask 0'], $calls);
    }

    public function testExceptionSignalWakesAWaitingTaskWhichRunsItsHandlerAndWaitsAgain(): void
    {
        $waiter = $this->exec->addTask(new Task('waiter'), function (): void {
            $self = $this->exec->findTask() ?? self::fail('no current task');
            $self->exceptCode = function (int $signals): int {
                $this->log[] = "handler {$signals}";

                return $signals;
            };
            $this->exec->setExcept(1 << 21, 1 << 21);
            $this->log[] = 'woke with ' . $this->exec->wait(1 << 20);
        });
        $this->exec->run();

        $this->exec->signal($waiter, 1 << 21);
        $this->exec->run();
        self::assertSame(['handler ' . (1 << 21)], $this->log);
        self::assertSame(TaskState::Waiting, $waiter->state);

        $this->exec->signal($waiter, 1 << 20);
        $this->exec->run();
        self::assertSame(['handler ' . (1 << 21), 'woke with ' . (1 << 20)], $this->log);
    }

    public function testWaitTakesOnlyBitsInTheMaskEditedWhileTheTaskWasAsleep(): void
    {
        $waiter = $this->exec->addTask(new Task('waiter'), function (): void {
            $this->log[] = 'woke with ' . $this->exec->wait(1);
        });
        $this->exec->run();
        self::assertSame(TaskState::Waiting, $waiter->state);

        $waiter->setWaitMask(2);
        $this->exec->signal($waiter, 3);
        $this->exec->run();

        self::assertSame(['woke with 2'], $this->log);
        self::assertSame(1, $waiter->sigRecvd);
        self::assertSame(2, $waiter->sigWait);
    }

    #[TestWith([false], 'nested signal wait')]
    #[TestWith([true], 'nested device event wait')]
    public function testWaitRestoresTheEnclosingMaskAfterAnExceptionHandlerWaits(bool $deviceEvent): void
    {
        $event = new \stdClass();
        $waiter = $this->exec->addTask(new Task('waiter'), function () use ($deviceEvent, $event): void {
            $task = $this->exec->running();
            $task->exceptCode = function (int $signals) use ($deviceEvent, $event): int {
                if ($deviceEvent) {
                    $this->exec->waitForEvent($event);
                } else {
                    self::assertSame(4, $this->exec->wait(4));
                }
                $this->log[] = 'handler woke';

                return $signals;
            };
            $this->exec->setExcept(2, 2);
            $this->log[] = 'outer wait woke with ' . $this->exec->wait(1);
        });
        $this->exec->run();
        $this->exec->signal($waiter, 2);
        $this->exec->run();
        self::assertSame($deviceEvent ? 0 : 4, $waiter->sigWait);

        if ($deviceEvent) {
            $this->exec->wakeForEvent($event);
        } else {
            $this->exec->signal($waiter, 4);
        }
        $this->exec->run();
        self::assertSame(['handler woke'], $this->log);
        self::assertSame(1, $waiter->sigWait);

        $this->exec->signal($waiter, 1);
        $this->exec->run();
        self::assertSame(['handler woke', 'outer wait woke with 1'], $this->log);
    }

    public function testSetSignalOfAnExceptionBitRunsTheHandlerAtOnce(): void
    {
        self::inTask($this->exec, function (): void {
            $self = $this->exec->findTask() ?? self::fail('no current task');
            $self->exceptCode = function (int $signals): int {
                $this->log[] = "handler {$signals}";

                return $signals;
            };
            $this->exec->setExcept(1 << 20, 1 << 20);
            $this->exec->setSignal(1 << 20, 1 << 20);
            $this->log[] = 'after setSignal';
        });

        self::assertSame(['handler ' . (1 << 20), 'after setSignal'], $this->log);
    }

    public function testExceptionSignalWithoutAHandlerLeavesTheSignalReceived(): void
    {
        $waiter = $this->exec->addTask(new Task('waiter'), function (): void {
            $this->exec->setExcept(1 << 21, 1 << 21);
            $this->exec->wait(1 << 20);
        });
        $this->exec->run();

        $this->exec->signal($waiter, 1 << 21);
        $this->exec->run();

        self::assertSame(TaskState::Waiting, $waiter->state);
        self::assertSame(1 << 21, $waiter->sigRecvd);
        self::assertSame(1 << 21, $waiter->sigExcept);
    }

    public function testAllocSignalClearsTheBitFromTheExceptionAndWaitMasksToo(): void
    {
        $excepting = self::inTask($this->exec, function (): int {
            $self = $this->exec->findTask() ?? self::fail('no current task');
            $bit = $this->exec->allocSignal();
            $this->exec->setExcept(1 << $bit, 1 << $bit);
            $this->exec->freeSignal($bit);
            $this->exec->allocSignal($bit);

            return $self->sigExcept;
        });

        self::assertSame(0, $excepting);
    }

    public function testSignalMasksKeepOnlyExecsThirtyTwoBits(): void
    {
        $got = self::inTask($this->exec, function (): array {
            $self = $this->exec->findTask() ?? self::fail('no current task');
            $this->exec->signal($self, -1);
            $received = $self->sigRecvd;
            $this->exec->setSignal(-1, 1 << 40 | 1 << 20);
            $this->exec->setExcept(1 << 40, 1 << 40);

            return [$received, $self->sigRecvd, $self->sigExcept];
        });

        self::assertSame([0xFFFF_FFFF, 0xFFFF_FFFF, 0], $got);
    }

    #[TestWith(['signal'])]
    #[TestWith(['setSignal'])]
    #[TestWith(['setExcept'])]
    public function testAnExceptionRaisedFromAnotherExecsTaskRunsInTheTaskItselfAtItsNextSchedulingPoint(string $call): void
    {
        $inner = new Exec();
        $this->exec->addTask(new Task('T'), function () use ($inner, $call): void {
            $self = $this->exec->running();
            $fiber = \Fiber::getCurrent();
            $self->exceptCode = function (int $signals) use ($fiber): int {
                $this->log[] = \Fiber::getCurrent() === $fiber ? 'handler as T' : 'handler as another task';

                return 0;
            };
            // setExcept() raises an exception for a signal already received; the others for one already enabled.
            $call === 'setExcept' ? $this->exec->setSignal(1 << 20, 1 << 20) : $this->exec->setExcept(1 << 20, 1 << 20);
            $inner->addTask(new Task('I'), function () use ($self, $call): void {
                match ($call) {
                    'signal' => $this->exec->signal($self, 1 << 20),
                    'setSignal' => $this->exec->setSignal(1 << 20, 1 << 20),
                    default => $this->exec->setExcept(1 << 20, 1 << 20),
                };
            });
            $inner->run();
            $this->log[] = 'T back';
            Exec::checkpoint();
            $this->log[] = 'T end';
        });

        try {
            $this->exec->run();
        } finally {
            $inner->shutdown();
        }

        self::assertSame(['T back', 'handler as T', 'T end'], $this->log);
    }

    #[TestWith(['signal'])]
    #[TestWith(['setSignal'])]
    #[TestWith(['setExcept'])]
    public function testATaskBeingRemovedStillRunsItsExceptionHandler(string $call): void
    {
        $this->exec->addTask(new Task('T'), function () use ($call): void {
            $self = $this->exec->running();
            $self->exceptCode = function (int $signals): int {
                $this->log[] = 'handler';

                return 0;
            };
            try {
                $this->exec->wait(1 << 21);
            } finally {
                $call === 'setExcept' ? $this->exec->setSignal(1 << 20, 1 << 20) : $this->exec->setExcept(1 << 20, 1 << 20);
                match ($call) {
                    'signal' => $this->exec->signal($self, 1 << 20),
                    'setSignal' => $this->exec->setSignal(1 << 20, 1 << 20),
                    default => $this->exec->setExcept(1 << 20, 1 << 20),
                };
                $this->log[] = 'cleanup end';
            }
        });
        $this->exec->run();

        $this->exec->remTask($this->exec->findTask('T') ?? self::fail('no T'));

        self::assertSame(['handler', 'cleanup end'], $this->log);
    }

    public function testAHandlerThatEnablesEverySignalKeepsOnlyExecsThirtyTwoBits(): void
    {
        $got = self::inTask($this->exec, function (): int {
            $self = $this->exec->running();
            $self->exceptCode = static fn(int $signals): int => -1;
            $this->exec->setExcept(1 << 20, 1 << 20);
            $this->exec->signal($self, 1 << 20);

            return $self->sigExcept;
        });

        self::assertSame(0xFFFF_FFFF, $got);
    }

    public function testAnExceptionRaisedUnderForbidRunsAtTheLastPermit(): void
    {
        self::inTask($this->exec, function (): void {
            $self = $this->exec->running();
            $self->exceptCode = function (int $signals): int {
                $this->log[] = 'handler';

                return 0;
            };
            $this->exec->setExcept(1 << 20, 1 << 20);
            $this->exec->forbid();
            $this->exec->signal($self, 1 << 20);
            $this->log[] = 'under forbid';
            $this->exec->permit();
            $this->log[] = 'after permit';
        });

        self::assertSame(['under forbid', 'handler', 'after permit'], $this->log);
    }

    public function testAnExceptionRaisedInASoftInterruptRunsOnceTheQueueIsEmpty(): void
    {
        self::inTask($this->exec, function (): void {
            $self = $this->exec->running();
            $self->exceptCode = function (int $signals): int {
                $this->log[] = 'handler';

                return 0;
            };
            $this->exec->setExcept(1 << 20, 1 << 20);
            $later = new Interrupt('later', 0, function (): void {
                $this->log[] = 'later';
            });
            $this->exec->interrupts->cause(new Interrupt('first', 0, function () use ($self, $later): void {
                $this->exec->interrupts->cause($later);
                $this->exec->signal($self, 1 << 20);
                $this->log[] = 'first end';
            }));
            $this->log[] = 'task goes on';
        });

        self::assertSame(['first end', 'later', 'handler', 'task goes on'], $this->log);
    }

    public function testSignalCallsOutsideATaskThrow(): void
    {
        $this->expectException(\LogicException::class);
        $this->exec->allocSignal();
    }
}

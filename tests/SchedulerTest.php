<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Clock;
use PHPExec\Exec;
use PHPExec\Task;
use PHPExec\TaskState;
use PHPExec\Tests\Fixture\ShutsDownExec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Exec::class)]
#[CoversClass(Task::class)]
final class SchedulerTest extends TestCase
{
    use ShutsDownExec;

    private Exec $exec;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->exec = new Exec();
    }

    public function testRunDispatchesReadyTasksHighestPriorityFirst(): void
    {
        $this->addLoggingTask('low', -1);
        $this->addLoggingTask('high', 5);
        $this->addLoggingTask('mid', 0);

        $this->exec->run();

        self::assertSame(['high', 'mid', 'low'], $this->log);
    }

    public function testFindTaskWithoutNameReturnsTheRunningTask(): void
    {
        $task = new Task('me');
        $seen = null;
        $this->exec->addTask($task, function () use (&$seen): void {
            $seen = $this->exec->findTask();
        });

        self::assertNull($this->exec->findTask());
        $this->exec->run();

        self::assertSame($task, $seen);
        self::assertNull($this->exec->findTask());
    }

    public function testTaskWhoseCodeReturnsIsRemoved(): void
    {
        $task = $this->addLoggingTask('done', 0);

        $this->exec->run();

        self::assertSame(TaskState::Removed, $task->state);
    }

    public function testAddingAHigherPriorityTaskPreemptsTheCaller(): void
    {
        $this->exec->addTask(new Task('parent'), function (): void {
            $this->log[] = 'parent start';
            $this->addLoggingTask('child', 1);
            $this->log[] = 'parent end';
        });

        $this->exec->run();

        self::assertSame(['parent start', 'child', 'parent end'], $this->log);
    }

    public function testAddingALowerPriorityTaskDoesNotPreempt(): void
    {
        $this->exec->addTask(new Task('parent'), function (): void {
            $this->log[] = 'parent start';
            $this->addLoggingTask('child', -1);
            $this->log[] = 'parent end';
        });

        $this->exec->run();

        self::assertSame(['parent start', 'parent end', 'child'], $this->log);
    }

    public function testWaitReturnsAtOnceForAlreadyReceivedSignalsAndClearsThem(): void
    {
        $got = [];
        $task = $this->exec->addTask(new Task('t'), function () use (&$got): void {
            $self = $this->exec->findTask() ?? self::fail('no current task');
            $this->exec->signal($self, 0b0110_0000_0000_0000_0000);
            $got[] = $this->exec->wait(0b0010_0000_0000_0000_0000);
        });

        $this->exec->run();

        self::assertSame([0b0010_0000_0000_0000_0000], $got);
        self::assertSame(0b0100_0000_0000_0000_0000, $task->sigRecvd);
        self::assertSame(TaskState::Removed, $task->state);
    }

    public function testWaitingTaskSleepsUntilSignalledThenGetsOnlyTheBitsItWaitedFor(): void
    {
        $waiter = $this->exec->addTask(new Task('waiter'), function (): void {
            $this->log[] = 'waiter got ' . $this->exec->wait(1 << 20 | 1 << 21);
        });
        $this->exec->addTask(new Task('signaller', -1), function () use ($waiter): void {
            $this->log[] = 'signalling';
            $this->exec->signal($waiter, 1 << 21 | 1 << 22);
        });

        $this->exec->run();

        self::assertSame(['signalling', 'waiter got ' . (1 << 21)], $this->log);
        self::assertSame(1 << 22, $waiter->sigRecvd);
    }

    public function testRunReturnsWhenEveryTaskIsWaiting(): void
    {
        $waiter = $this->exec->addTask(new Task('waiter'), function (): void {
            $this->exec->wait(1 << 20);
        });

        $this->exec->run();

        self::assertSame(TaskState::Waiting, $waiter->state);
        self::assertSame(1 << 20, $waiter->sigWait);
    }

    public function testSignalFromOutsideRunWakesTheTaskOnTheNextRun(): void
    {
        $waiter = $this->exec->addTask(new Task('waiter'), function (): void {
            $this->log[] = 'got ' . $this->exec->wait(1 << 20);
        });
        $this->exec->run();

        $this->exec->signal($waiter, 1 << 20);
        self::assertSame(TaskState::Ready, $waiter->state);
        $this->exec->run();

        self::assertSame(['got ' . (1 << 20)], $this->log);
    }

    public function testSignalWithoutAWaitedBitLeavesTheTaskWaiting(): void
    {
        $waiter = $this->exec->addTask(new Task('waiter'), function (): void {
            $this->exec->wait(1 << 20);
        });
        $this->exec->run();

        $this->exec->signal($waiter, 1 << 21);

        self::assertSame(TaskState::Waiting, $waiter->state);
        self::assertSame(1 << 21, $waiter->sigRecvd);
    }

    public function testWakingAHigherPriorityTaskPreemptsTheSignaller(): void
    {
        $waiter = $this->exec->addTask(new Task('waiter', 5), function (): void {
            $this->exec->wait(1 << 20);
            $this->log[] = 'waiter woke';
        });
        $this->exec->addTask(new Task('signaller'), function () use ($waiter): void {
            $this->exec->signal($waiter, 1 << 20);
            $this->log[] = 'signaller continues';
        });

        $this->exec->run();

        self::assertSame(['waiter woke', 'signaller continues'], $this->log);
    }

    public function testWakingALowerPriorityTaskDoesNotPreempt(): void
    {
        $waiter = $this->exec->addTask(new Task('waiter', 5), function (): void {
            $this->exec->wait(1 << 20);
            $this->log[] = 'waiter woke';
        });
        $this->exec->addTask(new Task('signaller', 10), function () use ($waiter): void {
            $this->exec->signal($waiter, 1 << 20);
            $this->log[] = 'signaller continues';
        });

        $this->exec->run();

        self::assertSame(['signaller continues', 'waiter woke'], $this->log);
    }

    public function testForbidDefersPreemptionUntilTheMatchingPermit(): void
    {
        $this->exec->addTask(new Task('parent'), function (): void {
            $this->exec->forbid();
            $this->exec->forbid();
            $this->addLoggingTask('child', 1);
            $this->exec->permit();
            $this->log[] = 'still forbidden';
            $this->exec->permit();
            $this->log[] = 'parent end';
        });

        $this->exec->run();

        self::assertSame(['still forbidden', 'child', 'parent end'], $this->log);
    }

    public function testForbidDefersPreemptionBySignal(): void
    {
        $waiter = $this->exec->addTask(new Task('waiter', 5), function (): void {
            $this->exec->wait(1 << 20);
            $this->log[] = 'waiter woke';
        });
        $this->exec->addTask(new Task('signaller'), function () use ($waiter): void {
            $this->exec->forbid();
            $this->exec->signal($waiter, 1 << 20);
            $this->log[] = 'signaller still running';
            $this->exec->permit();
            $this->log[] = 'signaller end';
        });

        $this->exec->run();

        self::assertSame(['signaller still running', 'waiter woke', 'signaller end'], $this->log);
    }

    public function testWaitBreaksForbidAndRestoresItWhenTheTaskResumes(): void
    {
        $sleeper = $this->exec->addTask(new Task('sleeper', 5), function (): void {
            $this->exec->forbid();
            $this->exec->wait(1 << 20);
            $this->log[] = 'sleeper resumed';
            $this->addLoggingTask('urgent', 10);
            $this->log[] = 'sleeper still forbidden';
            $this->exec->permit();
        });
        $this->exec->addTask(new Task('other'), function () use ($sleeper): void {
            $this->log[] = 'other ran while sleeper forbade';
            $this->exec->signal($sleeper, 1 << 20);
        });

        $this->exec->run();

        self::assertSame(
            ['other ran while sleeper forbade', 'sleeper resumed', 'sleeper still forbidden', 'urgent'],
            $this->log,
        );
    }

    public function testForbidOfAnEndedTaskDoesNotLeakIntoTheNextTask(): void
    {
        $this->exec->addTask(new Task('sloppy', 5), function (): void {
            $this->exec->forbid();
        });
        $this->exec->addTask(new Task('next'), function (): void {
            $this->addLoggingTask('urgent', 10);
            $this->log[] = 'next end';
        });

        $this->exec->run();

        self::assertSame(['urgent', 'next end'], $this->log);
    }

    public function testFindTaskByNameSearchesReadyThenWaitingThenRunning(): void
    {
        $waiting = $this->exec->addTask(new Task('dup'), function (): void {
            $this->exec->wait(1 << 20);
        });
        $this->exec->run();
        $ready = new Task('dup', -1);
        $beforeReady = $afterReady = $missing = null;
        $this->exec->addTask(new Task('dup', 1), function () use ($ready, &$beforeReady, &$afterReady, &$missing): void {
            $beforeReady = $this->exec->findTask('dup');
            $this->exec->addTask($ready, static function (): void {});
            $afterReady = $this->exec->findTask('dup');
            $missing = $this->exec->findTask('missing');
        });

        $this->exec->run();

        self::assertSame($waiting, $beforeReady);
        self::assertSame($ready, $afterReady);
        self::assertNull($missing);
    }

    public function testFindTaskByNameFindsTheRunningTaskLast(): void
    {
        $found = null;
        $task = new Task('solo');
        $this->exec->addTask($task, function () use (&$found): void {
            $found = $this->exec->findTask('solo');
        });

        $this->exec->run();

        self::assertSame($task, $found);
    }

    public function testSetTaskPriReturnsTheOldPriorityAndReordersAReadyTask(): void
    {
        $this->addLoggingTask('first', 1);
        $late = $this->addLoggingTask('late', 0);

        self::assertSame(0, $this->exec->setTaskPri($late, 2));
        $this->exec->run();

        self::assertSame(2, $late->priority);
        self::assertSame(['late', 'first'], $this->log);
    }

    public function testRaisingAReadyTaskAboveTheCallerPreemptsIt(): void
    {
        $other = $this->addLoggingTask('other', -1);
        $this->exec->addTask(new Task('caller'), function () use ($other): void {
            $this->exec->setTaskPri($other, 1);
            $this->log[] = 'caller end';
        });

        $this->exec->run();

        self::assertSame(['other', 'caller end'], $this->log);
    }

    public function testLoweringTheRunningTaskBelowAReadyTaskPreemptsIt(): void
    {
        $this->addLoggingTask('other', 0);
        $this->exec->addTask(new Task('caller', 1), function (): void {
            $self = $this->exec->findTask() ?? self::fail('no current task');
            $this->exec->setTaskPri($self, -1);
            $this->log[] = 'caller end';
        });

        $this->exec->run();

        self::assertSame(['other', 'caller end'], $this->log);
    }

    #[TestWith([128])]
    #[TestWith([-129])]
    public function testSetTaskPriRejectsPriorityOutsideSignedByte(int $priority): void
    {
        $task = $this->addLoggingTask('t', 0);

        $this->expectException(\RangeException::class);
        $this->exec->setTaskPri($task, $priority);
    }

    public function testRemTaskWithoutATaskEndsTheCallerAtOnce(): void
    {
        $task = $this->exec->addTask(new Task('quitter'), function (): void {
            $this->log[] = 'before';
            $this->exec->remTask();
            $this->log[] = 'after';
        });
        $this->addLoggingTask('next', -1);

        $this->exec->run();

        self::assertSame(['before', 'next'], $this->log);
        self::assertSame(TaskState::Removed, $task->state);
    }

    public function testRemTaskRemovesAReadyTaskSoItNeverRuns(): void
    {
        $victim = $this->addLoggingTask('victim', -1);
        $this->exec->addTask(new Task('killer'), function () use ($victim): void {
            $this->exec->remTask($victim);
        });

        $this->exec->run();

        self::assertSame([], $this->log);
        self::assertSame(TaskState::Removed, $victim->state);
        self::assertNull($this->exec->findTask('victim'));
    }

    public function testRemTaskRemovesAWaitingTaskSoSignalsNoLongerWakeIt(): void
    {
        $victim = $this->exec->addTask(new Task('victim'), function (): void {
            $this->exec->wait(1 << 20);
            $this->log[] = 'victim woke';
        });
        $this->exec->run();

        $this->exec->remTask($victim);
        $this->exec->signal($victim, 1 << 20);
        $this->exec->run();

        self::assertSame([], $this->log);
        self::assertSame(TaskState::Removed, $victim->state);
        self::assertNull($this->exec->findTask('victim'));
    }

    public function testRemTaskOfATaskThatWasNeverAddedThrows(): void
    {
        $this->expectException(\LogicException::class);
        $this->exec->remTask(new Task('stranger'));
    }

    public function testATaskThatThrowsLeavesExecUsable(): void
    {
        $waiter = $this->exec->addTask(new Task('waiter', -1), function (): void {
            $this->log[] = 'waiter got ' . $this->exec->wait(1 << 20);
        });
        $crasher = $this->exec->addTask(new Task('crasher'), function (): void {
            $this->exec->forbid();
            throw new \DomainException('boom');
        });

        try {
            $this->exec->run();
            self::fail('exception was swallowed');
        } catch (\DomainException) {
        }

        self::assertSame(TaskState::Removed, $crasher->state);
        self::assertNull($this->exec->findTask());
        $this->exec->signal($waiter, 1 << 20);
        $this->addLoggingTask('urgent', 10);
        $this->exec->run();
        self::assertSame(['urgent', 'waiter got ' . (1 << 20)], $this->log);
    }

    public function testEveryTaskExitCleanupRunsWhenALaterOneThrows(): void
    {
        $this->exec->addTask(new Task('task'), function (): void {
            $this->exec->onTaskExit(function (): void {
                $this->log[] = 'first registered';
            });
            $this->exec->onTaskExit(function (): void {
                throw new \DomainException('cleanup failed');
            });
        });

        try {
            $this->exec->run();
            self::fail('cleanup failure was swallowed');
        } catch (\DomainException $error) {
            self::assertSame('cleanup failed', $error->getMessage());
        }

        self::assertSame(['first registered'], $this->log);
    }

    public function testRemovingASuspendedTaskUnwindsItInItsOwnContext(): void
    {
        $victim = $this->exec->addTask(new Task('victim', 1), function (): void {
            $this->exec->forbid();
            try {
                $this->exec->wait(1 << 20);
                $this->log[] = 'victim woke';
            } finally {
                $this->log[] = 'victim cleanup as ' . ($this->exec->findTask()->name ?? 'nobody');
                $this->exec->permit();
            }
        });
        $this->exec->addTask(new Task('killer'), function () use ($victim): void {
            $this->exec->remTask($victim);
            $this->log[] = 'killer continues as ' . ($this->exec->findTask()->name ?? 'nobody');
            $this->addLoggingTask('urgent', 10);
            $this->log[] = 'killer end';
        });

        $this->exec->run();

        self::assertSame(
            ['victim cleanup as victim', 'killer continues as killer', 'urgent', 'killer end'],
            $this->log,
        );
    }

    public function testSelfRemovalUnwindsTheTaskInItsOwnContext(): void
    {
        $this->exec->addTask(new Task('quitter'), function (): void {
            try {
                $this->exec->remTask();
            } finally {
                $this->log[] = 'cleanup as ' . ($this->exec->findTask()->name ?? 'nobody');
            }
        });

        $this->exec->run();

        self::assertSame(['cleanup as quitter'], $this->log);
        self::assertNull($this->exec->findTask());
    }

    public function testAddingATaskThatIsAlreadyInTheSystemThrows(): void
    {
        $task = $this->addLoggingTask('t', 0);

        $this->expectException(\LogicException::class);
        $this->exec->addTask($task, static function (): void {});
    }

    public function testARemovedTaskCanBeAddedAgain(): void
    {
        $task = $this->addLoggingTask('again', 0);
        $this->exec->run();

        $this->exec->addTask($task, function (): void {
            $this->log[] = 'second life';
        });
        $this->exec->run();

        self::assertSame(['again', 'second life'], $this->log);
    }

    public function testRunFromInsideATaskThrows(): void
    {
        $this->exec->addTask(new Task('nested'), function (): void {
            $this->exec->run();
        });

        $this->expectException(\LogicException::class);
        $this->exec->run();
    }

    #[TestWith([128])]
    #[TestWith([-129])]
    public function testATaskPriorityMustBeASignedByte(int $priority): void
    {
        $this->expectException(\RangeException::class);
        $task = new Task('x', $priority);
        self::fail("accepted priority {$task->priority}");
    }

    public function testRemTaskSwitchesToATaskTheRemovedTasksCleanupMadeReady(): void
    {
        $victim = $this->exec->addTask(new Task('victim', 1), function (): void {
            try {
                $this->exec->wait(1 << 20);
            } finally {
                $this->addLoggingTask('urgent', 10);
            }
        });
        $this->exec->addTask(new Task('killer'), function () use ($victim): void {
            $this->exec->remTask($victim);
            $this->log[] = 'killer continues';
        });

        $this->exec->run();

        self::assertSame(['urgent', 'killer continues'], $this->log);
    }

    public function testAForbidTakenOutsideAnyTaskDoesNotReachTheTasks(): void
    {
        $this->exec->forbid();
        $this->exec->addTask(new Task('parent'), function (): void {
            $this->addLoggingTask('child', 5);
            $this->log[] = 'parent after addTask';
        });

        $this->exec->run();
        $this->exec->permit();

        self::assertSame(['child', 'parent after addTask'], $this->log);
    }

    public function testSetTaskPriOfATaskNotInTheSystemThrows(): void
    {
        $this->expectException(\LogicException::class);
        $this->exec->setTaskPri(new Task('stranger'), 5);
    }

    public function testAReaddedTaskStartsWithFreshSignalState(): void
    {
        $task = $this->exec->addTask(new Task('t'), function (): void {
            $this->exec->allocSignal(25);
            $this->exec->setExcept(1 << 26, 1 << 26);
            $this->exec->wait(1 << 20);
        });
        $this->exec->run();
        $this->exec->signal($task, 1 << 21);
        $this->exec->remTask($task);

        $state = [];
        $this->exec->addTask($task, function () use ($task, &$state): void {
            $state = [$task->sigRecvd, $task->sigWait, $task->sigExcept, $task->sigAlloc];
        });
        $this->exec->run();

        self::assertSame([0, 0, 0, 0xFFFF], $state);
    }

    public function testShutdownRemovesEveryRemainingTaskReadyOnesFirstEachAsItself(): void
    {
        $first = $this->cleanupLogger('W1');
        $second = $this->cleanupLogger('W2');
        $this->exec->run();
        $this->exec->signal($second, 1 << 20);

        $this->exec->shutdown();

        self::assertSame(['W2 cleanup as W2', 'W1 cleanup as W1'], $this->log);
        self::assertSame([TaskState::Removed, TaskState::Removed], [$first->state, $second->state]);
        self::assertNull($this->exec->findTask('W1') ?? $this->exec->findTask('W2'));
    }

    public function testShutdownCopesWithCleanupThatRemovesOrAddsTasks(): void
    {
        $child = new Task('child');
        $added = null;
        $this->exec->addTask(new Task('parent'), function () use ($child, &$added): void {
            try {
                $this->exec->wait(1 << 20);
            } finally {
                $this->exec->remTask($child);
                $added = $this->exec->addTask(new Task('late'), static function (): void {});
            }
        });
        $this->exec->addTask($child, function (): void {
            $this->exec->wait(1 << 20);
        });
        $this->exec->run();

        $this->exec->shutdown();

        self::assertSame(TaskState::Removed, $child->state);
        self::assertSame(TaskState::Removed, $added?->state);
        self::assertNull($this->exec->findTask('late'));
    }

    public function testATaskThatRemovesItselfDuringItsCleanupIsSimplyRemoved(): void
    {
        $victim = $this->exec->addTask(new Task('victim'), function (): void {
            try {
                $this->exec->wait(1 << 20);
            } finally {
                $this->exec->remTask();
                $this->log[] = 'cleanup continues';
            }
        });
        $this->exec->run();

        $this->exec->remTask($victim);

        self::assertSame(['cleanup continues'], $this->log);
        self::assertSame(TaskState::Removed, $victim->state);
    }

    public function testWaitingDuringCleanupIsRefusedAndLeavesTheTaskRemoved(): void
    {
        $victim = $this->exec->addTask(new Task('victim'), function (): void {
            try {
                $this->exec->wait(1 << 20);
            } finally {
                try {
                    $this->exec->wait(1 << 21);
                } catch (\LogicException) {
                    $this->log[] = 'wait refused';
                }
            }
        });
        $this->exec->run();

        $this->exec->remTask($victim);

        self::assertSame(['wait refused'], $this->log);
        self::assertSame(TaskState::Removed, $victim->state);
        self::assertNull($this->exec->findTask('victim'));
    }

    public function testRemTaskReschedulesEvenWhenTheRemovedTasksCleanupThrows(): void
    {
        $victim = $this->exec->addTask(new Task('victim', 1), function (): void {
            try {
                $this->exec->wait(1 << 20);
            } finally {
                $this->addLoggingTask('urgent', 10);
                throw new \DomainException('cleanup failed');
            }
        });
        $this->exec->addTask(new Task('killer'), function () use ($victim): void {
            try {
                $this->exec->remTask($victim);
            } catch (\DomainException) {
                $this->log[] = 'killer caught';
            }
        });

        $this->exec->run();

        self::assertSame(['urgent', 'killer caught'], $this->log);
    }

    public function testGuestRemovalDiscardsTheFiberWhenGuestTeardownThrows(): void
    {
        $victim = $this->exec->addTask(new Task('victim', 1), function (): void {
            try {
                $this->exec->wait(1 << 20);
            } finally {
                $this->log[] = 'victim Fiber discarded';
            }
        });
        $this->exec->addTask(new Task('remover'), function () use ($victim): void {
            try {
                $this->exec->removeGuestTask($victim, function () use ($victim): void {
                    self::assertSame(TaskState::Removed, $victim->state);
                    $this->log[] = 'guest teardown';

                    throw new \DomainException('teardown failed');
                });
            } catch (\DomainException $error) {
                $this->log[] = $error->getMessage();
            }
        });
        $this->exec->run();

        self::assertSame(['guest teardown', 'victim Fiber discarded', 'teardown failed'], $this->log);
        self::assertNull($this->exec->findTask('victim'));
    }

    public function testATaskRunningASecondExecIsNotSwitchedOutFromInsideIt(): void
    {
        $other = new Exec();
        $waiter = $this->exec->addTask(new Task('W', 5), function (): void {
            $this->exec->wait(1 << 20);
            $this->log[] = 'W woke';
        });
        $this->exec->run();
        $this->exec->addTask(new Task('T'), function () use ($other, $waiter): void {
            $other->addTask(new Task('inner'), function () use ($waiter): void {
                $this->exec->signal($waiter, 1 << 20);
                $this->log[] = 'inner end';
            });
            $other->run();
            $this->log[] = 'T after inner';
            Exec::checkpoint();
            $this->log[] = 'T end';
        });

        try {
            $this->exec->run();
        } finally {
            $other->shutdown();
        }

        self::assertSame(['inner end', 'T after inner', 'W woke', 'T end'], $this->log);
    }

    public function testATaskOfASecondExecCannotWaitOrEndTheOuterTask(): void
    {
        $other = new Exec();
        $this->exec->addTask(new Task('T'), function () use ($other): void {
            $other->addTask(new Task('inner'), function (): void {
                foreach ([fn() => $this->exec->wait(1 << 20), fn() => $this->exec->remTask()] as $call) {
                    try {
                        $call();
                    } catch (\LogicException $e) {
                        $this->log[] = $e->getMessage();
                    }
                }
            });
            $other->run();
            $this->log[] = 'T end';
        });

        try {
            $this->exec->run();
        } finally {
            $other->shutdown();
        }

        $refusal = 'Only code running as the task itself can do this';
        self::assertSame([$refusal, $refusal, 'T end'], $this->log);
    }

    public function testATaskThatSuspendsItsOwnFiberIsEndedWithAnError(): void
    {
        $task = $this->exec->addTask(new Task('T'), function (): void {
            try {
                \Fiber::suspend();
            } finally {
                $this->log[] = 'T cleanup';
            }
        });

        try {
            $this->exec->run();
            self::fail('run() returned');
        } catch (\LogicException $e) {
            self::assertSame('Task code suspended its own fiber; only Exec may do that', $e->getMessage());
        }

        self::assertSame(['T cleanup'], $this->log);
        self::assertSame(TaskState::Removed, $task->state);
    }

    public function testAClockThatThrowsLeavesTheTaskReadyAndTheExecUsable(): void
    {
        $clock = new class implements Clock {
            public bool $broken = true;

            public function nanoseconds(): int
            {
                return $this->broken ? throw new \RuntimeException('clock') : 0;
            }
        };
        $this->exec = new Exec($clock);
        $this->addLoggingTask('T', 0);

        try {
            $this->exec->run();
            self::fail('run() returned');
        } catch (\RuntimeException $e) {
            self::assertSame('clock', $e->getMessage());
        }
        $clock->broken = false;
        $this->exec->run();

        self::assertSame(['T'], $this->log);
    }

    public function testATaskOfAnotherExecIsRefusedBeforeAnythingChanges(): void
    {
        $other = new Exec();
        $ready = $this->exec->addTask(new Task('ready'), static function (): void {});
        $waiting = $this->exec->addTask(new Task('waiting', 1), function (): void {
            $this->exec->wait(1 << 20);
        });
        $this->exec->run();
        $this->exec->addTask($ready, static function (): void {});
        $refusals = [];

        foreach ([
            fn() => $other->setTaskPri($ready, 5),
            fn() => $other->signal($waiting, 1 << 21),
            fn() => $other->remTask($ready),
        ] as $call) {
            try {
                $call();
            } catch (\LogicException $e) {
                $refusals[] = $e->getMessage();
            }
        }

        self::assertSame(array_fill(0, 3, 'Task belongs to another Exec'), $refusals);
        self::assertSame(0, $ready->priority);
        self::assertSame(0, $waiting->sigRecvd);
        self::assertSame($ready, $this->exec->findTask('ready'));
    }

    public function testShutdownRemovesEveryTaskEvenWhenACleanupThrows(): void
    {
        foreach (['first', 'second'] as $name) {
            $this->exec->addTask(new Task($name), function () use ($name): void {
                try {
                    $this->exec->wait(1 << 20);
                } finally {
                    $this->log[] = "{$name} cleanup";
                    throw new \DomainException("{$name} failed");
                }
            });
        }
        $this->exec->run();

        try {
            $this->exec->shutdown();
            self::fail('cleanup failure was swallowed');
        } catch (\DomainException $e) {
            self::assertSame('first failed', $e->getMessage());
        }

        self::assertSame(['first cleanup', 'second cleanup'], $this->log);
        self::assertNull($this->exec->findTask('second'));
    }

    public function testShutdownFromInsideATaskThrows(): void
    {
        $this->exec->addTask(new Task('t'), function (): void {
            $this->exec->shutdown();
        });

        $this->expectException(\LogicException::class);
        $this->exec->run();
    }

    public function testACleanupThatRemovesAnotherTaskLeavesTheFirstRemoverFindable(): void
    {
        foreach (['inner', 'middle'] as $name) {
            $this->exec->addTask(new Task($name), function () use ($name): void {
                try {
                    $this->exec->wait(1 << 20);
                } finally {
                    if ($name === 'middle') {
                        $this->exec->remTask($this->exec->findTask('inner') ?? self::fail('no inner'));
                    } else {
                        $this->log[] = $this->exec->findTask('killer') === null ? 'killer not found' : 'found the killer';
                    }
                }
            });
        }
        $this->exec->run();
        $this->exec->addTask(new Task('killer'), function (): void {
            $this->exec->remTask($this->exec->findTask('middle') ?? self::fail('no middle'));
        });

        $this->exec->run();

        self::assertSame(['found the killer'], $this->log);
    }

    public function testATaskBeingRemovedCanFindButNotRemoveTheTaskRemovingIt(): void
    {
        $this->exec->addTask(new Task('victim'), function (): void {
            try {
                $this->exec->wait(1 << 20);
            } finally {
                $killer = $this->exec->findTask('killer');
                $this->log[] = $killer === null ? 'killer not found' : 'found the killer';
                try {
                    $this->exec->remTask($killer ?? self::fail('no killer to remove'));
                } catch (\LogicException $e) {
                    $this->log[] = $e->getMessage();
                }
            }
        });
        $this->exec->run();
        $this->exec->addTask(new Task('killer'), function (): void {
            $this->exec->remTask($this->exec->findTask('victim') ?? self::fail('no victim'));
            $this->log[] = 'killer end';
        });

        $this->exec->run();

        self::assertSame(['found the killer', 'Cannot RemTask() a task that is removing this one', 'killer end'], $this->log);
    }

    public function testPermitWithoutForbidThrows(): void
    {
        $this->expectException(\LogicException::class);
        $this->exec->permit();
    }

    public function testARemovedTaskThatHoldsItsOwnFiberInALocalStillCleansUpAtOnceAsItself(): void
    {
        $task = $this->exec->addTask(new Task('x'), function (): void {
            $me = \Fiber::getCurrent();
            try {
                $this->exec->wait(1 << 20);
            } finally {
                $this->log[] = 'x cleanup as ' . ($this->exec->findTask()->name ?? 'nobody') . ($me === null ? '' : ', fiber held');
            }
        });
        $this->exec->run();

        $this->exec->remTask($task);
        $this->log[] = 'removed';

        self::assertSame(['x cleanup as x, fiber held', 'removed'], $this->log);
    }

    public function testRemovingATaskWhoseFiberIsHeldElsewhereThrowsAndItsLateCleanupLeavesTheRunningTaskAlone(): void
    {
        $kept = null;
        $task = $this->exec->addTask(new Task('x'), function () use (&$kept): void {
            $kept = \Fiber::getCurrent();
            $this->exec->forbid();
            $this->exec->forbid();
            try {
                $this->exec->wait(1 << 20);
            } finally {
                $this->log[] = 'x cleanup';
            }
        });
        $this->exec->run();

        try {
            $this->exec->remTask($task);
            self::fail('removed a task whose fiber is held elsewhere');
        } catch (\LogicException $e) {
            $this->log[] = $e->getMessage();
        }
        $this->exec->addTask(new Task('y'), function () use (&$kept): void {
            $kept = null;
            try {
                $this->exec->permit();
                $this->log[] = 'y was under Forbid';
            } catch (\LogicException $e) {
                $this->log[] = $e->getMessage();
            }
        });
        $this->exec->run();

        self::assertSame([
            "Task x is removed, but its fiber is held elsewhere, so its cleanup runs only when that goes",
            'x cleanup',
            'Permit() without Forbid()',
        ], $this->log);
    }

    public function testATaskRemovedByAnotherTaskWhileHoldingItsOwnFiberInALocalCleansUpAtOnceAsItself(): void
    {
        $victim = $this->exec->addTask(new Task('x'), function (): void {
            $me = \Fiber::getCurrent();
            try {
                $this->exec->wait(1 << 20);
            } finally {
                $this->log[] = 'x cleanup as ' . ($this->exec->findTask()->name ?? 'nobody') . ($me === null ? '' : ', fiber held');
            }
        });
        $this->exec->run();
        $this->exec->addTask(new Task('killer'), function () use ($victim): void {
            $this->exec->remTask($victim);
            $this->log[] = 'killer goes on as ' . ($this->exec->findTask()->name ?? 'nobody');
        });

        $this->exec->run();

        self::assertSame(['x cleanup as x, fiber held', 'killer goes on as killer'], $this->log);
    }

    public function testATaskThatSuspendsItsOwnFiberWhileItIsHeldElsewhereStillSaysSo(): void
    {
        $kept = null;
        $this->exec->addTask(new Task('T'), static function () use (&$kept): void {
            $kept = \Fiber::getCurrent();
            \Fiber::suspend();
        });

        try {
            $this->exec->run();
            self::fail('run() returned');
        } catch (\LogicException $e) {
            self::assertSame('Task code suspended its own fiber; only Exec may do that', $e->getMessage());
        } finally {
            $kept = null;
        }
    }

    public function testATaskThatRemovesItselfWhileItsFiberIsHeldElsewhereSaysSo(): void
    {
        $kept = null;
        $task = $this->exec->addTask(new Task('T'), function () use (&$kept): void {
            $kept = \Fiber::getCurrent();
            try {
                $this->exec->remTask();
            } finally {
                $this->log[] = 'T cleanup';
            }
        });

        try {
            $this->exec->run();
            self::fail('run() returned');
        } catch (\LogicException $e) {
            $this->log[] = $e->getMessage();
        }
        $kept = null;

        self::assertSame(['Task T is removed, but its fiber is held elsewhere, so its cleanup runs only when that goes', 'T cleanup'], $this->log);
        self::assertSame(TaskState::Removed, $task->state);
    }

    public function testARemovedTasksExceptionHandlerDoesNotRunInsideAnotherExecsTask(): void
    {
        $other = new Exec();
        try {
            $task = $this->exec->addTask(new Task('x'), function () use ($other): void {
                $this->exec->running()->exceptCode = function (): int {
                    $this->log[] = 'handler';

                    return 0;
                };
                $this->exec->setExcept(1 << 21, 1 << 21);
                try {
                    $this->exec->wait(1 << 20);
                } finally {
                    $x = $this->exec->findTask() ?? self::fail('no x');
                    $other->addTask(new Task('u'), function () use ($x): void {
                        $this->exec->signal($x, 1 << 21);
                        $this->log[] = 'u signalled';
                    });
                    $other->run();
                    $this->exec->setSignal(0, 0);
                    $this->log[] = 'cleanup done';
                }
            });
            $this->exec->run();

            $this->exec->remTask($task);
        } finally {
            $other->shutdown();
        }

        self::assertSame(['u signalled', 'handler', 'cleanup done'], $this->log);
    }

    public function testAnExecDroppedWithACleanupThatThrowsReportsItInsteadOfThrowingFromTheCollector(): void
    {
        $exec = new Exec();
        $exec->addTask(new Task('t'), static function () use ($exec): void {
            try {
                $exec->wait(1 << 20);
            } finally {
                throw new \RuntimeException('cleanup failed');
            }
        });
        $exec->run();
        $reported = [];
        set_error_handler(static function (int $level, string $message) use (&$reported): bool {
            $reported[] = $message;

            return true;
        }, E_USER_WARNING);
        try {
            unset($exec);
            gc_collect_cycles();
        } finally {
            restore_error_handler();
        }

        self::assertSame(['Exec was dropped without shutdown(), and a cleanup threw: cleanup failed'], $reported);
    }

    /** A task that waits for 1 << 20 and logs its cleanup when it is removed instead. */
    private function cleanupLogger(string $name): Task
    {
        return $this->exec->addTask(new Task($name), function () use ($name): void {
            try {
                $this->exec->wait(1 << 20);
                $this->log[] = "{$name} woke";
            } finally {
                $this->log[] = "{$name} cleanup as " . ($this->exec->findTask()->name ?? 'nobody');
            }
        });
    }

    private function addLoggingTask(string $name, int $priority): Task
    {
        $task = new Task($name, $priority);
        $this->exec->addTask($task, function () use ($name): void {
            $this->log[] = $name;
        });

        return $task;
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Clock;
use PHPExec\Exec;
use PHPExec\HrtimeClock;
use PHPExec\Node;
use PHPExec\NodeList;
use PHPExec\Task;
use PHPExec\Tests\Fixture\FakeClock;
use PHPExec\Tests\Fixture\ShutsDownExec;
use PHPExec\Tests\Fixture\Ticks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Exec::class)]
#[CoversClass(HrtimeClock::class)]
final class TimeSliceTest extends TestCase
{
    use ShutsDownExec;

    private const int MS = 1_000_000;

    private FakeClock $clock;

    private Exec $exec;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->exec = new Exec($this->clock, 3 * self::MS);
    }

    public function testEqualPriorityTasksTakeTurnsWhenTheirQuantumRunsOut(): void
    {
        $this->spinner('A', 0, 6);
        $this->spinner('B', 0, 6);

        $this->exec->run();

        self::assertSame(['A', 'A', 'A', 'B', 'B', 'B', 'A', 'A', 'A', 'B', 'B', 'B'], $this->log);
    }

    public function testACheckpointBeforeTheQuantumRunsOutKeepsTheCpu(): void
    {
        $this->spinner('A', 0, 2);
        $this->spinner('B', 0, 2);

        $this->exec->run();

        self::assertSame(['A', 'A', 'B', 'B'], $this->log);
    }

    /** @param list<string> $order */
    #[TestWith([5 * self::MS, false, ['caller', 'peer']], 'host quantum expired')]
    #[TestWith([0, true, ['peer', 'caller']], 'guest quantum expired')]
    public function testGuestScheduleUsesTheGuestQuantum(int $elapsed, bool $guestExpired, array $order): void
    {
        $this->exec->addTask(new Task('caller'), function () use ($elapsed, $guestExpired): void {
            $this->clock->advance($elapsed);
            $this->exec->scheduleGuestTask($guestExpired, guestNestingHolds: 0, exceptionPending: false);
            $this->log[] = 'caller';
        });
        $this->exec->addTask(new Task('peer'), function (): void {
            $this->log[] = 'peer';
        });

        $this->exec->run();

        self::assertSame($order, $this->log);
    }

    public function testAnExpiredQuantumNeverHandsTheCpuToALowerPriority(): void
    {
        $this->spinner('high', 1, 5);
        $this->spinner('low', 0, 1);

        $this->exec->run();

        self::assertSame(['high', 'high', 'high', 'high', 'high', 'low'], $this->log);
    }

    public function testForbidHoldsTheCpuPastTheQuantumAndPermitHandsItOver(): void
    {
        $this->exec->addTask(new Task('A'), function (): void {
            $this->exec->forbid();
            for ($i = 0; $i < 5; ++$i) {
                Exec::checkpoint();
                $this->log[] = 'A';
                $this->clock->advance(self::MS);
            }
            $this->exec->permit();
            $this->log[] = 'A after permit';
        });
        $this->spinner('B', 0, 1);

        $this->exec->run();

        self::assertSame(['A', 'A', 'A', 'A', 'A', 'B', 'A after permit'], $this->log);
    }

    public function testAnExecCallThatReschedulesAlsoEndsAnExpiredQuantum(): void
    {
        $this->exec->addTask(new Task('A'), function (): void {
            $this->clock->advance(5 * self::MS);
            $this->spinner('B', 0, 1);
            $this->log[] = 'A after addTask';
        });

        $this->exec->run();

        self::assertSame(['B', 'A after addTask'], $this->log);
    }

    public function testASignalThatWakesNobodyStillEndsAnExpiredQuantum(): void
    {
        $this->exec->addTask(new Task('A'), function (): void {
            $this->clock->advance(5 * self::MS);
            $this->exec->signal($this->exec->running(), 1 << 21);
            $this->log[] = 'A after signal';
        });
        $this->spinner('B', 0, 1);

        $this->exec->run();

        self::assertSame(['B', 'A after signal'], $this->log);
    }

    public function testEachDispatchStartsAFreshQuantum(): void
    {
        $this->exec->addTask(new Task('A'), function (): void {
            $this->clock->advance(5 * self::MS);
            $this->exec->wait(1 << 20);
            Exec::checkpoint();
            $this->log[] = 'A kept the cpu';
        });
        $this->exec->run();
        $this->spinner('B', 0, 1);
        $this->exec->signal($this->exec->findTask('A') ?? self::fail('no A'), 1 << 20);
        $this->spinner('D', 0, 1);

        $this->exec->run();

        self::assertSame(['B', 'A kept the cpu', 'D'], $this->log);
    }

    public function testACheckpointOutsideAnyTaskDoesNothing(): void
    {
        Exec::checkpoint();

        self::assertNull($this->exec->findTask());
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function testTheQuantumMustBePositive(int $quantum): void
    {
        $this->expectException(\RangeException::class);
        $exec = new Exec($this->clock, $quantum);
        self::fail('accepted quantum ' . $exec::class);
    }

    public function testTheDefaultClockIsMonotonicNanoseconds(): void
    {
        $clock = new HrtimeClock();
        $before = $clock->nanoseconds();

        self::assertGreaterThanOrEqual($before, $clock->nanoseconds());
    }

    public function testAHookThatReachesACheckpointInsideAListUpdateSwitchesOnlyAfterIt(): void
    {
        /** @var NodeList<Node> $list */
        $list = new NodeList();
        $this->exec->addTask(new Task('A'), function () use ($list): void {
            $this->clock->advance(3 * self::MS);
            $list->enqueue(self::hookedNode(static fn() => Exec::checkpoint()));
            $this->log[] = 'A enqueued';
            Exec::checkpoint();
            $this->log[] = 'A end';
        });
        $this->exec->addTask(new Task('B'), function (): void {
            $this->log[] = 'B';
        });

        $this->exec->run();

        self::assertSame(['A enqueued', 'B', 'A end'], $this->log);
    }

    public function testAHookCannotWaitInsideAListUpdate(): void
    {
        /** @var NodeList<Node> $list */
        $list = new NodeList();
        $this->exec->addTask(new Task('A'), function () use ($list): void {
            try {
                $list->enqueue(self::hookedNode(fn() => $this->exec->wait(1 << 20)));
            } catch (\LogicException $e) {
                $this->log[] = $e->getMessage();
            }
            $this->log[] = $this->exec->findTask()?->state->name ?? 'none';
        });

        $this->exec->run();

        self::assertSame(["Cannot Wait() in the middle of one of Exec's own updates", 'Running'], $this->log);
    }

    public function testAHookCannotRemoveItsTaskInsideAListUpdate(): void
    {
        /** @var NodeList<Node> $list */
        $list = new NodeList();
        $this->exec->addTask(new Task('A'), function () use ($list): void {
            try {
                $list->enqueue(self::hookedNode(fn() => $this->exec->remTask()));
            } catch (\LogicException $e) {
                $this->log[] = $e->getMessage();
            }
            $this->log[] = $this->exec->findTask()?->state->name ?? 'none';
        });

        $this->exec->run();

        self::assertSame(["Cannot RemTask() itself in the middle of one of Exec's own updates", 'Running'], $this->log);
    }

    public function testAPreemptionPHPCannotSwitchForWaitsForTheNextPreemptionPoint(): void
    {
        $this->exec->addTask(new Task('A'), function (): void {
            $this->clock->advance(3 * self::MS);
            Ticks::once(static fn() => Exec::checkpoint());
            $this->log[] = 'A after the tick';
            Exec::checkpoint();
            $this->log[] = 'A end';
        });
        $this->spinner('B', 0, 1);

        $this->exec->run();

        self::assertSame(['A after the tick', 'B', 'A end'], $this->log);
    }

    public function testAWaitPHPCannotSwitchForThrowsAndLeavesTheTaskRunning(): void
    {
        $this->exec->addTask(new Task('A'), function (): void {
            try {
                Ticks::once(function (): void {
                    $this->exec->wait(1 << 20);
                });
            } catch (\FiberError $e) {
                $this->log[] = $e->getMessage();
            }
            $this->log[] = $this->exec->running()->state->name;
        });

        $this->exec->run();

        self::assertSame(['Cannot switch fibers in current execution context', 'Running'], $this->log);
        self::assertNull($this->exec->findTask('A'));
    }

    public function testRefusedFiberSwitchRollsBackTheGuestHookWithItsSchedulerHoldsRestored(): void
    {
        $task = new Task('A');
        $this->exec->addTask($task, function () use ($task): void {
            $this->exec->forbid();
            $task->bindGuestSwitch(function (bool $launch): ?\Closure {
                if ($launch) {
                    return null;
                }
                $this->exec->forbid();

                return function (): void {
                    self::assertSame('Running', $this->exec->running()->state->name);
                    $this->exec->permit();
                    $this->log[] = 'switch rolled back';
                };
            });
            try {
                Ticks::once(function (): void {
                    $this->exec->wait(1 << 20);
                });
                self::fail('accepted a task switch from a tick function');
            } catch (\FiberError) {
                $this->log[] = 'wait refused';
            }
            $this->exec->permit();
        });

        $this->exec->run();

        self::assertSame(['switch rolled back', 'wait refused'], $this->log);
    }

    public function testARemTaskPHPCannotSwitchForThrowsAndLeavesTheTaskRunning(): void
    {
        $this->exec->addTask(new Task('A'), function (): void {
            try {
                Ticks::once(fn() => $this->exec->remTask());
            } catch (\FiberError $e) {
                $this->log[] = $e->getMessage();
            }
            $this->log[] = $this->exec->running()->state->name;
        });

        $this->exec->run();

        self::assertSame(['Cannot switch fibers in current execution context', 'Running'], $this->log);
    }

    public function testAHookCannotRunAnotherExecInsideAListUpdate(): void
    {
        $inner = new Exec($this->clock);
        $inner->addTask(new Task('inner'), function (): void {
            $this->log[] = 'inner ran';
        });
        /** @var NodeList<Node> $list */
        $list = new NodeList();

        try {
            $list->enqueue(self::hookedNode(static fn() => $inner->run()));
        } catch (\LogicException $e) {
            $this->log[] = $e->getMessage();
        } finally {
            $inner->shutdown();
        }

        self::assertSame(["Cannot run() in the middle of one of Exec's own updates"], $this->log);
    }

    public function testAHookThatThrowsInsideAListUpdateLeavesPreemptionWorking(): void
    {
        /** @var NodeList<Node> $list */
        $list = new NodeList();
        $this->exec->addTask(new Task('A'), function () use ($list): void {
            try {
                $list->enqueue(self::hookedNode(static fn() => throw new \DomainException('hook')));
            } catch (\DomainException) {
            }
            $this->clock->advance(3 * self::MS);
            Exec::checkpoint();
            $this->log[] = 'A end';
        });
        $this->exec->addTask(new Task('B'), function (): void {
            $this->log[] = 'B';
        });

        $this->exec->run();

        self::assertSame(['B', 'A end'], $this->log);
    }

    public function testARunPHPCannotSwitchForThrowsAndLeavesTheTaskReady(): void
    {
        $this->spinner('A', 0, 1);

        try {
            Ticks::once(function (): void {
                $this->exec->run();
            });
            self::fail('ran a task from a tick function');
        } catch (\FiberError) {
        }

        self::assertSame('Ready', $this->exec->findTask('A')?->state->name);
        $this->exec->run();
        self::assertSame(['A'], $this->log);
    }

    public function testAClockThatReachesACheckpointDoesNotRecurse(): void
    {
        $clock = new class implements Clock {
            public int $depth = 0;

            public int $deepest = 0;

            public function nanoseconds(): int
            {
                if (++$this->depth > 3) {
                    throw new \LogicException('recursed');
                }
                try {
                    $this->deepest = max($this->deepest, $this->depth);
                    Exec::checkpoint();

                    return 0;
                } finally {
                    --$this->depth;
                }
            }
        };
        $this->exec = new Exec($clock);
        foreach (['A', 'B'] as $name) {
            $this->exec->addTask(new Task($name), function () use ($name): void {
                Exec::checkpoint();
                $this->log[] = $name;
            });
        }

        $this->exec->run();

        self::assertSame(['A', 'B'], $this->log);
        self::assertSame(1, $clock->deepest);
    }

    /**
     * A node whose priority hook runs $onRead each time it is read, as an instrumented hook would.
     *
     * @param \Closure(): mixed $onRead
     */
    private static function hookedNode(\Closure $onRead): Node
    {
        return new class ($onRead) implements Node {
            public ?string $name = null;

            public int $priority {
                get {
                    ($this->onRead)();

                    return 0;
                }
            }

            /** @param \Closure(): mixed $onRead */
            public function __construct(private readonly \Closure $onRead) {}
        };
    }

    /** A task that checkpoints, logs and uses 1 ms of fake time, $turns times. */
    private function spinner(string $name, int $priority, int $turns): Task
    {
        return $this->exec->addTask(new Task($name, $priority), function () use ($name, $turns): void {
            for ($i = 0; $i < $turns; ++$i) {
                Exec::checkpoint();
                $this->log[] = $name;
                $this->clock->advance(self::MS);
            }
        });
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Exec;
use PHPExec\Interrupt;
use PHPExec\Interrupts;
use PHPExec\Task;
use PHPExec\Tests\Fixture\ShutsDownExec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Interrupts::class)]
#[CoversClass(Interrupt::class)]
final class InterruptsTest extends TestCase
{
    use ShutsDownExec;

    private Exec $exec;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->exec = new Exec();
    }

    public function testCauseRunsTheInterruptAtOnce(): void
    {
        $this->exec->interrupts->cause($this->logging('a', 0));

        self::assertSame(['a'], $this->log);
    }

    public function testInterruptsCausedDuringAHandlerRunAfterItHighestBandFirstFifoWithinABand(): void
    {
        $low = $this->logging('low', -32);
        $midFirst = $this->logging('mid first', 3);
        $midSecond = $this->logging('mid second', 12);
        $high = $this->logging('high', 32);
        $starter = new Interrupt('starter', 0, function () use ($low, $midFirst, $midSecond, $high): void {
            foreach ([$low, $midFirst, $midSecond, $high] as $interrupt) {
                $this->exec->interrupts->cause($interrupt);
            }
            $this->log[] = 'starter end';
        });

        $this->exec->interrupts->cause($starter);

        self::assertSame(['starter end', 'high', 'mid first', 'mid second', 'low'], $this->log);
    }

    public function testCausingAPendingInterruptAgainDoesNothing(): void
    {
        $twice = $this->logging('twice', 0);
        $this->exec->interrupts->cause(new Interrupt('starter', 0, function () use ($twice): void {
            $this->exec->interrupts->cause($twice);
            $this->exec->interrupts->cause($twice);
        }));

        self::assertSame(['twice'], $this->log);
    }

    public function testAnInterruptCanCauseItselfAgainFromItsHandler(): void
    {
        $runs = 0;
        $again = new Interrupt();
        $again->code = function () use (&$runs, $again): void {
            if (++$runs < 3) {
                $this->exec->interrupts->cause($again);
            }
        };

        $this->exec->interrupts->cause($again);

        self::assertSame(3, $runs);
    }

    public function testAHandlerAndTheInterruptsItCausesRunBeforeATaskItWakes(): void
    {
        $waiter = $this->exec->addTask(new Task('B', 5), function (): void {
            $this->exec->wait(1 << 20);
            $this->log[] = 'B woke';
        });
        $this->exec->run();
        $other = $this->logging('other int', 0);
        $wake = new Interrupt('wake', 0, function () use ($waiter, $other): void {
            $this->exec->signal($waiter, 1 << 20);
            $this->exec->interrupts->cause($other);
            $this->log[] = 'handler end';
        });
        $this->exec->addTask(new Task('A'), function () use ($wake): void {
            $this->exec->interrupts->cause($wake);
            $this->log[] = 'A after cause';
        });

        $this->exec->run();

        self::assertSame(['handler end', 'other int', 'B woke', 'A after cause'], $this->log);
    }

    public function testCausingAnInterruptLeftPendingByAFailedHandlerRunsIt(): void
    {
        $second = $this->logging('second', 0);
        try {
            $this->exec->interrupts->cause(new Interrupt('first', 0, function () use ($second): void {
                $this->exec->interrupts->cause($second);
                throw new \DomainException('handler failed');
            }));
            self::fail('exception was swallowed');
        } catch (\DomainException) {
        }

        $this->exec->interrupts->cause($second);

        self::assertSame(['second'], $this->log);
        self::assertFalse($second->pending);
    }

    public function testAnInterruptCausedByATaskThatWokeDuringADispatchStillRuns(): void
    {
        $second = $this->logging('I2', 0);
        $waiter = $this->exec->addTask(new Task('H', 10), function () use ($second): void {
            $this->exec->wait(1 << 20);
            $this->exec->interrupts->cause($second);
            $this->log[] = 'H after cause';
        });
        $this->exec->run();
        $first = new Interrupt('I1', 0, function () use ($waiter): void {
            $this->exec->signal($waiter, 1 << 20);
        });
        $this->exec->addTask(new Task('L'), function () use ($first): void {
            $this->exec->interrupts->cause($first);
        });

        $this->exec->run();

        self::assertSame(['I2', 'H after cause'], $this->log);
        self::assertFalse($second->pending);
    }

    public function testAHandlerCannotWaitAndLaterInterruptsStillRun(): void
    {
        $this->exec->addTask(new Task('T'), function (): void {
            try {
                $this->exec->interrupts->cause(new Interrupt('sleeper', 0, function (): void {
                    $this->exec->wait(1 << 20);
                }));
            } catch (\LogicException $e) {
                $this->log[] = $e->getMessage();
            }
            $this->exec->interrupts->cause($this->logging('later', 0));
        });

        $this->exec->run();

        self::assertSame(['A soft interrupt handler cannot Wait()', 'later'], $this->log);
    }

    public function testAHandlerCannotRemoveTheTaskItInterruptedAndQueuedInterruptsStillRun(): void
    {
        $this->exec->addTask(new Task('T'), function (): void {
            try {
                $this->exec->interrupts->cause(new Interrupt('remover', 0, function (): void {
                    $this->exec->interrupts->cause($this->logging('queued', 0));
                    $this->exec->remTask();
                }));
            } catch (\LogicException $e) {
                $this->log[] = $e->getMessage();
            }
            $this->exec->interrupts->cause($this->logging('later', 0));
            $this->log[] = 'T end';
        });

        $this->exec->run();

        self::assertSame(['A soft interrupt handler cannot RemTask() itself', 'queued', 'later', 'T end'], $this->log);
    }

    public function testAHandlerCannotRunTheScheduler(): void
    {
        $this->exec->addTask(new Task('T'), function (): void {
            $this->log[] = 'T';
        });

        try {
            $this->exec->interrupts->cause(new Interrupt('runner', 0, function (): void {
                $this->exec->run();
            }));
        } catch (\LogicException $e) {
            $this->log[] = $e->getMessage();
        }
        $this->exec->run();

        self::assertSame(['run() cannot be called from a soft interrupt handler', 'T'], $this->log);
    }

    public function testAHandlerCausedFromAnotherExecsTaskRunsUnderThatTasksForbidAndCannotWait(): void
    {
        $other = new Exec();
        $high = $this->exec->addTask(new Task('high', 10), function (): void {
            $this->exec->wait(1 << 20);
            $this->log[] = 'high';
        });
        $this->exec->addTask(new Task('T'), function () use ($other, $high): void {
            $other->interrupts->cause(new Interrupt('i', 0, function () use ($high): void {
                $this->exec->signal($high, 1 << 20);
                try {
                    $this->exec->wait(1 << 21);
                } catch (\LogicException $e) {
                    $this->log[] = $e->getMessage();
                }
                $this->log[] = 'handler end';
            }));
            $this->log[] = 'T end';
        });

        $this->exec->run();

        self::assertSame(['A soft interrupt handler cannot Wait()', 'handler end', 'high', 'T end'], $this->log);
    }

    #[TestWith([48])]
    #[TestWith([-33])]
    public function testSoftInterruptPriorityMustFitExecsQueues(int $priority): void
    {
        $this->expectException(\RangeException::class);
        $this->exec->interrupts->cause(new Interrupt(priority: $priority));
    }

    private function logging(string $name, int $priority): Interrupt
    {
        return new Interrupt($name, $priority, function () use ($name): void {
            $this->log[] = $name;
        });
    }
}

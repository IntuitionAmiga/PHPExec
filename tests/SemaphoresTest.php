<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Exec;
use PHPExec\Interrupt;
use PHPExec\MessageState;
use PHPExec\MsgPort;
use PHPExec\NodeList;
use PHPExec\PortAction;
use PHPExec\SemaphoreMessage;
use PHPExec\Semaphores;
use PHPExec\SignalSemaphore;
use PHPExec\Task;
use PHPExec\Tests\Fixture\RunsInTask;
use PHPExec\Tests\Fixture\ShutsDownExec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Semaphores::class)]
#[CoversClass(SignalSemaphore::class)]
#[CoversClass(SemaphoreMessage::class)]
final class SemaphoresTest extends TestCase
{
    use RunsInTask;
    use ShutsDownExec;

    private const int GO = 1 << 20;

    private Exec $exec;

    private Semaphores $sems;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->exec = new Exec();
        $this->sems = $this->exec->semaphores;
    }

    public function testObtainNestsForTheOwnerAndReleaseFreesAfterTheLastRelease(): void
    {
        $sem = new SignalSemaphore();

        $states = self::inTask($this->exec, function () use ($sem): array {
            $this->sems->obtainSemaphore($sem);
            $this->sems->obtainSemaphore($sem);
            $states = [[$sem->owner?->name, $sem->nestCount]];
            $this->sems->releaseSemaphore($sem);
            $states[] = [$sem->owner?->name, $sem->nestCount];
            $this->sems->releaseSemaphore($sem);
            $states[] = [$sem->owner?->name, $sem->nestCount];

            return $states;
        });

        self::assertSame([['t', 2], ['t', 1], [null, 0]], $states);
    }

    public function testExclusiveWaitersGetTheSemaphoreInArrivalOrder(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('A', $sem, shared: false);
        $this->holder('B', $sem, shared: false, hold: false);
        $this->holder('C', $sem, shared: false, hold: false);
        $this->exec->run();
        self::assertSame(['A has it'], $this->log);

        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertSame(['A has it', 'A releases', 'B has it', 'B releases', 'C has it', 'C releases'], $this->log);
    }

    public function testAttemptSemaphoreNeverBlocks(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('A', $sem, shared: false);
        $this->exec->run();

        $got = self::inTask($this->exec, fn(): array => [
            $this->sems->attemptSemaphore($sem),
            $this->sems->attemptSemaphore(new SignalSemaphore()),
        ]);

        self::assertSame([false, true], $got);
        self::assertSame($holder, $sem->owner);
    }

    public function testSharedHoldersCoexistAndHoldOffAnExclusiveLocker(): void
    {
        $sem = new SignalSemaphore();
        $first = $this->holder('R1', $sem, shared: true);
        $second = $this->holder('R2', $sem, shared: true);
        $this->holder('W', $sem, shared: false, hold: false);
        $this->exec->run();
        self::assertSame(['R1 has it', 'R2 has it'], $this->log);
        self::assertNull($sem->owner);
        self::assertSame(2, $sem->nestCount);

        $this->exec->signal($first, self::GO);
        $this->exec->run();
        self::assertSame(['R1 has it', 'R2 has it', 'R1 releases'], $this->log);

        $this->exec->signal($second, self::GO);
        $this->exec->run();
        self::assertSame(['R1 has it', 'R2 has it', 'R1 releases', 'R2 releases', 'W has it', 'W releases'], $this->log);
    }

    public function testReleaseOfAnExclusiveLockWakesEverySharedWaiterAndSkipsExclusiveOnes(): void
    {
        $sem = new SignalSemaphore();
        $writer = $this->holder('W1', $sem, shared: false);
        $this->holder('R1', $sem, shared: true);
        $this->holder('W2', $sem, shared: false, hold: false);
        $this->holder('R2', $sem, shared: true);
        $this->exec->run();

        $this->exec->signal($writer, self::GO);
        $this->exec->run();

        self::assertSame(['W1 has it', 'W1 releases', 'R1 has it', 'R2 has it'], $this->log);
        self::assertNull($sem->owner);
        self::assertSame(2, $sem->nestCount);
    }

    public function testASharedRequestIsGrantedWhileSharedHeldEvenWithAnExclusiveWaiterQueued(): void
    {
        $sem = new SignalSemaphore();
        $this->holder('R1', $sem, shared: true);
        $this->holder('W', $sem, shared: false, hold: false);
        $this->holder('R2', $sem, shared: true);

        $this->exec->run();

        self::assertSame(['R1 has it', 'R2 has it'], $this->log);
    }

    public function testTheExclusiveOwnerCanAlsoObtainShared(): void
    {
        $sem = new SignalSemaphore();

        $got = self::inTask($this->exec, function () use ($sem): array {
            $this->sems->obtainSemaphore($sem);
            $this->sems->obtainSemaphoreShared($sem);
            $attempt = $this->sems->attemptSemaphoreShared($sem);

            return [$attempt, $sem->owner?->name, $sem->nestCount];
        });

        self::assertSame([true, 't', 3], $got);
    }

    public function testAttemptSemaphoreSharedFailsOnlyAgainstAnotherExclusiveOwner(): void
    {
        $exclusive = new SignalSemaphore();
        $shared = new SignalSemaphore();
        $this->holder('W', $exclusive, shared: false);
        $this->holder('R', $shared, shared: true);
        $this->exec->run();

        $got = self::inTask($this->exec, fn(): array => [
            $this->sems->attemptSemaphoreShared($exclusive),
            $this->sems->attemptSemaphoreShared($shared),
        ]);

        self::assertSame([false, true], $got);
    }

    public function testReleasingMoreThanObtainedThrows(): void
    {
        $this->expectException(\LogicException::class);
        self::inTask($this->exec, fn() => $this->sems->releaseSemaphore(new SignalSemaphore()));
    }

    public function testReleasingAnotherTasksExclusiveLockThrows(): void
    {
        $sem = new SignalSemaphore();
        $this->holder('A', $sem, shared: false);
        $this->exec->run();

        $this->expectException(\LogicException::class);
        self::inTask($this->exec, fn() => $this->sems->releaseSemaphore($sem));
    }

    public function testFindSemaphoreFindsPublicSemaphoresInPriorityOrder(): void
    {
        $low = new SignalSemaphore('lock', 0);
        $high = new SignalSemaphore('lock', 5);
        $this->sems->addSemaphore($low);
        $this->sems->addSemaphore($high);

        self::assertSame($high, $this->sems->findSemaphore('lock'));
        $this->sems->remSemaphore($high);
        self::assertSame($low, $this->sems->findSemaphore('lock'));
        $this->sems->remSemaphore($low);
        self::assertNull($this->sems->findSemaphore('lock'));
    }

    public function testObtainSemaphoreListLocksEveryFreeOneAtOnceAndWaitsForTheBusyOnes(): void
    {
        [$free, $busy] = [new SignalSemaphore('free'), new SignalSemaphore('busy')];
        $holder = $this->holder('H', $busy, shared: false);
        /** @var NodeList<SignalSemaphore> $list */
        $list = new NodeList();
        $list->addTail($free);
        $list->addTail($busy);
        $this->exec->addTask(new Task('L'), function () use ($list, $free, $busy): void {
            $this->sems->obtainSemaphoreList($list);
            $this->log[] = 'L has both: ' . ($free->owner->name ?? '-') . ',' . ($busy->owner->name ?? '-');
            $this->sems->releaseSemaphoreList($list);
        });
        $this->exec->run();
        self::assertSame('L', $free->owner?->name);

        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertSame(['H has it', 'H releases', 'L has both: L,L'], $this->log);
        self::assertSame([0, 0], [$free->nestCount, $busy->nestCount]);
    }

    public function testProcureOfAFreeSemaphoreRepliesTheBidAtOnce(): void
    {
        $sem = new SignalSemaphore();
        $replyPort = new MsgPort(action: PortAction::Ignore);
        $bid = new SemaphoreMessage(replyPort: $replyPort);

        $owner = self::inTask($this->exec, function () use ($sem, $bid): ?string {
            $this->sems->procure($sem, $bid);

            return $sem->owner?->name;
        });

        self::assertSame('t', $owner);
        self::assertSame($sem, $bid->semaphore);
        self::assertSame(MessageState::Replied, $bid->state);
        self::assertSame($bid, $this->exec->ports->getMsg($replyPort));
    }

    public function testAQueuedBidIsRepliedWhenTheSemaphoreIsReleased(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('H', $sem, shared: false);
        $bid = new SemaphoreMessage(replyPort: new MsgPort(action: PortAction::Ignore));
        $this->exec->addTask(new Task('bidder'), function () use ($sem, $bid): void {
            $this->sems->procure($sem, $bid);
            $this->exec->wait(1 << 21);
        });
        $this->exec->run();
        self::assertNull($bid->semaphore);
        self::assertSame(MessageState::Unused, $bid->state);

        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertSame('bidder', $sem->owner?->name);
        self::assertSame($sem, $bid->semaphore);
        self::assertSame(MessageState::Replied, $bid->state);
    }

    public function testVacateWithdrawsAQueuedBidAndRepliesItWithoutASemaphore(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('H', $sem, shared: false);
        $bid = new SemaphoreMessage(replyPort: new MsgPort(action: PortAction::Ignore));
        self::inTask($this->exec, function () use ($sem, $bid): void {
            $this->sems->procure($sem, $bid);
            $this->sems->vacate($sem, $bid);
        });
        self::assertNull($bid->semaphore);
        self::assertSame(MessageState::Replied, $bid->state);

        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertNull($sem->owner);
        self::assertSame(0, $sem->nestCount);
    }

    public function testVacateOfAGrantedBidReleasesTheSemaphore(): void
    {
        $sem = new SignalSemaphore();
        $bid = new SemaphoreMessage(replyPort: new MsgPort(action: PortAction::Ignore));

        self::inTask($this->exec, function () use ($sem, $bid): void {
            $this->sems->procure($sem, $bid);
            $this->sems->vacate($sem, $bid);
        });

        self::assertNull($bid->semaphore);
        self::assertNull($sem->owner);
        self::assertSame(0, $sem->nestCount);
    }

    public function testProcureWithABidStillOnAPortThrowsWithoutTakingTheLock(): void
    {
        $sem = new SignalSemaphore();
        $bid = new SemaphoreMessage(replyPort: new MsgPort(action: PortAction::Ignore));
        $this->exec->ports->putMsg(new MsgPort(action: PortAction::Ignore), $bid);

        try {
            self::inTask($this->exec, fn() => $this->sems->procure($sem, $bid));
            self::fail('procure accepted a queued bid');
        } catch (\LogicException) {
        }

        self::assertSame([null, 0], [$sem->owner, $sem->nestCount]);
    }

    public function testAFailingBidReplyDoesNotStopTheOtherWaitersBeingWoken(): void
    {
        $sem = new SignalSemaphore();
        $writer = $this->holder('W', $sem, shared: false);
        $failing = new MsgPort(action: PortAction::SoftInt, softInt: new Interrupt(code: static function (): void {
            throw new \DomainException('reply failed');
        }));
        $bid = new SemaphoreMessage(replyPort: $failing, shared: true);
        $this->exec->addTask(new Task('bidder'), function () use ($sem, $bid): void {
            $this->sems->procure($sem, $bid);
            $this->exec->wait(1 << 21);
        });
        $this->holder('R', $sem, shared: true);
        $this->exec->run();

        $this->exec->signal($writer, self::GO);
        try {
            $this->exec->run();
            self::fail('reply failure was swallowed');
        } catch (\DomainException) {
        }
        $this->exec->run();

        self::assertSame(['W has it', 'W releases', 'R has it'], $this->log);
        self::assertSame($sem, $bid->semaphore);
        self::assertSame(2, $sem->nestCount);
    }

    public function testVacateOfABidThatNeverHadTheSemaphoreThrows(): void
    {
        $sem = new SignalSemaphore();

        try {
            self::inTask($this->exec, function () use ($sem): void {
                $this->sems->obtainSemaphore($sem);
                $this->sems->vacate($sem, new SemaphoreMessage());
            });
            self::fail('vacate accepted a stranger bid');
        } catch (\LogicException) {
        }

        self::assertSame(1, $sem->nestCount);
    }

    public function testAFailedVacateOfAGrantedBidLeavesTheBidHoldingTheLock(): void
    {
        $sem = new SignalSemaphore();
        $bid = new SemaphoreMessage(replyPort: new MsgPort(action: PortAction::Ignore));
        $owner = $this->exec->addTask(new Task('A'), function () use ($sem, $bid): void {
            $this->sems->procure($sem, $bid);
            $this->exec->wait(self::GO);
            $this->sems->vacate($sem, $bid);
        });
        $this->exec->run();
        $this->exec->ports->getMsg($bid->replyPort ?? self::fail('no port'));

        try {
            self::inTask($this->exec, fn() => $this->sems->vacate($sem, $bid));
            self::fail('another task vacated the bid');
        } catch (\LogicException) {
        }
        self::assertSame($sem, $bid->semaphore);
        $this->exec->signal($owner, self::GO);
        $this->exec->run();

        self::assertSame([null, 0], [$sem->owner, $sem->nestCount]);
    }

    public function testATaskExceptionDuringABlockingObtainLeaksNoLock(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('H', $sem, shared: false);
        $this->exec->run();
        $this->exec->addTask(new Task('t'), function () use ($sem): void {
            $self = $this->exec->running();
            $this->exec->setExcept(1 << 25, 1 << 25);
            $this->exec->signal($self, 1 << 25);
            $self->exceptCode = static function (): int {
                throw new \DomainException('exception handler failed');
            };
            $this->sems->obtainSemaphore($sem);
        });
        $this->exec->run();

        $this->exec->signal($holder, self::GO);
        try {
            $this->exec->run();
            self::fail('exception was swallowed');
        } catch (\DomainException) {
        }

        self::assertSame([null, 0], [$sem->owner, $sem->nestCount]);
    }

    public function testProcureOfABidThatIsAlreadyQueuedOrHoldingThrows(): void
    {
        $busy = new SignalSemaphore();
        $this->holder('H', $busy, shared: false);
        $this->exec->run();
        $queued = new SemaphoreMessage(replyPort: new MsgPort(action: PortAction::Ignore));
        $holding = new SemaphoreMessage(replyPort: new MsgPort(action: PortAction::Ignore));
        $free = new SignalSemaphore();

        $errors = self::inTask($this->exec, function () use ($busy, $free, $queued, $holding): int {
            $errors = 0;
            $this->sems->procure($busy, $queued);
            $this->sems->procure($free, $holding);
            $this->exec->ports->getMsg($holding->replyPort ?? self::fail('no port'));
            foreach ([[$busy, $queued], [$free, $queued], [$free, $holding]] as [$semaphore, $bid]) {
                try {
                    $this->sems->procure($semaphore, $bid);
                } catch (\LogicException) {
                    ++$errors;
                }
            }

            return $errors;
        });

        self::assertSame(3, $errors);
        self::assertSame(1, $free->nestCount);
    }

    public function testABidFromARemovedTaskIsWithdrawnInsteadOfGranted(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('H', $sem, shared: false);
        $bid = new SemaphoreMessage(replyPort: new MsgPort(action: PortAction::Ignore));
        $bidder = $this->exec->addTask(new Task('B'), function () use ($sem, $bid): void {
            $this->sems->procure($sem, $bid);
            $this->exec->wait(self::GO);
        });
        $this->exec->run();

        $this->exec->remTask($bidder);
        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertSame([null, 0], [$sem->owner, $sem->nestCount]);
        self::assertNull($bid->semaphore);
        self::assertSame(MessageState::Replied, $bid->state);
    }

    public function testAnUnwindingListObtainReleasesEveryLockEvenIfOneReleaseFails(): void
    {
        [$first, $second, $busy] = [new SignalSemaphore('first'), new SignalSemaphore('second'), new SignalSemaphore('busy')];
        $this->holder('H', $busy, shared: false);
        /** @var NodeList<SignalSemaphore> $list */
        $list = new NodeList();
        foreach ([$first, $second, $busy] as $semaphore) {
            $list->addTail($semaphore);
        }
        $locker = $this->exec->addTask(new Task('L'), function () use ($list): void {
            $this->sems->obtainSemaphoreList($list);
        });
        $this->bidder('B', $first, $this->failingReplyPort());
        $this->exec->run();

        try {
            $this->exec->remTask($locker);
            self::fail('reply failure was swallowed');
        } catch (\DomainException) {
        }

        self::assertSame([null, 0], [$second->owner, $second->nestCount]);
        self::assertSame('B', $first->owner?->name);
    }

    public function testABidLeftByAnEarlierRunOfATaskIsNotGrantedToItsNextRun(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('H', $sem, shared: false);
        [$bidder, $bid] = $this->bidder('B', $sem, new MsgPort(action: PortAction::Ignore));
        $this->exec->run();

        $this->exec->remTask($bidder);
        $this->exec->addTask($bidder, function (): void {
            $this->exec->wait(1 << 21);
        });
        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertSame([null, 0], [$sem->owner, $sem->nestCount]);
        self::assertNull($bid->semaphore);
    }

    public function testVacateClearsTheBidBeforeTheNextHolderIsNotified(): void
    {
        $sem = new SignalSemaphore();
        $mine = new SemaphoreMessage(replyPort: new MsgPort(action: PortAction::Ignore));
        $owner = $this->exec->addTask(new Task('A'), function () use ($sem, $mine): void {
            $this->sems->procure($sem, $mine);
            $this->exec->wait(self::GO);
            $this->sems->vacate($sem, $mine);
        });
        $this->exec->run();
        $this->exec->ports->getMsg($mine->replyPort ?? self::fail('no port'));
        $this->bidder('B', $sem, $this->failingReplyPort());
        $this->exec->run();

        $this->exec->signal($owner, self::GO);
        try {
            $this->exec->run();
            self::fail('reply failure was swallowed');
        } catch (\DomainException) {
        }

        self::assertNull($mine->semaphore);
        self::assertSame('B', $sem->owner?->name);
    }

    public function testAReleaseRefusedToANonOwnerLeavesAbandonedBidsForTheRealRelease(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('H', $sem, shared: false);
        [$bidder, $bid] = $this->bidder('B', $sem, new MsgPort(action: PortAction::Ignore));
        $this->exec->run();
        $this->exec->remTask($bidder);

        try {
            self::inTask($this->exec, fn() => $this->sems->releaseSemaphore($sem));
            self::fail('a non-owner released the lock');
        } catch (\LogicException) {
        }
        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertSame(MessageState::Replied, $bid->state);
        self::assertNull($bid->semaphore);
        self::assertNull($bid->pendingOn);
    }

    public function testASharedBidIsGrantedAlongsideSharedHolders(): void
    {
        $sem = new SignalSemaphore();
        $this->holder('R', $sem, shared: true);
        $this->exec->run();
        $bid = new SemaphoreMessage(replyPort: new MsgPort(action: PortAction::Ignore), shared: true);

        self::inTask($this->exec, fn() => $this->sems->procure($sem, $bid));

        self::assertSame($sem, $bid->semaphore);
        self::assertSame(2, $sem->nestCount);
    }

    public function testATaskRemovedWhileWaitingForASemaphoreGivesUpItsPlace(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('A', $sem, shared: false);
        $waiter = $this->holder('B', $sem, shared: false, hold: false);
        $this->exec->run();

        $this->exec->remTask($waiter);
        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertNull($sem->owner);
        self::assertSame(0, $sem->nestCount);
        self::assertSame(['A has it', 'A releases'], $this->log);
    }

    public function testATaskRemovedInsideObtainSemaphoreListReleasesWhatTheCallHadLocked(): void
    {
        [$free, $busy] = [new SignalSemaphore('free'), new SignalSemaphore('busy')];
        $holder = $this->holder('H', $busy, shared: false);
        /** @var NodeList<SignalSemaphore> $list */
        $list = new NodeList();
        $list->addTail($free);
        $list->addTail($busy);
        $locker = $this->exec->addTask(new Task('L'), function () use ($list): void {
            $this->sems->obtainSemaphoreList($list);
        });
        $this->exec->run();

        $this->exec->remTask($locker);
        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertSame([null, 0], [$free->owner, $free->nestCount]);
        self::assertSame([null, 0], [$busy->owner, $busy->nestCount]);
    }

    public function testAFiberThatUnwindsAfterARemovedTasksPlaceWasDroppedCleansUpQuietly(): void
    {
        $sem = new SignalSemaphore();
        $kept = null;
        $holder = $this->exec->addTask(new Task('H', 1), function () use ($sem): void {
            $this->sems->obtainSemaphore($sem);
            $this->exec->wait(self::GO);
            $this->sems->releaseSemaphore($sem);
        });
        $blocked = $this->exec->addTask(new Task('M'), function () use ($sem, &$kept): void {
            $kept = \Fiber::getCurrent();
            $this->sems->obtainSemaphore($sem);
        });
        $this->exec->run();
        try {
            $this->exec->remTask($blocked); // $kept outlives the task, so its fiber doesn't unwind yet
            self::fail('removed a task whose fiber is held elsewhere without a word');
        } catch (\LogicException) {
        }
        $this->exec->signal($holder, self::GO);
        $this->exec->run(); // the release drops M's place as abandoned

        $kept = null; // M's fiber unwinds through obtainSemaphore() only now

        self::assertNull($sem->owner);
        self::assertSame(0, $sem->nestCount);
    }

    public function testDroppingAnExecUnwindsItsSuspendedTasksAsThemselves(): void
    {
        [$free, $busy] = [new SignalSemaphore('free'), new SignalSemaphore('busy')];
        $exec = new Exec();
        $exec->addTask(new Task('H'), static function () use ($exec, $busy): void {
            $exec->semaphores->obtainSemaphore($busy);
            $exec->wait(1 << 20);
        });
        /** @var NodeList<SignalSemaphore> $list */
        $list = new NodeList();
        $list->addTail($free);
        $list->addTail($busy);
        $exec->addTask(new Task('L'), static function () use ($exec, $list): void {
            $exec->semaphores->obtainSemaphoreList($list);
        });
        $exec->run();
        self::assertSame('L', $free->owner?->name);

        unset($exec);
        gc_collect_cycles();

        self::assertNull($free->owner);
        self::assertSame(0, $free->nestCount);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAGrantThatArrivesWithAnExceptionWhoseHandlerUsesSemaphoresIsNotLost(bool $busy): void
    {
        $wanted = new SignalSemaphore();
        $other = new SignalSemaphore();
        /** @var NodeList<SignalSemaphore> $list */
        $list = new NodeList();
        $list->addTail($other);
        $this->exec->addTask(new Task('B'), function () use ($wanted): void {
            $this->sems->obtainSemaphore($wanted);
            $this->exec->wait(self::GO);
            $this->exec->signal($this->exec->findTask('A') ?? self::fail('no A'), 1 << 21);
            $this->sems->releaseSemaphore($wanted);
            $this->log[] = 'B end';
        });
        $holder = $busy ? $this->holder('C', $other, false) : null;
        $this->exec->addTask(new Task('A'), function () use ($wanted, $list): void {
            $this->exec->running()->exceptCode = function (int $signals) use ($list): int {
                $this->sems->obtainSemaphoreList($list);
                $this->sems->releaseSemaphoreList($list);
                $this->log[] = 'handler';

                return 0;
            };
            $this->exec->setExcept(1 << 21, 1 << 21);
            $this->sems->obtainSemaphore($wanted);
            $this->log[] = 'A got it';
            $this->sems->releaseSemaphore($wanted);
        });
        $this->exec->run();

        $this->exec->signal($this->exec->findTask('B') ?? self::fail('no B'), self::GO);
        $this->exec->run();
        if ($holder !== null) {
            $this->exec->signal($holder, self::GO);
            $this->exec->run();
        }

        $expected = $busy ? ['C has it', 'B end', 'C releases', 'handler', 'A got it'] : ['B end', 'handler', 'A got it'];
        self::assertSame($expected, $this->log);
    }

    public function testABlockingObtainLeavesSigfSingleClear(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('H', $sem, false);
        $this->exec->addTask(new Task('W'), function () use ($sem): void {
            $this->sems->obtainSemaphore($sem);
            $this->log[] = 'SIGF_SINGLE ' . ($this->exec->running()->sigRecvd & 1 << 4);
            $this->sems->releaseSemaphore($sem);
        });
        $this->exec->run();

        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertSame(['H has it', 'H releases', 'SIGF_SINGLE 0'], $this->log);
    }

    public function testAGrantThatArrivesWhileAnExceptionHandlerWaitsForAnotherSemaphoreIsNotLost(): void
    {
        $wanted = new SignalSemaphore();
        $other = new SignalSemaphore();
        $this->exec->addTask(new Task('B'), function () use ($wanted): void {
            $this->sems->obtainSemaphore($wanted);
            $this->exec->wait(self::GO);
            $this->exec->signal($this->exec->findTask('A') ?? self::fail('no A'), 1 << 21);
            $this->exec->wait(self::GO);
            $this->sems->releaseSemaphore($wanted);
            $this->log[] = 'B end';
        });
        $holder = $this->holder('C', $other, false);
        $this->exec->addTask(new Task('A'), function () use ($wanted, $other): void {
            $this->exec->running()->exceptCode = function (int $signals) use ($other): int {
                $this->sems->obtainSemaphore($other);
                $this->sems->releaseSemaphore($other);
                $this->log[] = 'handler';

                return 0;
            };
            $this->exec->setExcept(1 << 21, 1 << 21);
            $this->sems->obtainSemaphore($wanted);
            $this->log[] = 'A got it';
            $this->sems->releaseSemaphore($wanted);
        });
        $this->exec->run();
        $releaser = $this->exec->findTask('B') ?? self::fail('no B');

        foreach ([$releaser, $releaser, $holder] as $task) {
            $this->exec->signal($task, self::GO);
            $this->exec->run();
        }

        self::assertSame(['C has it', 'B end', 'C releases', 'handler', 'A got it'], $this->log);
    }

    /**
     * A task that procures $sem with a bid replying to $replyPort, then stays alive.
     *
     * @return array{Task, SemaphoreMessage}
     */
    private function bidder(string $name, SignalSemaphore $sem, MsgPort $replyPort): array
    {
        $bid = new SemaphoreMessage(replyPort: $replyPort);
        $task = $this->exec->addTask(new Task($name), function () use ($sem, $bid): void {
            $this->sems->procure($sem, $bid);
            $this->exec->wait(1 << 21);
        });

        return [$task, $bid];
    }

    /** A reply port whose soft interrupt throws, so replying to it fails. */
    private function failingReplyPort(): MsgPort
    {
        return new MsgPort(action: PortAction::SoftInt, softInt: new Interrupt(code: static function (): void {
            throw new \DomainException('reply failed');
        }));
    }

    /**
     * A task that obtains $sem, logs, and (if $hold) keeps it until signalled with GO.
     */
    public function testAnExceptionHandlerCanObtainTheSemaphoreItsTaskIsBlockedOn(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('H', $sem, false);
        $task = $this->exec->addTask(new Task('A'), function () use ($sem): void {
            $this->exec->running()->exceptCode = function () use ($sem): int {
                $this->sems->obtainSemaphore($sem);
                $this->log[] = 'handler has it';
                $this->sems->releaseSemaphore($sem);

                return 0;
            };
            $this->exec->setExcept(1 << 21, 1 << 21);
            $this->sems->obtainSemaphore($sem);
            $this->log[] = 'A has it';
            $this->sems->releaseSemaphore($sem);
        });
        $this->exec->run();
        $this->exec->signal($task, 1 << 21);
        $this->exec->run();

        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertSame(['H has it', 'H releases', 'handler has it', 'A has it'], $this->log);
        self::assertSame(0, $sem->nestCount);
    }

    public function testASemaphoreInUseByAnotherExecIsRefusedBeforeAnythingChanges(): void
    {
        $sem = new SignalSemaphore();
        $holder = $this->holder('H', $sem, true);
        $this->exec->run();
        $other = new Exec();
        try {
            $got = self::inTask($other, static function () use ($other, $sem): string {
                try {
                    $other->semaphores->obtainSemaphore($sem);

                    return 'obtained';
                } catch (\LogicException $e) {
                    return $e->getMessage();
                }
            });
        } finally {
            $other->shutdown();
        }
        $this->exec->signal($holder, self::GO);
        $this->exec->run();

        self::assertSame('Semaphore belongs to another Exec', $got);
        self::assertSame(['H has it', 'H releases'], $this->log);
        self::assertSame(0, $sem->nestCount);
    }

    public function testAProcureWhoseReplyPortSignalsAnotherExecsTaskIsRefusedBeforeAnythingChanges(): void
    {
        $sem = new SignalSemaphore();
        $other = new Exec();
        try {
            $port = new MsgPort(sigTask: $other->addTask(new Task('F'), static function (): void {}), sigBit: 23);
            $bid = new SemaphoreMessage(replyPort: $port);
            $got = self::inTask($this->exec, function () use ($sem, $bid): string {
                try {
                    $this->sems->procure($sem, $bid);

                    return 'procured';
                } catch (\LogicException $e) {
                    return $e->getMessage();
                }
            });
        } finally {
            $other->shutdown();
        }

        self::assertSame('Task belongs to another Exec', $got);
        self::assertSame(0, $sem->nestCount);
        self::assertNull($bid->semaphore);
        self::assertNull($port->first());
    }

    private function holder(string $name, SignalSemaphore $sem, bool $shared, bool $hold = true): Task
    {
        return $this->exec->addTask(new Task($name), function () use ($name, $sem, $shared, $hold): void {
            $shared ? $this->sems->obtainSemaphoreShared($sem) : $this->sems->obtainSemaphore($sem);
            $this->log[] = "{$name} has it";
            if ($hold) {
                $this->exec->wait(self::GO);
            }
            $this->log[] = "{$name} releases";
            $this->sems->releaseSemaphore($sem);
        });
    }
}

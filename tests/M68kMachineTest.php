<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Clock;
use PHPExec\Exec;
use PHPExec\Interrupt;
use PHPExec\M68k\GuestAbsoluteAllocation;
use PHPExec\M68k\GuestAllocation;
use PHPExec\M68k\GuestAllocationSearch;
use PHPExec\M68k\GuestDeallocation;
use PHPExec\M68k\GuestExec;
use PHPExec\M68k\GuestLists;
use PHPExec\M68k\GuestInterrupts;
use PHPExec\M68k\GuestInterruptVectors;
use PHPExec\M68k\GuestDebugger;
use PHPExec\M68k\GuestLibraryLayout;
use PHPExec\M68k\GuestAllocations;
use PHPExec\M68k\GuestColdCapture;
use PHPExec\M68k\GuestMessage;
use PHPExec\M68k\GuestMemoryHandlers;
use PHPExec\M68k\GuestMemoryAvailability;
use PHPExec\M68k\GuestMemoryCopy;
use PHPExec\M68k\GuestMemoryClear;
use PHPExec\M68k\GuestMemoryLookup;
use PHPExec\M68k\GuestModules;
use PHPExec\M68k\GuestNameSearch;
use PHPExec\M68k\GuestPorts;
use PHPExec\M68k\GuestPools;
use PHPExec\M68k\GuestRawFormat;
use PHPExec\M68k\GuestRequestPortCode;
use PHPExec\M68k\GuestReset;
use PHPExec\M68k\GuestSchedule;
use PHPExec\M68k\GuestDispatch;
use PHPExec\M68k\GuestExceptionReturn;
use PHPExec\M68k\GuestSemaphores;
use PHPExec\M68k\GuestSemaphoreMessage;
use PHPExec\M68k\GuestSemaphoreBidVectors;
use PHPExec\M68k\GuestTasks;
use PHPExec\M68k\HunkLoader;
use PHPExec\M68k\Interpreter;
use PHPExec\M68k\InterpreterAccess;
use PHPExec\M68k\InterpreterBus;
use PHPExec\M68k\Machine;
use PHPExec\M68k\Memory;
use PHPExec\M68k\SerialPort;
use PHPExec\Message;
use PHPExec\MessageState;
use PHPExec\MsgPort;
use PHPExec\NodeList;
use PHPExec\PortAction;
use PHPExec\SemaphoreMessage;
use PHPExec\Semaphores;
use PHPExec\SemaphoreWaiter;
use PHPExec\SignalSemaphore;
use PHPExec\Task;
use PHPExec\TaskState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(Machine::class)]
#[CoversClass(GuestExec::class)]
#[CoversClass(GuestLibraryLayout::class)]
#[CoversClass(GuestAbsoluteAllocation::class)]
#[CoversClass(GuestAllocation::class)]
#[CoversClass(GuestAllocationSearch::class)]
#[CoversClass(GuestDeallocation::class)]
#[CoversClass(GuestInterrupts::class)]
#[CoversClass(GuestInterruptVectors::class)]
#[CoversClass(GuestSchedule::class)]
#[CoversClass(GuestDispatch::class)]
#[CoversClass(GuestExceptionReturn::class)]
#[CoversClass(GuestDebugger::class)]
#[CoversClass(GuestAllocations::class)]
#[CoversClass(GuestColdCapture::class)]
#[CoversClass(GuestMessage::class)]
#[CoversClass(GuestMemoryHandlers::class)]
#[CoversClass(GuestMemoryAvailability::class)]
#[CoversClass(GuestMemoryCopy::class)]
#[CoversClass(GuestMemoryClear::class)]
#[CoversClass(GuestMemoryLookup::class)]
#[CoversClass(GuestModules::class)]
#[CoversClass(GuestNameSearch::class)]
#[CoversClass(GuestPorts::class)]
#[CoversClass(GuestPools::class)]
#[CoversClass(GuestRawFormat::class)]
#[CoversClass(GuestRequestPortCode::class)]
#[CoversClass(GuestReset::class)]
#[CoversClass(GuestSemaphores::class)]
#[CoversClass(GuestSemaphoreMessage::class)]
#[CoversClass(GuestSemaphoreBidVectors::class)]
#[CoversClass(GuestTasks::class)]
#[CoversClass(HunkLoader::class)]
#[CoversClass(Interpreter::class)]
#[CoversClass(InterpreterAccess::class)]
#[CoversClass(InterpreterBus::class)]
#[CoversClass(Memory::class)]
#[CoversClass(SerialPort::class)]
#[Group('m68k')]
#[UsesNamespace('PHPExec')]
// Give independent interpreter fixtures separate PHP heaps for their generated opcode handlers.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class M68kMachineTest extends TestCase
{
    // Two CODE-to-DATA relocations and a BSS segment. Calls CreateMsgPort, FindPort,
    // PutMsg, WaitPort, GetMsg and DeleteMsgPort. Returns 0 on receiving PONG.
    private const string PORT_PROGRAM
        = '000003f3000000000000000300000000000000020000001a000000090000'
        . '0001000003e90000001a2c7800044eaefd664a806758264043f900000000'
        . '4eaefe7a4a80673c204045f90000000a254b000e224a4eaefe92204b4eae'
        . 'fe80b08a6618204b4eaefe8cb08a66120caa504f4e47001466087400600a'
        . '74036006740460027402204b4eaefd6020024e7570014e75000003f70002'
        . '00010010002000000000000003f2000003ea000000097068702e6563686f'
        . '0000000000000000000000000000000000000000001850494e4700000000'
        . '03f2000003eb00000001000003f2';

    // Checks the type and payload immediately after Wait(), then edits the reply
    // through the WaitPort() pointer and checks that GetMsg() preserves that edit.
    private const string REPLY_VISIBILITY_PROGRAM
        = '000003f3000000000000000200000000000000010000001e000000090000'
        . '03e90000001e2c7800044eaefd66264043f9000000004eaefe7a204045f9'
        . '0000000a254b000e224a4eaefe927200122b000f7001e3a84eaefec20c2a'
        . '00070008662c0caa504f4e4700146622204b4eaefe802240137c004c0014'
        . '204b4eaefe8c0caa4c4f4e47001466087400600670054e757406204b4eae'
        . 'fd6020024e75000003f700020001000c001800000000000003f2000003ea'
        . '000000097068702e6563686f000000000000000000000000000000000000'
        . '0000001850494e470000000003f2';

    #[TestWith([self::PORT_PROGRAM], 'WaitPort round trip')]
    #[TestWith([self::REPLY_VISIBILITY_PROGRAM], 'reply visible after Wait and editable after WaitPort')]
    public function testRelocatedGuestExchangesAMessageWithANativeTask(string $program): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $service = new MsgPort('php.echo', action: PortAction::Ignore);
            $exec->ports->addPort($service);

            $guest = $machine->startHunk(pack('H*', $program), '68k', priority: 5);
            $exec->addTask(new Task('server'), static function () use ($exec, $service, $guest): void {
                self::assertSame(TaskState::Waiting, $guest->state);
                $message = $exec->ports->getMsg($service);
                self::assertInstanceOf(GuestMessage::class, $message);
                self::assertSame('PING', $message->payload);
                $message->payload = 'PONG';
                $exec->ports->replyMsg($message);
            });

            $exec->run();

            self::assertSame(TaskState::Removed, $guest->state);
            self::assertSame(0, $machine->exitCode($guest));
            self::assertNull($exec->ports->getMsg($service));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWithoutExecCallsYieldsAtInstructionBatchBoundary(): void
    {
        $clock = new class implements Clock {
            private int $now = 0;

            public function nanoseconds(): int
            {
                return $this->now++;
            }
        };
        $exec = new Exec($clock, quantum: 1);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // MOVEQ #41,D0 / ADDQ.L #1,D0 / RTS / NOP.
            $binary = pack('N*', 1011, 0, 1, 0, 0, 2, 1001, 2, 0x70295280, 0x4E754E71, 1010);
            $guest = $machine->startHunk($binary, '68k');
            $exec->addTask(new Task('peer'), static function () use ($guest, $machine): void {
                self::assertSame(TaskState::Ready, $guest->state);
                self::assertNull($machine->exitCode($guest));
            });

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testRemovingWaitingGuestDetachesReplyPortFromMessageHeldByNativeTask(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $service = new MsgPort('php.echo', action: PortAction::Ignore);
            $exec->ports->addPort($service);
            $guest = $machine->startHunk(pack('H*', self::PORT_PROGRAM), '68k', priority: 5);
            $exec->addTask(new Task('server'), static function () use ($exec, $service, $guest): void {
                $message = $exec->ports->getMsg($service);
                self::assertInstanceOf(GuestMessage::class, $message);
                self::assertNotNull($message->replyPort);

                $exec->remTask($guest);
                $exec->ports->replyMsg($message);

                self::assertNull($message->replyPort);
                self::assertNull($message->queuedOn);
            });

            $exec->run();

            self::assertNull($machine->exitCode($guest));
            self::assertSame(TaskState::Removed, $guest->state);
        } finally {
            $exec->shutdown();
        }
    }

    public function testTwoGuestsExchangeAMessageThroughAPublicGuestPort(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The server publishes a port, checks the guest list before and after GetMsg(),
            // edits the shared message, replies, then removes and deletes its port.
            $serverImage = pack(
                'H*',
                '000003f3000000000000000100000000000000000000001d000003e90000'
                . '001d2c7800044eaefd664a80675a264045fa005a274a000a224b4eaefe9e'
                . '204b4eaefe802440b0ab0014663c204b4eaefe8cb08a663241eb0018b1eb'
                . '001466280caa50494e470014661e257c504f4e470014224a4eaefe86224b'
                . '4eaefe98204b4eaefd6070004e7570014e757068702e6563686f00000000'
                . '03f2',
            );
            $server = $machine->startHunk($serverImage, 'guest server', priority: 5);
            $exec->run();
            self::assertSame(TaskState::Waiting, $server->state);
            self::assertNotNull($exec->ports->findPort('php.echo'));

            $client = $machine->startHunk(pack('H*', self::PORT_PROGRAM), 'guest client');
            $exec->run();

            self::assertSame(0, $machine->exitCode($server));
            self::assertSame(0, $machine->exitCode($client));
            self::assertNull($exec->ports->findPort('php.echo'));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $maskMode */
    #[TestWith([0, 2])]
    #[TestWith([1, 2])]
    #[TestWith([2, 1])]
    public function testGuestInterruptMasksDeferNativePortSoftwareInterrupts(int $maskMode, int $observedStage): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $port = new MsgPort('native.irq', action: PortAction::SoftInt);
            $stages = [];
            $port->softInt = new Interrupt('native port notification', 0, static function () use ($exec, $port, &$stages): void {
                $message = $exec->ports->getMsg($port);
                self::assertInstanceOf(GuestMessage::class, $message);
                $stages[] = ord($message->payload);
                $message->payload = "\x03";
            });
            $exec->ports->addPort($port);
            // Modes 0 and 1 use nested Disable and SetSR. Mode 2 sends with
            // interrupts enabled and sees the PHP handler before PutMsg returns.
            $code = pack(
                'H*',
                '2c7800041e3a00d243fa00ac4eaefe7a4a806700009e284047fa00a8'
                . '377c00150012177c000100140c070002671a4a07660a4eaeff884eae'
                . 'ff88600c203c0000070022004eaeff70204c224b4eaefe920c070002'
                . '67360c2b00010014663a4a0766184eaeff820c2b000100146606177c'
                . '000200144eaeff826012177c000200147000223c000007004eaeff70'
                . '0c2b00030014661e702a4e754a07660a4eaeff824eaeff82600c7000'
                . '223c000007004eaeff7070ff4e756e61746976652e697271',
            ) . str_repeat("\0", 24) . chr($maskMode);
            $guest = $machine->startHunk(self::codeHunk($code), 'guest mask defers native interrupt');
            $exec->run();

            self::assertSame([$observedStage], $stages);
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /**
     * @param 0|1|2|3 $mode
     * @param non-empty-list<int> $expectedStages
     */
    #[TestWith([0, 32, -32, [2]])]
    #[TestWith([1, -32, 32, [3]])]
    #[TestWith([1, 0, 15, [2]])]
    #[TestWith([0, 15, 0, [3]])]
    #[TestWith([3, -32, 32, [3]])]
    #[TestWith([2, 0, 0, [3]])]
    #[TestWith([0, 32, 0, [2, 5], -32])]
    #[TestWith([0, 32, -32, [2, 4], 0])]
    public function testPhpAndGuestSoftwareInterruptsUseSharedPriorityAndFifoOrder(
        int $mode,
        int $nativePriority,
        int $guestPriority,
        array $expectedStages,
        ?int $followUpPriority = null,
    ): void {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $port = new MsgPort('native.irq', action: PortAction::SoftInt);
            $stages = [];
            $port->softInt = new Interrupt('native handler', $nativePriority, static function () use ($exec, $port, $mode, $followUpPriority, &$stages): void {
                $message = $exec->ports->getMsg($port);
                self::assertInstanceOf(GuestMessage::class, $message);
                $stages[] = ord($message->payload);
                $message->payload = "\x04";
                if ($followUpPriority !== null) {
                    $exec->interrupts->cause(new Interrupt('follow-up', $followUpPriority, static function () use ($message, &$stages): void {
                        $stages[] = ord($message->payload);
                    }));
                }
                if ($mode >= 2) {
                    $waiter = $exec->findTask('mixed software interrupt order');
                    self::assertInstanceOf(Task::class, $waiter);
                    $exec->signal($waiter, 1);
                }
            });
            $exec->ports->addPort($port);
            // Bit zero queues the PHP handler first. Bit one opens interrupt
            // delivery by blocking in Wait. The 68k handler increments the payload.
            $code = pack(
                'H*',
                '2c7800041e3a00b043fa00744eaefe7a4a806762284047fa00724bfa'
                . '0084377c00150012177c0002001441fa004e2b48001241eb00142b48'
                . '000e4eaeff88080700006606224d4eaeff4c204c224b4eaefe920807'
                . '00006706224d4eaeff4c08070001670670014eaefec24eaeff827000'
                . '102b00144e7570ff4e7552114e756e61746976652e697271',
            ) . str_repeat("\0", 32) . pack('Cc', 2, $guestPriority) . str_repeat("\0", 12) . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'mixed software interrupt order');
            $exec->run();

            self::assertSame($expectedStages, $stages);
            self::assertSame($expectedStages[0] === 2 ? 5 : 4, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddHeadResumesTheHeadReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first list pointer is unmapped. The handler repairs A0,
            // then AddHead must link the node using the repaired list.
            $code = pack(
                'H*',
                '2c78000447fa005421cb000845fa005243fa005a47ea0004248b42aa0004'
                . '254a0008207c004000004eaeff10b1cb6626240bb08266202412b489661a'
                . '2411b48b661424290004b48a660c242b0004b4896604702a4e7570ff4e75'
                . '204a508f4e73000000000000000000000000000000000000000000000000'
                . '0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'AddHead head read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddTailResumesTheTailReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The list pointer is unmapped. AddTail advances A0 first, so the
            // handler repairs it to the tail sentinel before the read retries.
            $code = pack(
                'H*',
                '2c78000447fa005421cb000845fa005243fa005a47ea0004248b42aa0004'
                . '254a0008207c004000004eaeff0ab1ca6626240bb08266202412b489661a'
                . '2411b48b661424290004b48a660c242b0004b4896604702a4e7570ff4e75'
                . '204b508f4e73000000000000000000000000000000000000000000000000'
                . '0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'AddTail tail read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInsertResumesTheTailSentinelReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The predecessor first points outside RAM. The handler repairs
            // A2 to the tail sentinel, whose empty successor selects tail insertion.
            $code = pack(
                'H*',
                '2c7800044bfa005421cd000847fa005249eb000443fa0056268c42ab0004'
                . '274b0008204b247c004000004eaeff164a806624b1cb66202413b489661a'
                . '2411b48c661424290004b48b660c242c0004b4896604702a4e7570ff4e75'
                . '244c508f4e73000000000000000000000000000000000000000000000000'
                . '0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Insert tail sentinel recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInsertResumesTheSuccessorReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The predecessor first points outside RAM. The handler repairs
            // A2 to the first node, so Insert links after that node.
            $code = pack(
                'H*',
                '2c7800044bfa006621cd000847fa00644beb000449fa006843fa0072268c'
                . '42ab0004274c0008288d294b0004204b247c004000004eaeff16b1cd662c'
                . '240db08266262413b48c66202414b489661a2411b48d661424290004b48c'
                . '660c242d0004b4896604702a4e7570ff4e75244c508f4e73000000000000'
                . '000000000000000000000000000000000000000000000000000000000000'
                . '00000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Insert successor read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([-234, 0], 'Insert')]
    #[TestWith([-240, 0], 'AddHead')]
    #[TestWith([-246, 8], 'AddTail')]
    public function testGuestListInsertionResumesTheNeighbourWriteAfterABusFault(int $vector, int $listOffset): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler checks which links have already been written, then
            // repairs the neighbour and A0 before the faulting write retries.
            $code = pack(
                'H*',
                '2c78000441fa005821c8000849fa00ac47fa00b44bec0004288d294c'
                . '0008343a00ae363a00ac29bc004000003000244c204c224b7e004eb6'
                . '20000c87000000016618b7d46614b7ec0008660ebbd3660ab9eb0004'
                . '6604702a4e7570ff4e754a43662c0c93004000006644b9eb0004663e'
                . '0c42ff166706b7d4663460080c9400400000662a268d204d294b0008'
                . '601ab7ec0008661abbd366160cab004000000004660c274c0004204c'
                . '5287508f4e737ef64a43660260ce204c60ee',
            ) . str_repeat("\0", 20) . pack('n*', $vector, $listOffset);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover a guest list insertion write');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestEnqueueResumesThePriorityReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs A1 so Enqueue can retry the priority read.
            $code = pack(
                'H*',
                '2c78000447fa007421cb000849fa007445fa007c47ec0004288b42ac0004'
                . '294c0008157c00050009204c227c00400000223c112233447e004eaefef2'
                . 'b1cc6636240cb08266300c811122330566280c870000000166202414b48a'
                . '661a2412b48b6614242a0004b48c660c242b0004b48a6604702a4e752007'
                . '4e755287224a508f4e7300000000000000000000000000000000000000000000'
                . '00000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Enqueue priority read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestEnqueueResumesTheNextNodeReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler redirects the scan to the live node before the link read retries.
            $code = pack(
                'H*',
                '2c78000447fa009221cb000849fa00924bfa009a45fa00a447ec0004'
                . '28bc0040000042ac0004294d00082a8b2b4c00041b7c00ff0009157c'
                . '00050009204c224a223c112233447e004eaefef2b1cc6644240cb082'
                . '663e0c811122330566360c8700000001662e2414b48a66282412b48d'
                . '6622242a0004b48c661a242d0004b48a66122415b48b660c242c0008'
                . 'b48d6604702a4e7570ff4e755287204d508f4e730000000000000000'
                . '000000000000000000000000000000000000000000000000000000000000'
                . '0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Enqueue next node read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'equal priority keeps arrival order')]
    #[TestWith([true], 'final link write faults')]
    public function testGuestEnqueueAppendsAfterAnEqualPriorityNode(bool $fault): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both priorities are zero. In the fault case the tail carries an
            // invalid predecessor. The handler checks the completed writes
            // before redirecting the final write through A0.
            $code = pack(
                'H*',
                '2c78000441fa008421c8000849fa00a045fa00a847fa00b24bec0004'
                . '288a4295248d254c00042b4a00047e001a3a00a867082b7c00400000'
                . '0004282d0004204c224b4eaefef2b1ca663cb0846638b5d46634b7d2'
                . '6630bbd3662cb7ed000466264a0567140c8700000001661a0cab0040'
                . '000000046610600a4a87660ab5eb00046604702a4e7570ff4e75b7ed'
                . '0004661abbd366160cab004000000004660cbbd266085287204a508f'
                . '4e737ef660f6',
            ) . str_repeat("\0", 40) . chr((int) $fault);
            $guest = $machine->startHunk(self::codeHunk($code), 'Enqueue equal priorities');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([-258], 'RemHead')]
    #[TestWith([-264], 'RemTail')]
    public function testGuestListEndRemovalResumesReadingTheListAndChecksTheLiveEndLink(int $vector): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs A0. The endpoint points to a separate
            // record whose zero link terminates the list.
            $code = pack(
                'H*',
                '2c78000443fa004221c9000845fa004247fa004a248b254b0008207c'
                . '004000007e00343a00404eb620006618b1ca6614b3cb66104a80660c'
                . '0c87000000016604702a4e7570ff4e755287204a508f4e73',
            ) . str_repeat("\0", 20) . pack('n', $vector);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover a guest list endpoint read');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([-258, 0, 0], 'RemHead')]
    #[TestWith([-264, 4, 8], 'RemTail')]
    public function testGuestListEndRemovalResumesTheSecondLinkAfterABusFault(int $vector, int $nodeOffset, int $listOffset): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The bad neighbour makes the second update fault. The handler
            // checks the first update and then repairs the link and A1.
            $code = pack(
                'H*',
                '2c78000441fa006421c8000845fa007a47fa008249ea0004248b254b'
                . '0008268c274a0004343a0076363a0074383a007227bc004000003000'
                . '2a4c4a4367022a4a7e00204a4eb620000c87000000016616b7c06612'
                . 'bbc9660eb9d2660ab5ea00086604702a4e7570ff4e750cb200400000'
                . '40006610b7c0660c5287258d4000224d508f4e737ef660f2',
            ) . str_repeat("\0", 20) . pack('n*', $vector, $nodeOffset, $listOffset);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover a guest list endpoint write');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'node read')]
    #[TestWith([true], 'second link write')]
    public function testGuestRemoveResumesAfterAFault(bool $write): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair the node pointer on a read fault. For a write fault,
            // verify that the predecessor was already updated and repair A0.
            $code = pack(
                'H*',
                '2c78000441fa006a21c8000845fa007e47fa008649ea0004248b254b'
                . '0008268c274a00047e001c3a0078670a26bc00400000224b6006227c'
                . '00400000203c112233444eaeff040c8700000001661e0c8011223344'
                . '6616b9c86612b5c9660eb9d2660ab5ea00086604702a4e7570ff4e75'
                . '52874a066604224b600e0c920040000067027eff248c204c508f4e73',
            ) . str_repeat("\0", 20) . chr((int) $write);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover a guest Remove operation');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddPortInitialisesTheQueueBeforeResumingPublicationAtTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The alternate list's predecessor faults after the port queue
            // has been initialised and the public insertion has begun.
            $code = pack(
                'H*',
                '2a78000441fa006a21c800084dfa00ce1d7c00ff012745ee018841ea0004'
                . '2488257c00400000000847fa009041fa007c2748000a224b4eadfe9e0c80'
                . '00400000662ab3cb6626b7d26622b7ea0008661cb5eb000466160c2e00ff'
                . '0127660e41ed018cb1ed01886604702a4e7570ff4e754a2e0127663249eb'
                . '001441ec0004b1d466264aac00046620b9ec0008661ab7ea000866140cab'
                . '004000000004660a274a0004204a508f4e734afc706f72742e616c746572'
                . '6e6174650000',
            ) . str_repeat("\x33", 34) . str_repeat("\0", 432);
            $guest = $machine->startHunk(self::codeHunk($code), 'AddPort alternate ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertNull($exec->ports->findPort('port.alternate'));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddPortResumesQueueInitialisationBeforeForbid(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair the first queue write and verify that the user's stack
            // holds both the queue initialiser and AddPort return addresses.
            $code = pack(
                'H*',
                '2c78000441fa005421c8000847fa008249eb001441fa006c2748000a177c'
                . '0002000e227c0040000044fc001f4eaefe9e0c860000002a661e45ec0004'
                . 'b5d466164aac00046610b9ec0008660ab7ee01886604702a4e7570ff4e75'
                . '0c2f00100009661e0c2e00ff012766164e6a41faffc2b1ea0004660a204c'
                . '224b7c2a508f4e734afc706f72742e726570616972656400',
            ) . str_repeat("\0", 34);
            $guest = $machine->startHunk(self::codeHunk($code), 'AddPort queue write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'another task allocation')]
    #[TestWith([true], 'static RAM')]
    public function testGuestAddPortRemainsUsableAfterThePublishingTaskExits(bool $static): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            self::assertInstanceOf(Memory::class, $memory);
            $ownerCode = pack('H*', $static
                ? '2c78000421fc00100000060070014eaefec2702a4e75'
                : '2c780004704072004eaeff3a21c0060070014eaefec22278060070404eaeff2e702a4e75');
            $owner = $machine->startHunk(self::codeHunk($ownerCode), 'port storage');
            $exec->run();
            $address = $memory->readLong(0x600);
            $memory->write($address, str_repeat("\0", 64));
            $memory->writeLong($address + 10, $address + 36);
            $memory->writeByte($address + 14, 2);
            $memory->write($address + 36, "port.storage\0");

            $publishCode = pack('H*', '2c780004227806004eaefe9e702a4e75');
            $publisher = $machine->startHunk(self::codeHunk($publishCode), 'port publisher');
            $exec->run();
            self::assertSame(42, $machine->exitCode($publisher));
            $port = $exec->ports->findPort('port.storage');
            self::assertNotNull($port);
            $exec->ports->putMsg($port, new Message());

            $consumeCode = pack('H*', '2c780004207806004eaefe8c4a80670c227806004eaefe98702a4e7570ff4e75');
            $consumer = $machine->startHunk(self::codeHunk($consumeCode), 'port consumer');
            $exec->run();
            self::assertSame(42, $machine->exitCode($consumer));
            self::assertNull($exec->ports->findPort('port.storage'));

            $exec->signal($owner, 1);
            $exec->run();
            self::assertSame(42, $machine->exitCode($owner));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddPortFollowsTheLifetimeOfARetainedLibraryImage(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            $modules = new \ReflectionProperty(Machine::class, 'modules')->getValue($machine);
            $ports = new \ReflectionProperty(Machine::class, 'ports')->getValue($machine);
            self::assertInstanceOf(Memory::class, $memory);
            self::assertInstanceOf(GuestModules::class, $modules);
            self::assertInstanceOf(GuestPorts::class, $ports);
            $image = $memory->reserve(160);
            $address = $image + 40;
            $libraryName = $image + 90;
            $portName = $image + 110;
            $library = $memory->reserve(64) + 8;
            // The library's Open vector calls AddPort on a port in the
            // image. The publisher has already relinquished that image.
            $memory->write($image, pack(
                'n*',
                0x2F0E, 0x2C78, 4, 0x227C, $address >> 16, $address,
                0x4EAE, -354, 0x2C5F, 0x200E, 0x4E75,
            ));
            $memory->write($library - 6, pack('nN', 0x4EF9, $image));
            $memory->writeByte($library + 8, 9);
            $memory->writeLong($library + 10, $libraryName);
            $memory->writeWord($library + 16, 6);
            $memory->writeWord($library + 20, 40);
            $memory->writeByte($address + 8, 4);
            $memory->writeLong($address + 10, $portName);
            $memory->writeByte($address + 14, 2);
            $memory->write($libraryName, "retained.library\0");
            $memory->write($portName, "image.port\0");
            new GuestLists($memory)->addTail(GuestModules::LIBRARIES, $library);
            $modules->retainPublication(GuestModules::LIBRARIES, $library, [$image], library: true);
            $memory->release($image);

            $openCode = pack('n*', 0x2C78, 4, 0x227C, $libraryName >> 16, $libraryName, 0x7000, 0x4EAE, -552, 0x4E75);
            $opener = $machine->startHunk(self::codeHunk($openCode), 'OpenLibrary with image-backed port');
            $exec->run();
            self::assertSame($library, $machine->exitCode($opener));
            self::assertSame($address, $memory->readLong(GuestPorts::PUBLIC_LIST));
            $port = $exec->ports->findPort('image.port');
            self::assertInstanceOf(MsgPort::class, $port);

            $exec->ports->putMsg($port, new Message());
            $consumeCode = pack(
                'n*',
                0x2C78, 4, 0x207C, $address >> 16, $address, 0x4EAE, -372, 0x4A80,
                0x670E, 0x227C, $address >> 16, $address, 0x4EAE, -360, 0x702A, 0x4E75, 0x70FF, 0x4E75,
            );
            $consumer = $machine->startHunk(self::codeHunk($consumeCode), 'image-backed port consumer');
            $exec->run();
            self::assertSame(42, $machine->exitCode($consumer));
            self::assertNull($exec->ports->findPort('image.port'));
            self::assertSame($port, $ports->resolve($address));
            $modules->forgetLibraryOpen($library);
            self::assertSame($port, $ports->resolve($address));
            $modules->unlinked($library);
            self::assertNull($memory->blockContaining($address, GuestPorts::PORT_SIZE));
            self::assertNull($ports->resolve($address));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddPortDiscardsThePrivateQueueFromBothViews(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            $ports = new \ReflectionProperty(Machine::class, 'ports')->getValue($machine);
            self::assertInstanceOf(Memory::class, $memory);
            self::assertInstanceOf(GuestPorts::class, $ports);
            // Wait before and after AddPort so PHP can inspect the same queue.
            $code = pack(
                'H*',
                '2c7800044eaefd66264021c00600177c0002000e70014eaefec2224b4eae'
                . 'fe9e70014eaefec2204b4eaefe8c4a806610224b4eaefe98204b4eaefd60'
                . '702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'AddPort queue reset');
            $exec->run();
            $port = $ports->resolve($memory->readLong(0x600));
            self::assertInstanceOf(MsgPort::class, $port);
            $message = new Message();
            $exec->ports->putMsg($port, $message);
            self::assertSame($message, $port->first());

            $exec->signal($guest, 1);
            $exec->run();
            self::assertNull($port->first());
            self::assertNull($message->queuedOn);
            self::assertTrue($exec->ports->isPublic($port));

            $exec->signal($guest, 1);
            $exec->run();
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testExecBaseLinksNativeAndGuestPublicPortsInPriorityOrder(): void
    {
        $exec = new Exec();
        try {
            $exec->ports->addPort(new MsgPort('native.low', priority: -4, action: PortAction::Ignore));
            $exec->ports->addPort(new MsgPort('native.top', priority: 5, action: PortAction::Ignore));
            $machine = $this->machine($exec);
            // A guest port sits between two native ports. Check both list directions
            // and the sentinels, then remove the middle port through Remove().
            $code = pack(
                'H*',
                '2c78000449ee01880c2c0004000c667e4aac0004667847fa009241fa0076'
                . '2748000a177c00010009177c0002000e224b4eaefe9e43fa00694eaefe7a'
                . '4a80674eb094664a2040b9e800046642b7d0663eb0ab000466382a53bbec'
                . '00086630b7ed0004662a43ec0004b3d56622224b4eaeff0443fa001e4eae'
                . 'fe7a4a8066102054bbd0660ab1ed0004660470004e7570ff4e7567756573'
                . '742e6d6964646c65006e61746976652e746f700000000000000000000000'
                . '000000000000000000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'public port list');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertNull($exec->ports->findPort('guest.middle'));
        } finally {
            $exec->shutdown();
        }
    }

    public function testExecBaseUpdatesARepublishedNativePortWhileKeepingItsGuestAddress(): void
    {
        $exec = new Exec();
        try {
            $port = new MsgPort('old', priority: 5, action: PortAction::Ignore);
            $exec->ports->addPort($port);
            $exec->ports->addPort(new MsgPort('native.peer', action: PortAction::Ignore));
            $machine = $this->machine($exec);
            // Retain the native port through FindPort, wait while it is republished,
            // then find the new name at the old address through the ExecBase list.
            $code = pack(
                'H*',
                '2c78000449ee018843fa004e4eaefe7a4a8067402640b7d4663a70104840'
                . '4eaefec2204c43fa00364eaefeecb7c066240c2b00f90009661c2054b7d0'
                . '6616b7ec0008661043fa00124eaefe7a4a80660470004e7570ff4e756f6c'
                . '64006e61746976652e72657075626c697368656400',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'republished public port');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            $exec->ports->remPort($port);
            $port->name = 'native.republished';
            $port->priority = -7;
            $exec->ports->addPort($port);
            $exec->signal($guest, 0x100000);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0xFEFE], 'RemHead')]
    #[TestWith([0xFEF8], 'RemTail')]
    public function testGuestCanWalkAndDequeueTheNativePortMessageList(int $removeOffset): void
    {
        $exec = new Exec();
        try {
            $inbox = new MsgPort('native.inbox', action: PortAction::Ignore);
            $replies = new MsgPort(action: PortAction::Ignore);
            $first = new Message('first', replyPort: $replies);
            $second = new Message('second', replyPort: $replies);
            $exec->ports->addPort($inbox);
            $exec->ports->putMsg($inbox, $first);
            $exec->ports->putMsg($inbox, $second);
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Read the native queue links, then use WaitPort and GetMsg for the first
            // message and an intrusive-list removal for the second. Reply to both.
            $code = pack(
                'H*',
                '2c78000443fa00824eaefe7a4a806774264049eb0014245443ec0004b5c9'
                . '67640c2a00050008665cb9ea000466562a52bbc96750b5ed0004664ab3d5'
                . '6646bbec00086640204b4eaefe80b5c0663642aa000e204b4eaefe8cb5c0'
                . '66284aaa000e6622224a4eaefe86204c4eae'
                . sprintf('%04x', $removeOffset)
                . 'bbc0661241ec0004b1d4660a224d4eaefe8670004e7570ff4e756e6174'
                . '6976652e696e626f7800',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'native inbox reader');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertNull($exec->ports->getMsg($inbox));
            self::assertSame(MessageState::Free, $first->state);
            self::assertSame($second, $exec->ports->getMsg($replies));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([-258, 0, 0], 'RemHead')]
    #[TestWith([-264, 4, 8], 'RemTail')]
    public function testGuestListEndRemovalRecoversBeforeDequeuingTheNativeMessage(int $vector, int $nodeOffset, int $listOffset): void
    {
        $exec = new Exec();
        try {
            $inbox = new MsgPort('native.inbox', action: PortAction::Ignore);
            $message = new Message('queued');
            $exec->ports->addPort($inbox);
            $exec->ports->putMsg($inbox, $message);
            $machine = $this->machine($exec);
            // Corrupt the outward link on the projected native message.
            // The handler verifies the partial unlink, repairs the pointer,
            // and replaces D0 with the ExecBase address.
            $code = pack(
                'H*',
                '2c78000443fa00864eaefe7a4a806758244045ea0014285241fa0052'
                . '21c80008343a0078363a0076383a007429bc0040000030004bea0004'
                . '4a4367022a4a7e00204a4eb620000c8700000001661abdc06616bbc9'
                . '661247ea0004b7d2660ab5ea00086604702a4e7570ff4e750cb20040'
                . '000040006612b9c0660e5287258d4000224d200e508f4e737ef660f06e61'
                . '746976652e696e626f780000',
            ) . pack('n*', $vector, $nodeOffset, $listOffset);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover a native message unlink');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertNull($message->queuedOn);
            self::assertNull($exec->ports->getMsg($inbox));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'private guest port')]
    #[TestWith([true], 'registered port with both guest links and a tracked message')]
    public function testWaitPortAndGetMsgFollowTheGuestQueueOrder(bool $registered): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Add raw nodes around the middle message and check the returned
            // addresses, registers and empty list links after all three reads.
            $code = pack(
                'H*',
                '2c7800041c3a00de670e4eaefd664a80670000ce2a4060124bfa00cc'
                . '49ed001441ec00042888294c000849ed001443fa00ec337c00140012'
                . '1c3a00aa6708204d4eaefe926006204c4eaeff0a204c43fa00b84eae'
                . 'ff10204c43fa00d64eaeff0a204d223c112233444eaefe8047fa009a'
                . 'b7c0666cb7c96668b7d46664bbc866600c811122334466584eaefe8c'
                . 'b7c06650b3d4664cb9c86648204d4eaefe8c47fa007cb7c0663a204d'
                . '4eaefe8c47fa0082b7c0662c204d4eaefe8c4a80662247ec0004b7c9'
                . '661ab7d46616b9ec000866101c3a00126706204d4eaefd60702a4e75'
                . '70ff4e75',
            ) . chr((int) $registered) . str_repeat("\0", 95);
            $guest = $machine->startHunk(self::codeHunk($code), 'guest port queue order');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestGetMsgResumesTheSuccessorWriteAndRetiresTheOriginalMessage(): void
    {
        $exec = new Exec();
        try {
            $inbox = new MsgPort('native.inbox', action: PortAction::Ignore);
            $message = new Message('queued');
            $exec->ports->addPort($inbox);
            $exec->ports->putMsg($inbox, $message);
            $machine = $this->machine($exec);
            // The bad successor faults after the head changes. The handler
            // repairs that link and changes the live result in D0.
            $code = pack(
                'H*',
                '2c78000443fa00704eaefe7a4a806742264045eb0014285241fa003c21c8'
                . '000828bc00400000204b4eaefe8cbdc06622b5c8661e4bea0004bbc96616'
                . 'bbd26612b5ea0008660c0c2e00ff01266604702a4e7570ff4e754a2e0126'
                . '66180c92004000006610b9c0660c43ea00042489200e508f4e734afc6e61'
                . '746976652e696e626f780000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'GetMsg successor write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertNull($message->queuedOn);
            self::assertNull($exec->ports->getMsg($inbox));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestGetMsgRestoresTheInterruptNestInTheCallersExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both the nonempty and empty paths restore an existing disable
            // level on the alternate base and leave the canonical level alone.
            $code = pack(
                'H*',
                '2c7800042a4e4eadfd66264042ab001049fa006c204b224c4eadfe924dfa0074'
                . '204b4eadfe8c24404eadfdf0b9ca664a0c800000000466424a2e0126663c'
                . '0c2d00ff01266634204b4eadfe8c24404eadfdf0b4fc000066220c800000'
                . '0004661a4a2e012666140c2d00ff0126660c2c4d204b4eaefd60702a4e75'
                . '70ff4e75',
            ) . str_repeat("\0", 316);
            $guest = $machine->startHunk(self::codeHunk($code), 'GetMsg alternate interrupt nest');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGetMsgAndInterruptVectorsExposeTheV40Registers(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Check the flags from nested Disable and Enable. GetMsg returns the
            // successor in A1 and exposes the flags from restoring the nesting.
            $code = pack(
                'H*',
                '2c78000449fa00ec45ec00144bea0004248d42aa0004254a0008197c00'
                . '02000e204a43fa00f04eaeff0a204a43fa00fa4eaeff0a7c0144fc000b'
                . '4eaeff884eaefdf00c8000000015660000a47c0244fc001f4eaeff884e'
                . 'aefdf04a80660000907c034eaeff824eaefdf00c8000000004667c7c04'
                . '204c4eaefe8c26404eaefdf00c80000000046666b1ca6662b3d2665e41'
                . 'fa0082b7c866567c054eaeff824eaefdf00c800000001866447c06204c'
                . '4eaefe8c26404eaefdf00c8000000018662eb3cd662a41fa0062b7c866'
                . '227c07204c4eaefe8c26404eaefdf00c8000000018660cb3cd6608b6fc'
                . '000066027c2a20064e75',
            ) . str_repeat("\0", 74);
            $guest = $machine->startHunk(self::codeHunk($code), 'GetMsg and interrupt flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSendingToPopulatedPrivatePortPreservesItsExistingMessages(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Preload a private port, then append through PutMsg and ReplyMsg.
            $code = pack(
                'H*',
                '2c7800044bfa008e49ed001441ec00042888294c00081b7c0002000e'
                . '204c43fa00964eaeff0a43fa00a2337c00140012204d4eaefe9243fa'
                . '00a6337c00140012234d000e4eaefe86204d4eaefe8c47fa0066b7c0'
                . '663a204d4eaefe8c47fa006cb7c0662c0c2b000500086624204d4eae'
                . 'fe8c47fa006ab7c066160c2b00070008660e204d4eaefe8c4a806604'
                . '702a4e7570ff4e75',
            ) . str_repeat("\0", 94);
            $guest = $machine->startHunk(self::codeHunk($code), 'send to a populated private port');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'GetMsg followed by a signal wait')]
    #[TestWith([true], 'WaitPort')]
    public function testAnotherGuestCanSendAfterAnEmptyPrivatePortRead(bool $waitDirectly): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $receiverCode = pack(
                'H*',
                '2c7800044bfa006e49ed001441ec00042888294c000870ff4eaefeb6'
                . '4a006b4e1b40000f7c0001c62b6e0114001021cd0600103a003e6610'
                . '204d4eaefe8c4a80662c20064eaefec2204d4eaefe802640204d4eae'
                . 'fe8cb7c066140cababcdef010014660a224b4eaefe86702a4e7570ff'
                . '4e75',
            ) . chr((int) $waitDirectly) . str_repeat("\0", 35);
            $receiver = $machine->startHunk(self::codeHunk($receiverCode), 'private port receiver', priority: 5);
            $exec->run();
            self::assertSame(TaskState::Waiting, $receiver->state);

            // The receiver shares the port address through guest RAM at $600.
            $senderCode = pack('H*', '2c7800042078060043fa000a4eaefe9270004e75')
                . str_repeat("\0", 18)
                . pack('nN', 24, 0xABCDEF01);
            $sender = $machine->startHunk(self::codeHunk($senderCode), 'private port sender');
            $exec->run();

            self::assertSame(42, $machine->exitCode($receiver));
            self::assertSame(0, $machine->exitCode($sender));
        } finally {
            $exec->shutdown();
        }
    }

    public function testPutMsgCanDiscoverAPrivatePortOwnedByAnotherGuest(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The receiver publishes the address in its task record before it calls any port vector.
            $receiverCode = pack(
                'H*',
                '2c78000449fa0042197c0002000e41ec00182948001441ec00142948'
                . '001c93c94eaefeda2040214c005870014eaefec2204c4eaefe8c4a80'
                . '670a22404eaefe86702a4e7570ff4e75',
            ) . str_repeat("\0", 34);
            $receiver = $machine->startHunk(self::codeHunk($receiverCode), 'raw inbox owner');
            $exec->run();

            $senderCode = pack(
                'H*',
                '2c78000443fa004a4eaefeda4a80673c2040286800584eaefd664a80'
                . '672e2a4043fa003e234d000e337c00140012204c4eaefe92204d4eae'
                . 'fe80204d4eaefe8c43fa001eb0896604702a4e7570ff4e75',
            ) . "raw inbox owner\0" . str_repeat("\0", 20);
            $sender = $machine->startHunk(self::codeHunk($senderCode), 'send to a foreign raw inbox');
            $exec->run();
            self::assertSame(TaskState::Waiting, $sender->state);

            $exec->signal($receiver, 1);
            $exec->run();

            self::assertSame(42, $machine->exitCode($receiver));
            self::assertSame(42, $machine->exitCode($sender));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'edited signal bit')]
    #[TestWith([true], 'edited PA_IGNORE')]
    public function testNativePutMsgUsesTheGuestPortsLiveNotificationFields(bool $ignore): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            $code = pack(
                'H*',
                $ignore ? '2c7800044eaefd664a806730284043fa00302949000a224c4eaefe9e'
                . '1a2c000f197c0002000e70000bc04eaefec2204c4eaefe8c4a806704'
                . '702a4e7570ff4e75' : '2c7800044eaefd664a806732284043fa00322949000a224c4eaefe9e'
                . '1a2c000f0a0500011945000f70000bc04eaefec2204c4eaefe8c4a80'
                . '6704702a4e7570ff4e75',
            ) . "live destination\0\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'live port recipient');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            $port = $exec->ports->findPort('live destination') ?? throw new \RuntimeException('Guest did not publish its port');

            $exec->ports->putMsg($port, new Message());
            $exec->run();

            if ($ignore) {
                self::assertSame(TaskState::Waiting, $guest->state);
                self::assertSame(0, $guest->sigRecvd & $guest->sigWait);
                $exec->signal($guest, $guest->sigWait);
                $exec->run();
            }
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testNativePutMsgCausesTheSoftInterruptWrittenToAGuestPort(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // Replace the port's signal action with a guest soft interrupt that signals bit zero.
            $code = pack(
                'H*',
                '2c7800044eaefd664a806744284043fa00502949000a224c4eaefe9e'
                . '93c94eaefeda47fa004e2740000e41fa002827480012294b0010197c'
                . '0001000e70014eaefec2204c4eaefe8c4a806704702a4e7570ff4e75'
                . '2c78000470014eaefebc4e75',
            ) . "live destination\0\0" . str_repeat("\0", 22);
            $guest = $machine->startHunk(self::codeHunk($code), 'live soft interrupt recipient');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            $port = $exec->ports->findPort('live destination') ?? throw new \RuntimeException('Guest did not publish its port');

            $exec->ports->putMsg($port, new Message());
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'between scheduler runs')]
    #[TestWith([true], 'inside a native task')]
    public function testNativePutMsgInvokesTheGuestPortCallback(bool $inTask): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // Check the callback registers, flags, interrupt nesting, queued node and running task.
            $code = pack(
                'H*',
                '2c7800044eaefd664a806744284041fa00a8208c43fa008c2949000a'
                . '224c4eaefe9e93c94eaefeda41fa008a208041fa002429480010197c'
                . '0003000e70014eaefec2204c4eaefe8c4a806704702a4e7570ff4e75'
                . '634a6b4869460c4000036640b3fa0056663a45faffecb1ca6632b1c1'
                . '662e4a2e01266628246900140c2a00050008661c93c94eaefeda2040'
                . '2068000a0c1000' . ($inTask ? '6e' : '36') . '660a227a001c70014eaefebc4e75',
            ) . "live destination\0\0" . str_repeat("\0", 8);
            $guest = $machine->startHunk(self::codeHunk($code), 'direct port callback recipient');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            $port = $exec->ports->findPort('live destination') ?? throw new \RuntimeException('Guest did not publish its port');
            if ($inTask) {
                $exec->addTask(new Task('native sender', 1), static function () use ($exec, $port, $guest): void {
                    $exec->ports->putMsg($port, new Message());
                    self::assertSame(1, $guest->sigRecvd & 1);
                });
            } else {
                $exec->ports->putMsg($port, new Message());
                self::assertSame(0, $guest->sigRecvd & 1);
            }
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdRebootFromAPortCallbackKeepsTheNativeSenderRunning(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The direct callback calls ColdReboot and must never reach the following ILLEGAL.
            $code = pack(
                'H*',
                '2c7800044eaefd664a80673e284043fa00442949000a224c4eaefe9e'
                . '93c94eaefeda41fa0042208041fa002429480010197c0003000e7001'
                . '4eaefec2204c4eaefe8c4a806704702a4e7570ff4e754eaefd2a4afc',
            ) . "live destination\0\0" . str_repeat("\0", 4);
            $guest = $machine->startHunk(self::codeHunk($code), 'reboot callback port');
            $exec->run();
            $port = $exec->ports->findPort('live destination') ?? throw new \RuntimeException('Guest did not publish its port');
            $returned = false;
            $exec->addTask(new Task('native sender'), static function () use ($exec, $port, $guest, &$returned): void {
                $exec->ports->putMsg($port, new Message());
                self::assertSame(TaskState::Removed, $guest->state);
                self::assertNull($exec->ports->findPort('live destination'));
                $returned = true;
            });
            $exec->run();
            self::assertTrue($returned);
            $replacement = $machine->startHunk(self::codeHunk("\x70\x2a\x4e\x75"), 'fresh guest');
            $exec->run();
            self::assertSame(42, $machine->exitCode($replacement));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdRebootUnwindsAPortCallbackWaitingInANativeSender(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The callback publishes a port and waits under Forbid. Restart must unwind it before ILLEGAL.
            $code = pack(
                'H*',
                '2c7800044eaefd664a80673e284043fa00602949000a224c4eaefe9e'
                . '93c94eaefeda41fa005e208041fa002429480010197c0003000e7001'
                . '4eaefec2204c4eaefe8c4a806704702a4e7570ff4e754eaefd664a80'
                . '67f4224041fa002c2348000a4eaefe9e4eaeff7c70044eaefec24afc',
            ) . "live destination\0\0" . str_repeat("\0", 4) . "callback port\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'waiting callback port');
            $exec->run();
            $port = $exec->ports->findPort('live destination') ?? throw new \RuntimeException('Guest did not publish its port');
            $sender = $exec->addTask(new Task('native sender', -1), static function () use ($exec, $port): void {
                $exec->setSignal(8, 8);
                $exec->wait(8);
                $exec->ports->putMsg($port, new Message());
                $peer = $exec->addTask(new Task('ready after restart', 1), static function (): void {});
                self::assertSame(TaskState::Removed, $peer->state);
            });
            $nativeWaiter = $exec->addTask(new Task('native waiter'), static function () use ($exec): void {
                self::assertSame(4, $exec->wait(4));
            });
            $exec->run();
            self::assertSame(TaskState::Waiting, $sender->state);
            self::assertSame(4, $sender->sigWait);
            self::assertNotNull($exec->ports->findPort('callback port'));

            $machine->startHunk(self::codeHunk("\x2c\x78\x00\x04\x4e\xae\xfd\x2a\x4a\xfc"), 'reboot requester', priority: 2);
            $exec->addTask(new Task('native observer', 1), static function () use ($exec, $sender): void {
                self::assertSame(TaskState::Ready, $sender->state);
                self::assertNull($exec->ports->findPort('callback port'));
            });
            $exec->run();

            self::assertSame(TaskState::Removed, $sender->state);
            self::assertSame(8, $sender->sigWait);
            self::assertSame(TaskState::Removed, $guest->state);
            self::assertSame(TaskState::Waiting, $nativeWaiter->state);
            $exec->signal($nativeWaiter, 4);
            $exec->run();
            $replacement = $machine->startHunk(self::codeHunk("\x70\x2a\x4e\x75"), 'fresh guest');
            $exec->run();
            self::assertSame(42, $machine->exitCode($replacement));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitPortFollowsTheLiveExecBaseAcrossASpuriousWake(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Only the alternate ExecBase has the Wait hook. Its first
            // result becomes the next mask because the list is still empty.
            $code = pack(
                'H*',
                '2c7800042a4e4eadfd662640177c0005000f4dfa00bc4dee013e41fa005c3d7c'
                . '4ef9fec22d48fec449fa0092247c10203040223c112233447c00204b4eadfe80'
                . '0c8600000002662cb9c06628b9c96624b9eb0014661eb5fc1020304066162c4d'
                . '204b4eaefe8cb9c0660a204b4eaefd60702a4e7570ff4e7541eb0014b5c8663a'
                . '0caf10203040000466300c811122330566284a8666120c8000000020661c7c01'
                . '203c000010004e750c8000001000660a224c4eadff0a7c024e754afc',
            ) . str_repeat("\0", 338);
            $guest = $machine->startHunk(self::codeHunk($code), 'WaitPort alternate Wait vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitPortResumesTheHeadSuccessorReadWithoutUnlinking(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The bad head faults when WaitPort tests its successor.
            // The handler repairs A1 and the queue while interrupts are enabled.
            $code = pack(
                'H*',
                '2c78000441fa005c21c800084eaefd66264042ab001049fa0068204b224c'
                . '4eaefe92277c0040000000147c00204b4eaefe800c86000000016624b9c0'
                . '6620b9c9661cb1cb6618b9eb001466124eaefe8cb9c0660a204b4eaefd60'
                . '702a4e7570ff4e75b3fc0040000066140c2e00ff0126660c274c0014224c'
                . '5286508f4e734afc',
            ) . str_repeat("\0", 20);
            $guest = $machine->startHunk(self::codeHunk($code), 'WaitPort successor read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testPatchedWaitCanLinkAMessageDirectlyForWaitPort(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched Wait checks the arguments, then appends to the guest
            // list. Its fallback sends a different message if the arguments differ.
            $code = pack(
                'H*',
                '2c7800044bfa009449ed001441ec00042888294c00081b7c000b000f'
                . '1b7c0002000e41fa003a2d48fec4204d347c1234223c112233444eae'
                . 'fe8047fa0080b7c06618b4fc12346612b7d4660e204d4eaefe8cb7c0'
                . '6604702a4e7570ff4e75b1cc6626b5cc662247ec0004b7c9661a0c80'
                . '0000080066120c811122330b660a43fa003c4eaeff0a4e7543fa0046'
                . '337c00140012204d4eaefe924e75',
            ) . str_repeat("\0", 74);
            $guest = $machine->startHunk(self::codeHunk($code), 'direct link from patched Wait');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testWaitPortSetsConditionCodesBeforeEachCallToPatchedWait(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Start with A2 zero. Return with N, V and C set on the first
            // attempt. The saved A2 and the empty queue both set Z.
            $code = pack(
                'H*',
                '2c78000449fa009e45ec001441ea00042488254a000895ca4e71197c00'
                . '02000e197c000b000f41fa003e2d48fec4204c44fc001b4eaefe802640'
                . '4eaefdf00c8000000010661c41fa007eb7c8661441fa00520c10000266'
                . '0a4a2800016604702a4e7570ff4e7548e780004eaefdf043fa00320c80'
                . '000000146706137c0001000152110c1100026708201f44fc001b4e7558'
                . '8f204a43fa00304eaeff0a44fc001b4e75',
            ) . str_repeat("\0", 56);
            $guest = $machine->startHunk(self::codeHunk($code), 'patched WaitPort flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testWaitPortRestoresSavedA2AndFollowsTheQueueReturnedByWait(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Patched Wait checks the saved A2 flags, changes the live queue
            // pointer and returns a value in D6.
            $code = pack(
                'H*',
                '2c78000447fa00ae41eb00182748001441eb00142748001c49fa00bc4bfa00da294d0014'
                . '294d001c41ec00182a8841ec00142b48000441fa003a2d48fec4247c10203040204b7c04'
                . '4eaefe800c860000005d661ab5fc506070806612bbc0660ebbc9660abbec00146604702a'
                . '4e7570ff4e754eaefdf0240041fa0092274800142748001c43eb0018208943eb00142149'
                . '00044a02661cb5c966180caf102030400004660e2f7c50607080000445ec00147c5d4e75',
            ) . str_repeat("\0", 14) . "\x02\x0B" . str_repeat("\0", 92);
            $guest = $machine->startHunk(self::codeHunk($code), 'WaitPort saved A2');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testWaitPortUsesThePatchedWaitVectorUntilTheQueueIsNonempty(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Prepost the port signal without queuing a message. The patch should
            // see one immediate Wait and one blocking Wait, then no call once queued.
            $code = pack(
                'H*',
                '2c780004224e307cfec245fa007c200a4eaefe5c45fa008e24804eaefd66'
                . '4a806762264041fa00842748000a224b4eaefe9e203c8000000022004eae'
                . 'fece204b4eaefe804a80673cb3c06638b0ab00146632204b4eaefe80b0ab'
                . '0014662641fa00480c100002661c204b4eaefe8c22404eaefe86224b4eae'
                . 'fe98204b4eaefd6070004e7570ff4e750c8080000000660e41eb0014b5c8'
                . '660641fa000e52102f3a00044e75000000000000706174636865642e7761'
                . '697400',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'patched WaitPort');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            $port = $exec->ports->findPort('patched.wait');
            self::assertInstanceOf(MsgPort::class, $port);

            $message = new Message();
            $exec->ports->putMsg($port, $message);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertSame(MessageState::Free, $message->state);
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCanReplyToANativeMessageThroughItsOriginalPhpPort(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The guest checks NT_MESSAGE, mn_Length and mn_ReplyPort before dequeuing.
            $serverImage = pack(
                'H*',
                '000003f30000000000000001000000000000000000000019000003e90000'
                . '00192c7800044eaefd66264045fa004a274a000a224b4eaefe9e204b4eae'
                . 'fe8024400c2a00050008662a0c6a0014001266224aaa000e671c204b4eae'
                . 'fe8c22404eaefe86224b4eaefe98204b4eaefd6070004e7570014e757068'
                . '702e6e617469766500004e71000003f2',
            );
            $guest = $machine->startHunk($serverImage, 'guest receiver');
            $exec->run();
            $port = $exec->ports->findPort('php.native');
            self::assertNotNull($port);
            $replyPort = new MsgPort(action: PortAction::Ignore);
            $message = new Message('native request', replyPort: $replyPort);
            $exec->ports->putMsg($port, $message);

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertSame($message, $exec->ports->getMsg($replyPort));
            self::assertSame(MessageState::Replied, $message->state);
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCanForwardADequeuedNativeMessageWithoutReplacingIt(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $forwarder = pack(
                'H*',
                '000003f30000000000000001000000000000000000000018000003e90000'
                . '00182c7800044eaefd66264045fa0042274a000a224b4eaefe9e204b4eae'
                . 'fe80204b4eaefe8c244043fa002e4eaefe7a4a8067182040224a4eaefe92'
                . '224b4eaefe98204b4eaefd6070004e7570014e757068702e696e00007068'
                . '702e6f7574004e71000003f2',
            );
            $destination = new MsgPort('php.out', action: PortAction::Ignore);
            $exec->ports->addPort($destination);
            $guest = $machine->startHunk($forwarder, 'guest forwarder');
            $exec->run();
            $inbox = $exec->ports->findPort('php.in');
            self::assertNotNull($inbox);
            $replyPort = new MsgPort(action: PortAction::Ignore);
            $message = new Message(replyPort: $replyPort);
            $exec->ports->putMsg($inbox, $message);

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertSame($message, $exec->ports->getMsg($destination));
            $exec->ports->replyMsg($message);
            self::assertSame($message, $exec->ports->getMsg($replyPort));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInitialisedPrivatePortCanReceiveAOneWayMessage(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Initialise a private PA_IGNORE port, send without a reply port,
            // read the original address through WaitPort and GetMsg, and reply in place.
            $image = pack(
                'H*',
                '000003f300000000000000020000000000000001000000190000000e0000'
                . '03e9000000192c78000447f900000000177c00040008177c0002000e41eb'
                . '00182748001441eb00142748001c45f900000022357c00140012204b224a'
                . '4eaefe92204b4eaefe80b08a661c204b4eaefe8cb08a6612224a4eaefe86'
                . '0c2a00060008660470004e7570014e75000003f700020001000600280000'
                . '0000000003f2000003eb0000000e000003f2',
            );
            $guest = $machine->startHunk($image, 'private port');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPutMsgResumesThePredecessorWriteAfterPublishingTheType(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // An unmapped predecessor faults on the last write. The guest
            // handler checks the message type and the earlier list updates.
            $code = pack(
                'H*',
                '2c78000441fa006021c800084eaefd66264045eb001449fa008042ab0010'
                . '257c004000000008204b224c4eaefe92b1ca6630b3cb662c41ea0004b1c0'
                . '66244a8166200c2e00ff01266618b9d26614204b4eaefe8cb9c0660a204b'
                . '4eaefd60702a4e7570ff4e754a2e0126662a0c2c000500086622b9ea0008'
                . '661c41ea0004b1d466140cac004000000004660a294a0004204a508f4e73'
                . '4afc',
            ) . str_repeat("\0", 20);
            $guest = $machine->startHunk(self::codeHunk($code), 'PutMsg predecessor write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPutMsgMirrorsTheLinkedPortWhenTheFaultHandlerRedirectsNotification(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            $ports = new \ReflectionProperty(Machine::class, 'ports')->getValue($machine);
            self::assertInstanceOf(Memory::class, $memory);
            self::assertInstanceOf(GuestPorts::class, $ports);
            // The repair leaves the append in the original queue, but
            // changes D1 so PutMsg checks the other port for notification.
            $code = pack(
                'H*',
                '2c78000441fa006221c800084eaefd66264042ab001021c006004eaefd66'
                . '2a4042ad001021c0060445eb001449fa0046257c004000000008204b224c'
                . '4eaefe92b3cd662070014eaefec2204b4eaefe8cb9c06610204b4eaefd60'
                . '204d4eaefd60702a4e7570ff4e75294a0004204a220d508f4e73',
            ) . str_repeat("\0", 20);
            $guest = $machine->startHunk(self::codeHunk($code), 'PutMsg redirected notification');
            $exec->run();
            $linked = $ports->resolve($memory->readLong(0x600));
            $notified = $ports->resolve($memory->readLong(0x604));
            self::assertInstanceOf(MsgPort::class, $linked);
            self::assertInstanceOf(MsgPort::class, $notified);
            self::assertInstanceOf(GuestMessage::class, $linked->first());
            self::assertNull($notified->first());

            $exec->signal($guest, 1);
            $exec->run();
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPutMsgLeavesOpaqueMetadataAndAnUninitialisedReplyPortAlone(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // PutMsg only needs the intrusive node. The receiver initialises
            // the reply port later, then sends the same record back to it.
            $code = pack(
                'H*',
                '2c7800044eaefd66264049fa007645fa0086297c00400000000a294a000e'
                . '397cffff001242ab0010204b224c4eaefe92204b4eaefe8cb9c066440cac'
                . '00400000000a663ab5ec000e66340c6cffff0012662c157c0002000e224a'
                . '4eaefe9e224c4eaefe86204a4eaefe8cb9c06610224a4eaefe98204b4eae'
                . 'fd60702a4e7570ff4e75',
            ) . str_repeat("\0", 54);
            $guest = $machine->startHunk(self::codeHunk($code), 'PutMsg opaque message metadata');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, false], 'guest receiver')]
    #[TestWith([true, false], 'PHP receiver')]
    #[TestWith([true, true], 'PHP receiver with a pooled message')]
    public function testGuestPutMsgUsesTheStorageLifetimeAcrossSendAndReply(bool $nativeReceiver, bool $pooled): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            $ports = new \ReflectionProperty(Machine::class, 'ports')->getValue($machine);
            self::assertInstanceOf(Memory::class, $memory);
            self::assertInstanceOf(GuestPorts::class, $ports);
            // The allocator owns the reply port and message bytes. A
            // separate sender hands over the pointer and exits immediately.
            // The pooled variant keeps a second allocation in the puddle.
            $ownerCode = pack('H*', $pooled
                ? '2c7800044eaefd66264042ab001021c0060470014840223c000001007440'
                . 'd4424eaefd482a40204d70184eaefd3c284021c00600294b000e397c0018'
                . '0012297c734d73670014204d70204eaefd3c70014eaefec2204b4eaefe8c'
                . 'b9c06620204d224c70184eaefd3670014eaefec2204d4eaefd42204b4eae'
                . 'fd60702a4e7570ff4e75'
                : '2c7800044eaefd66264042ab001021c006047040720148414eaeff3a2840'
                . '21c00600294b000e397c00180012297c734d7367001470014eaefec2204b'
                . '4eaefe8cb9c06612224c70404eaeff2e204b4eaefd60702a4e7570ff4e75',
            );
            $owner = $machine->startHunk(self::codeHunk($ownerCode), 'shared message allocation and reply port');
            $exec->run();
            $address = $memory->readLong(0x600);
            $reply = $ports->resolve($memory->readLong(0x604));
            self::assertInstanceOf(MsgPort::class, $reply);
            $receiver = null;
            if ($nativeReceiver) {
                $exec->ports->addPort(new MsgPort('foreign.port', action: PortAction::Ignore));
            } else {
                $receiverCode = pack(
                    'H*',
                    '2c7800044eaefd66264042ab001043fa00362749000a224b4eaefe9e7001'
                    . '4eaefec2204b4eaefe8c4a80671622404eaefe86224b4eaefe98204b4eae'
                    . 'fd60702a4e7570ff4e75666f726569676e2e706f72740000',
                );
                $receiver = $machine->startHunk(self::codeHunk($receiverCode), 'shared message receiver');
                $exec->run();
            }
            $port = $exec->ports->findPort('foreign.port');
            self::assertInstanceOf(MsgPort::class, $port);
            $sendCode = pack('H*', '2c78000443fa001c4eaefe7a4a80670e2040227806004eaefe92702a4e7570ff4e75666f726569676e2e706f72740000');
            $sender = $machine->startHunk(self::codeHunk($sendCode), 'shared message sender');
            $exec->run();
            self::assertSame(42, $machine->exitCode($sender));
            $message = $port->first();
            self::assertInstanceOf(GuestMessage::class, $message);
            self::assertSame($address, $message->guestAddress());
            self::assertSame('sMsg', $message->payload);

            if ($receiver !== null) {
                $exec->signal($receiver, 1);
                $exec->run();
                self::assertSame(42, $machine->exitCode($receiver));
            } else {
                self::assertSame($message, $exec->ports->getMsg($port));
                $exec->ports->replyMsg($message);
            }
            self::assertSame($message, $reply->first());
            $exec->signal($owner, 1);
            $exec->run();
            self::assertNull($ports->message($address));
            self::assertNull($message->replyPort);
            self::assertSame('sMsg', $message->payload);
            if ($pooled) {
                self::assertNotNull($memory->blockContaining($address, 24));
                $exec->signal($owner, 1);
                $exec->run();
            }
            self::assertSame(42, $machine->exitCode($owner));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPutMsgCanReplyAndReuseAStaticRamMessageThroughPhp(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            $ports = new \ReflectionProperty(Machine::class, 'ports')->getValue($machine);
            self::assertInstanceOf(Memory::class, $memory);
            self::assertInstanceOf(GuestPorts::class, $ports);
            $port = new MsgPort('foreign.port', action: PortAction::Ignore);
            $exec->ports->addPort($port);
            // The reply task owns its reply port and places the message
            // in fixed RAM. It changes the payload and length between replies.
            $replyCode = pack(
                'H*',
                '2c7800044eaefd66264042ab001021c00604287c0010000021cc0600294b'
                . '000e397c00180012297c734d7367001470014eaefec2204b4eaefe8cb9c0'
                . '6630397c001c0012297c6e6578740014297c70617373001870014eaefec2'
                . '204b4eaefe8cb9c0660a204b4eaefd60702a4e7570ff4e75',
            );
            $replyTask = $machine->startHunk(self::codeHunk($replyCode), 'static message reply task');
            $exec->run();
            $address = $memory->readLong(0x600);
            $replyPortAddress = $memory->readLong(0x604);
            $reply = $ports->resolve($replyPortAddress);
            self::assertInstanceOf(MsgPort::class, $reply);
            self::assertNull($memory->blockContaining($address, 28));
            $sendCode = pack('H*', '2c78000443fa001c4eaefe7a4a80670e2040227806004eaefe92702a4e7570ff4e75666f726569676e2e706f72740000');
            $previous = null;
            foreach (['sMsg', 'nextpass'] as $payload) {
                $sender = $machine->startHunk(self::codeHunk($sendCode), 'static message sender');
                $exec->run();
                self::assertSame(42, $machine->exitCode($sender));
                $message = $exec->ports->getMsg($port);
                self::assertInstanceOf(GuestMessage::class, $message);
                self::assertSame($address, $message->guestAddress());
                self::assertSame($payload, $message->payload);
                self::assertNotSame($previous, $message);
                $exec->ports->replyMsg($message);
                self::assertSame($message, $reply->first());
                $exec->signal($replyTask, 1);
                $exec->run();
                self::assertNull($ports->message($address));
                self::assertNull($message->replyPort);
                self::assertSame($payload, $message->payload);
                $previous = $message;
            }
            self::assertSame(42, $machine->exitCode($replyTask));
            self::assertNull($memory->blockContaining($address, 28));
            self::assertSame($replyPortAddress, $memory->readLong($address + 14));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPutMsgSignalsThroughTheCallersExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Only the alternate ExecBase has the Signal hook. It sees the
            // linked message and the alternate nesting bytes.
            $code = pack(
                'H*',
                '2c7800042a4e4eadfd66264049fa00a44dec014441fa00503d7c4ef9febc2d48'
                . 'febe3d7cffff0126177c0007000f276d0114001045fa0068204b224a4eadfe92'
                . '0c870000002a661a0c6effff012666120c6dffff0126660ab5eb00146604702a'
                . '4e7570ff4e75b3ed011466300c800000008066280c810000008066200c6eff00'
                . '012666180c6dffff012666100c2a000500086608b5eb001466027e2a4e75',
            ) . str_repeat("\0", 644);
            $guest = $machine->startHunk(self::codeHunk($code), 'PutMsg alternate Signal vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestReplyMsgSignalsThroughTheCallersExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Only the alternate ExecBase has the Signal hook. It checks
            // that the reply is queued and only its nesting bytes changed.
            $code = pack(
                'H*',
                '2c7800042a4e4eadfd6626404dfa01e641fa00523d7c4ef9febc2d48febe3d7c'
                . 'ffff0126177c0007000f276d0114001045fa006a254b000e224a4eadfe86'
                . '0c870000002a661a0c6effff012666120c6dffff0126660ab5eb00146604702a'
                . '4e7570ff4e75b3ed011466f60c800000008066ee0c810000008066e60c6eff00'
                . '012666de0c6dffff012666d60c2a0007000866ceb5eb001466c87e2a4e75',
            ) . str_repeat("\0", 664);
            $guest = $machine->startHunk(self::codeHunk($code), 'ReplyMsg alternate Signal vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPutMsgAndReplyMsgCallPatchedSignalAfterQueueing(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Both deliveries publish their type and list links before calling the Signal
            // patch with task switching forbidden and interrupts enabled. The patch can
            // suppress the signal by returning without chaining.
            $code = pack(
                'H*',
                '2c7800044eaefd664a806700008a264049fa00c4294b000e7800182b000f'
                . '7a0009c5224e307cfebc45fa0070200a4eaefe5c7c05204b224c4eaefe92'
                . '2e3a00940c8700000001664e204b4eaefe8cb08c66447c07224c4eaefe86'
                . '2e3a00760c87000000026630204b4eaefe8cb08c6626206e01142028001a'
                . 'c085661a0c2e00ff012666120c2e00ff0127660a204b4eaefd6070004e75'
                . '70ff4e75b3ee01146626b08566220c2e00ff0126661a4a2e01276614b9eb'
                . '0014660ebc2c0008660841fa001252904e7541fa000a20bcffffffff4e75'
                . '000000000000000000000000000000000000000000000014',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest port with patched Signal');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([1], 'PA_SOFTINT calls patched Cause')]
    #[TestWith([3], 'action 3 invokes the port callback')]
    public function testGuestMessageDeliveryUsesTheCurrentPortAction(int $action): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Change the port action after registration. The Cause patch and the direct
            // callback each check their entry registers, interrupt nesting and queued message.
            $code = pack(
                'H*',
                '2c78000447fa00bc49fa00da4bfa0068103a00fc0c0000016610224e307c'
                . 'ff4c200d4eaefe5c4bfa00d0224b4eaefe9e177a00dc000e274d0010204b'
                . '224c4eaefe92203a007a0c800000000166240c2e00ff0126661c0c2e00ff'
                . '01276614204b4eaefe8cb08c660a224b4eaefe9870004e7570ff4e75103a'
                . '00960c0000016606b3cd662e6008b3cb6628b1cd66244a2e0126661e0c2e'
                . '00ff01276616b9eb001466100c2c00050008660841fa001252904e7541fa'
                . '000a20bcffffffff4e750000000000000000000000000000000000000200'
                . '000000000000000000000000000000000000000000000000000000000000'
                . '000000000000001400000000000000000000000000000000000000000000'
                . sprintf('%02x', $action),
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest port action');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|3 $action */
    #[TestWith([0], 'patched Signal')]
    #[TestWith([1], 'patched Cause')]
    #[TestWith([3], 'direct port callback')]
    public function testGuestDeliveryExposesTheAppendRegistersToPortActions(int $action): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Append behind an existing message. Check the registers, flags and
            // interrupt nesting at the callback, then verify the message stayed queued.
            // The callback captures D0 with EXG so it preserves flags and A5.
            $code = pack(
                'H*',
                '2c7800044eaefd664a806760264049fa00ec4bfa00fc42ab0010204b'
                . '224c4eaefe9245fa004c2d4aff4e2d4afebe274a0010177c000b000f'
                . '7600163a00e91743000e204b224d4eaefe924eaefdf04a0367080c80'
                . '000000186612bbd4660e41fa00c40c1000016604702a4e7570ff4e75'
                . 'c1444eaefdf045fafff84a03674ab28a667245eb0018220a0281ffff'
                . '00008243b88166604a2e0126665a45faffd40c03000166120c800000'
                . '00146648b1cc6644b3ca673a603e0c80000000106636b1ca6632b3cb'
                . '6728602c0c800000001066240c2e00ff0126661c0c44080066160c81'
                . '00000800660eb1cc660ab3ca660641fa0034521044fc00074e754e71',
            ) . str_repeat("\0", 41) . chr($action);
            $guest = $machine->startHunk(self::codeHunk($code), 'guest port append registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDeliveryReturnsTheAppendRegistersForIgnoredMessages(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // PutMsg appends with no signal target. ReplyMsg appends behind it
            // with a target and PA_IGNORE. Check the registers, flags and links.
            $code = pack(
                'H*',
                '2c7800044eaefd664a80670000a0264049fa009e4bfa00ae42ab0010'
                . '204b224c4eaefe9224404eaefdf00c8000000018667ab3cb667643eb'
                . '0018b5c9666e4a81666a43eb0014b1c966620c2c00050008665a177c'
                . '0002000e277c1234567800102b4b000e224d4eaefe8624404eaefdf0'
                . '0c80000000186634b3cb663043eb001820090280ffff000000400002'
                . 'b5c0661c0c81123456786614b1cc66100c2d000700086608bbd46604'
                . '702a4e7570ff4e75',
            ) . str_repeat("\0", 40);
            $guest = $machine->startHunk(self::codeHunk($code), 'ignored guest delivery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestReplyMsgResumesThePredecessorWriteAfterPublishingTheType(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The final append write faults after the reply type and the
            // other links are visible. The handler repairs the predecessor.
            $code = pack(
                'H*',
                '2c78000441fa005e21c800084eaefd66264045eb001449fa008042ab0010'
                . '257c004000000008294b000e224c4eaefe86b1ca662cb3cb6628b9d26624'
                . 'b9ea0008661e0c6effff012666160c8600000001660e204b4eaefe8cb08c'
                . '6604702a4e7570ff4e754a2e0126662c0c2c000700086624b9ea0008661e'
                . '41ea0004b1d466160cac004000000004660c294a0004204a7c01508f4e734afc',
            ) . str_repeat("\0", 20);
            $guest = $machine->startHunk(self::codeHunk($code), 'ReplyMsg predecessor write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestReplyMsgResumesTheReplyPortRead(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler sees the reply type already in D0 but D1 unchanged,
            // then repairs A1 to a message with no reply port.
            $code = pack(
                'H*',
                '2c78000441fa004621c8000849fa0058227c00400000223c102030407c00'
                . '4eaefe8667240c8000000007661c4a816618b1c166140c8600000001660c'
                . '0c2c000600086604702a4e7570ff4e750c800000000766100c8110203040'
                . '6608224c5286508f4e734afc',
            ) . str_repeat("\0", 20);
            $guest = $machine->startHunk(self::codeHunk($code), 'ReplyMsg destination read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testReplyMsgWithoutAPortReturnsTheFreeMessageRegisters(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A header without a destination becomes NT_FREEMSG. Read the
            // returned registers and condition codes before checking the type.
            $code = pack(
                'H*',
                '2c78000447fa0044224b204b70ff72ff44fc001f4eaefe8628404eaefdf0'
                . '0c80000000106620b8fc0007661a4a816616b0fc00006610b3cb660c0c2b'
                . '000600086604702a4e7570ff4e75',
            ) . str_repeat("\0", 20);
            $guest = $machine->startHunk(self::codeHunk($code), 'ReplyMsg without a destination');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCanReplyDirectlyWithAHeaderOnlyMessage(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Reply directly with and without a destination. Then reuse the same
            // header with PutMsg and GetMsg, leaving mn_Length at zero throughout.
            $code = pack(
                'H*',
                '2c78000449fa0076224c4eaefe860c2c0006000866624eaefd664a80675a'
                . '2640294b000e224c4eaefe860c2c000700086646204b4eaefe8cb08c663c'
                . '204b224c4eaefe920c2c00050008662c204b4eaefe8cb08c662242ac000e'
                . '224c4eaefe860c2c0006000866104a6c0012660a204b4eaefd6070004e75'
                . '70ff4e750000000000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest header-only message');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCanFreeAndReallocateItsOnlyHeapBlock(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, memorySize: 0x40A8);
            // AllocMem(8, MEMF_PUBLIC | MEMF_CLEAR), write a long, FreeMem(), then repeat
            // the allocation and return success only if the block is zeroed.
            $binary = pack(
                'H*',
                '000003f30000000000000001000000000000000000000010000003e90000'
                . '00102c7800047008223c000100014eaeff3a4a806728224022bc10203040'
                . '70084eaeff2e7008223c000100014eaeff3a4a80670a22404a9166047000'
                . '4e7570014e75000003f2',
            );
            $guest = $machine->startHunk($binary, '68k');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRunnerUsesTheDefaultJitForAHotLoop(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 16);
            // ADDQ.L and DBF form the translated loop. The guest then returns through Exec's stub.
            $code = pack('n*', 0x7000, 0x723F, 0x5280, 0x51C9, 0xFFFC, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'translated register loop');

            $exec->run();

            self::assertSame(64, $machine->exitCode($guest));
            $engine = new \ReflectionProperty(Machine::class, 'interpreter')->getValue($machine);
            self::assertInstanceOf(Interpreter::class, $engine);
            self::assertTrue(self::hasCompiledTranslation($engine));
        } finally {
            $exec->shutdown();
        }
    }

    public function testBridgeCodeUsesAnUnmappedSpanAndStopsOnlyAtHostCalls(): void
    {
        $exec = new Exec();
        try {
            $this->machine($exec); // Load the CPU dependency.
            $romImages = [0xFFFFF000 => str_repeat("\xAB", 0x1000)];
            $memory = new InterpreterBus(0x6000, $romImages);
            $base = $memory->installBridgeCode(pack('n*', 0x7029, 0x4E71, 0x5280, 0x4E75), [2]);

            self::assertGreaterThanOrEqual(0x6000, $base);
            self::assertLessThanOrEqual(0xFFFFF000, $base + 8);
            self::assertFalse($memory->isRamRange($base, 8));
            self::assertFalse($memory->isRomRange($base, 8));
            self::assertSame($romImages, $memory->romImages());
            self::assertSame(0xABAB, $memory->readWord(0xFFFFF000));
            self::assertSame(0x70294E71, $memory->readLong($base));
            self::assertSame(0x29, $memory->readByte($base + 1));
            self::assertSame(0x7029, $memory->peekInstructionWord($base));
            self::assertNull($memory->peekInstructionWord($base + 2));
            try {
                $memory->writeWord($base, 0);
                self::fail('Guest code modified the bridge image');
            } catch (\PHPExec\M68k\BusFault) {
                self::assertSame(0x7029, $memory->readWord($base));
            }

            $memory->writeLong(0x5000, GuestExec::RETURN_PC);
            $cpu = new Interpreter($memory);
            $cpu->restore(['pc' => $base, 'a7' => 0x5000]);
            $cpu->runBatch(10);
            self::assertSame(41, $cpu->getRegister('d0'));
            self::assertSame($base + 2, $cpu->getPC());

            $cpu->step();
            $cpu->runBatch(10);
            self::assertSame(42, $cpu->getRegister('d0'));
            self::assertSame(GuestExec::RETURN_PC, $cpu->getPC());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestJitReconfiguresMappedRomWhenTheBusChanges(): void
    {
        $exec = new Exec();
        try {
            $this->machine($exec); // Load the CPU dependency.
            $memory = new InterpreterBus(romImages: [0x400000 => pack('n*', 0x5280, 0x51C9, 0xFFFC, 0x4E75)]);
            $memory->writeLong(0x6000, GuestExec::RETURN_PC);
            $cpu = new Interpreter($memory);
            $registers = ['pc' => 0x400000, 'a7' => 0x6000, 'd1' => 7];
            $cpu->restore($registers);
            $cpu->runBatch(100);
            self::assertSame(8, $cpu->getRegister('d0'));
            self::assertTrue(self::hasCompiledTranslation($cpu));

            $memory = new InterpreterBus(romImages: [0x500000 => pack('n*', 0x5480, 0x51C9, 0xFFFC, 0x4E75)]);
            $memory->writeLong(0x6000, GuestExec::RETURN_PC);
            $cpu->resetMemory($memory);
            self::assertFalse(self::hasCompiledTranslation($cpu));
            $cpu->restore(array_replace($registers, ['pc' => 0x500000]));
            $cpu->runBatch(100);
            self::assertSame(16, $cpu->getRegister('d0'));
            self::assertTrue(self::hasCompiledTranslation($cpu));
        } finally {
            $exec->shutdown();
        }
    }

    private static function hasCompiledTranslation(Interpreter $engine): bool
    {
        $cpu = new \ReflectionClass($engine);
        $cache = $engine;
        $entryProperty = 'aTranslations';
        if ($cpu->hasProperty('oInstructionCache')) {
            $cache = $cpu->getProperty('oInstructionCache')->getValue($engine);
            self::assertIsObject($cache);
            $entryProperty = 'aEntries';
        }
        /** @var array<int, array{code: \Closure|false|null}> $entries */
        $entries = new \ReflectionProperty($cache, $entryProperty)->getValue($cache);

        return array_any($entries, static fn(array $entry): bool => $entry['code'] instanceof \Closure);
    }

    public function testGuestJitInvalidatesAHotLoopWhenItsCodeChanges(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first loop adds one per iteration. The guest rewrites it to add two.
            $code = pack(
                'H*',
                '70007203611c0c8000000004661041fa001230bc5480700072036106'
                . '4e7570ff4e75528051c9fffc4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'rewrite a translated loop');

            $exec->run();

            self::assertSame(8, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestJitStopsBeforeTheInstructionAfterAnInterruptRequest(): void
    {
        $exec = new Exec();
        try {
            $this->machine($exec); // Load the CPU dependency.
            $memory = new InterpreterBus(0xE00000);
            $memory->connectInterrupts(new GuestInterrupts($memory));
            $cpu = new Interpreter($memory);
            $request = GuestInterrupts::CUSTOM_BASE + 0x9C;
            $memory->write($request, pack('n', 0x8001));
            $memory->writeWord($request - 2, 0x8002);
            $memory->write(0x4000, pack('n*', 0x5250, 0x51C9, 0xFFFC, 0x4E75));
            $memory->writeLong(0x5000, GuestExec::RETURN_PC);
            $registers = ['pc' => 0x4000, 'a0' => 0x4100, 'a7' => 0x5000, 'd1' => 7];
            $cpu->restore($registers);
            $cpu->runBatch(100);
            self::assertSame(8, $memory->readWord(0x4100));

            // Reuse the compiled ADDQ.W (A0) with A0 pointing at INTREQ.
            $cpu->restore(array_replace($registers, ['a0' => $request]));
            $cpu->runBatch(100);

            self::assertSame(0x4002, $cpu->getPC());
            self::assertSame(7, $cpu->getRegister('d1'));
            self::assertTrue($memory->interruptPending(0));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestJitReportsTheFaultingBusInstruction(): void
    {
        $exec = new Exec();
        try {
            $this->machine($exec); // Load the CPU dependency.
            $memory = new InterpreterBus();
            $cpu = new Interpreter($memory);
            $memory->write(0x4000, pack('n*', 0x5250, 0x51C9, 0xFFFC, 0x4E75));
            $memory->writeLong(0x5000, GuestExec::RETURN_PC);
            $registers = ['pc' => 0x4000, 'a0' => 0x4100, 'a7' => 0x5000, 'd1' => 7];
            $cpu->restore($registers);
            $cpu->runBatch(100);
            self::assertSame(8, $memory->readWord(0x4100));

            $cpu->restore(array_replace($registers, ['a0' => 0xD00000]));
            $cpu->runBatch(100);

            self::assertSame(2, $cpu->exceptionVector());
            self::assertSame(0x4000, $cpu->getPC());
            self::assertSame(pack('nNn', 0x11, 0xD00000, 0x5250), $cpu->busFaultPrefix());
        } finally {
            $exec->shutdown();
        }
    }

    public function testBlockedGuestsShareTheInterpreterAndRetainTheirOwnRegisters(): void
    {
        $exec = new Exec();
        try {
            gc_collect_cycles();
            $before = memory_get_usage();
            $machine = $this->machine($exec, memorySize: 0x10000);
            $guests = [];
            for ($value = 1; $value <= 4; ++$value) {
                // MOVEA.L $4.W,A6 / MOVEQ #value,D2 / MOVEQ #32,D0 / Wait() / ADD.L D2,D0 / RTS.
                $code = pack('n*', 0x2C78, 4, 0x7400 | $value, 0x7020, 0x4EAE, 0xFEC2, 0xD082, 0x4E75);
                $guests[$value] = $machine->startHunk(self::codeHunk($code), "guest {$value}");
            }
            $exec->run();

            self::assertLessThan(40 * 1024 * 1024, memory_get_usage() - $before);
            foreach ($guests as $guest) {
                self::assertSame(TaskState::Waiting, $guest->state);
                $exec->signal($guest, 32);
            }
            $exec->run();

            foreach ($guests as $value => $guest) {
                self::assertSame(32 + $value, $machine->exitCode($guest));
            }
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCanAccessAnUnalignedLongwordAboveSixteenMebibytes(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, memorySize: 0x1001000);
            // Write the odd-address long without aliasing SysBase. Read it back using
            // code at $01000800, whose low 24 bits happen to be the task return stub.
            $code = pack(
                'H*',
                '2c78000423fc1122334401000005bdf80004661c23fc2039010001000800'
                . '23fc00054e75010008044eb9010008004e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'unaligned high address');

            $exec->run();

            self::assertSame(0x11223344, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /**
     * @param array{int, int, int, int, int, int, int} $request size, flags, D0, D1, A0, A1 and CCR
     */
    #[TestWith([[5, 0x20, 64, 8, 0, 64, 0x10]], 'split a chunk in the first eligible header')]
    #[TestWith([[9, 0x20, 64, 0x80000040, 0, 64, 0x10]], 'take an entire chunk')]
    #[TestWith([[24, 0x20, 128, 40, 32, 128, 0x10]], 'skip a fragmented region')]
    #[TestWith([[8, 0x40, 128, 56, 32, 128, 0x10]], 'skip a header with the wrong attributes')]
    #[TestWith([[80, 0x20, -1, 0x20, -2, -1, 0x14]], 'exhaustion returns the current task')]
    #[TestWith([[0, 0x20, -1, 0x20, -2, -1, 0x14]], 'zero length reports failure for the current task')]
    #[TestWith([[9, 0x10020, 64, 0, 80, 64, 0]], 'clear the block after the pending Schedule')]
    #[TestWith([[5, 0x40020, 104, 8, -3, 96, 0x10]], 'reverse allocation picks the last fitting chunk in the first eligible header')]
    public function testGuestAllocMemSearchesTheVisibleHeadersAndReturnsTheV40Registers(array $request): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Both MemHeaders are built and linked by the guest. Expected pointers
            // are offsets from the first header, except for sentinel or null values.
            // The Schedule patch inspects the active allocator registers and uncleared data.
            $code = pack(
                'H*',
                '2c78000449fa02d247fa020e4beb004045eb0080274d0010274d001427'
                . '4a0018274a0030274a003441ea004027480038277c00000040003c277c'
                . '00000020001c377c0020000e377c0060002e257c00000040000445ed00'
                . '202a8a70102b400004254000042b7c1234567800082b7c23456789000c'
                . '2b7c3456789a001041ee014243eb00204eaeff1041ee0142224b4eaeff'
                . '1045fa017c24aeffd845fa01162d4affd8222c00040801001067063d7c'
                . '80000124207c10203040227c20304050243c11223344263c5566778820'
                . '1444fc00104eaeff3a48e780004eaefdf02800201fb8ac0018660000b8'
                . '0c8211223344660000b20c8355667788660000a8282c00086b04d88b60'
                . '027800b0846600009a282c000c6a0802847fffffffd88bb28466000082'
                . '282c00106a240c84ffffffff6608283c1020304060160c84fffffffd66'
                . '047800600a246e0114280a6002d88bb1c46650282c00146a08283c2030'
                . '40506002d88bb3c4663c282c000408040010672a183a00a20c04000166'
                . '304a9566304aad0004662a4aad000866244aad000c661e0cad3456789a'
                . '00106614702a4e7570014e7570024e7570034e7570044e7570054e752f'
                . '0d4beb00400c2e00ff01276642b08d663eb28d663ab1cb6636b3cd6632'
                . 'b4ac0004662cb69466280cad123456780008661e0cad23456789000c66'
                . '140cab00000010001c660a2f0a45fa00185212245f2a5f2f3a000a4e75'
                . '4e714e714e71',
            ) . str_repeat("\0", 200) . pack('N*', ...$request);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory allocation from the visible MemList');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocMemReportsNoFreeStoreInTheProcessRecord(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Start a higher-priority child with a Process record, then request
            // unavailable memory with MEMF_NO_EXPUNGE from that child.
            $code = pack(
                'H*',
                '2c78000443fa0082337c0d05000841fa01402348003a41fa0338234800'
                . '362348003e41e9004e2348004a41e9004a2348005245fa000e97cb4eae'
                . 'fee6203a00464e752c78000447fa004049fa0038277c00000063009470'
                . '08223c800000204eaeff3a4a806618b1cb66140c8100000067660cb2ab'
                . '00946606702a28804e7570ff28804e75',
            ) . str_repeat("\0", 716);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory exhaustion in a guest process');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocMemResumesTheResultWriteForTheProcessAtLiveA6(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The alternate ExecBase has an empty MemList and a process whose
            // result field lies beyond RAM. Repair only the live store address.
            $code = pack(
                'H*',
                '2a780004266dff3c49fa013a41fa009a29480142197c00020127297c'
                . '001fff80011413fc000d001fff8841fa004e21c8000845fa00782c4c'
                . '7e007008223c800000014e934a80662e0c810000006766260c870000'
                . '0001661e0caa00000067009466140c2c00020127660c0c2d00ff0127'
                . '6604702a4e7570ff4e750caf002000140002661c0c6f214100066614'
                . '0c2c00020127660c0c810000006766047e0160027efe204a508f4e73',
            ) . str_repeat("\0", 4 + 152 + 0x14E);
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocMem writes the error to the process at live A6');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAllocMemCanAllocateFastMemoryFromTheTop(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, memorySize: 0x10000);
            // MOVEA.L $4.W,A6 / MOVEQ #16,D0 / MOVE.L #MEMF_FAST|MEMF_REVERSE,D1 / AllocMem() / RTS.
            $code = pack('n*', 0x2C78, 4, 0x7010, 0x223C, 4, 4, 0x4EAE, 0xFF3A, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'reverse allocation');

            $exec->run();

            self::assertSame(0xFFF0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2|3 $mode */
    #[TestWith([0], 'patched AllocAbs redirects a reverse allocation')]
    #[TestWith([1], 'low-memory retry uses patched AllocAbs')]
    #[TestWith([2], 'patched AllocAbs declines a no-expunge request')]
    #[TestWith([3], 'pending scheduling runs before clearing the allocation')]
    public function testReverseAllocMemUsesTheCurrentAllocAbsVector(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, memorySize: 0x10000);
            // The patch checks the proposed high address and allocator registers.
            // A redirected allocation must clear the returned span and its padding.
            $code = pack(
                'H*',
                '2c78000449fa01bc28aeff367c001c3a01d40c0600016636227c0000ff'
                . 'e070204eaeff344a8067000106720248414eaeff2872004eaeff3a4a80'
                . '670000f243fa018e41fa0152234800124eaefcfa0c060003660e296eff'
                . 'd8000641fa014e2d48ffd823fcffffffff0000ffe823fcffffffff0000'
                . 'ffec23fc2468ace00000fffc41fa00b02d48ff36223c000500040c0600'
                . '02660408c1001f243c11223344263c55667788700b4eaeff3a0c2c0001'
                . '0004667c0c821122334466740c8355667788666c0c2e00ff0127666412'
                . '2c00050c06000166080c010001665460044a01664e0c060002671a0c80'
                . '0000ffe066404ab90000ffe866384ab90000ffec663060104a80662a0c'
                . 'b9ffffffff0000ffec661e0cb92468ace00000fffc66120c0600036608'
                . '0c2c0001000a6604702a4e7570fe4e75522c0004b3fc0000fff066f0b1'
                . 'ee014266eab2a8001066e40c800000000b66dc0c830000000b66d44a2e'
                . '01276bce0c06000267240c820005000466c00c060003660c48e7c0c04e'
                . 'aeffd04cdf0303227c0000ffe020544ed00c8280050004669c70004e75'
                . '522c0005227c0000ffe070204eaeff2e70ff4e750cb9ffffffff0000ff'
                . 'e86606197c0001000a2f2c00064e75',
            ) . str_repeat("\0", 34) . chr($mode) . "\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'reverse allocation through AllocAbs');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testReverseAllocMemClearsTheAddressReturnedByAllocAbsEvenWhenZero(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A patched reverse AllocAbs returns zero. V40 still runs CLEAR on
            // that address before reporting failure. Restore $4 on return.
            $code = pack(
                'H*',
                '2c78000441fa00302d48ff3621fc1122334400007008223c80050001'
                . '4eaeff3a21ce00044a80660a4ab800006604702a4e7570ff4e7570004e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'reverse allocation clears the returned zero address');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'AllocAbs sees the original request')]
    #[TestWith([true], 'AllocMem honours changes to the saved request')]
    public function testAllocMemKeepsTheRequestOnTheStackDuringAllocAbs(bool $change): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, memorySize: 0x10000);
            // AllocAbs checks the saved request and can replace it before returning failure.
            $code = pack(
                'H*',
                '2c78000445fa00b224aeff3641fa005e2d48ff3643fa00a641fa0088'
                . '234800124eaefcfa72044eaeff2828007018223c800400054eaeff3a'
                . '4a80672c284072044eaeff289880701841fa00884a1067027010b880'
                . '6612224c4eaeff2e43fa005e4eaefcf4702a4e7570ff4e750caf0000'
                . '0018001066220caf800400050014661841fa00504a1067142f7c0000'
                . '001000102f7c00000005001470004e75207a001a4ed00c9000000010'
                . '66ee0ca800000005000466e470ff4e75',
            ) . str_repeat("\0", 26) . ($change ? "\1" : "\0") . "\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocMem request visible to AllocAbs');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([624, 0, 0, 0, 0, 0xFFFF, 0xFFFF, 0x14], 'zero bytes')]
    #[TestWith([624, 3, 0, 0, 3, 0x3FFFF, 0xFFFF, 0x18], 'short byte copy')]
    #[TestWith([624, 12, 0, 0, 12, 0x2FFFF, 0, 4], 'first longword copy')]
    #[TestWith([624, 13, 1, 1, 13, 0x2FFFF, 0, 4], 'leading byte and longwords')]
    #[TestWith([624, 13, 0, 1, 13, 0xDFFFF, 0xFFFF, 0x118], 'odd destination')]
    #[TestWith([624, 13, 1, 0, 13, 0xCFFFF, 0xFFFF, 0x108], 'odd source and even destination')]
    #[TestWith([624, 119, 0, 0, 119, 0xFFFF, 0xFFFF, 8], 'longwords and trailing bytes')]
    #[TestWith([624, 120, 0, 0, 120, 0x5FFFF, 0, 4], 'blocks and longwords')]
    #[TestWith([624, 145, 0, 0, 145, 0xFFFF, 0xFFFF, 8], 'blocks and trailing byte')]
    #[TestWith([624, 65536, 0, 0, 65536, 0xFFFF, 0x1FFFF, 4], 'high word in the residual counter')]
    #[TestWith([624, 65537, 0, 1, 65537, 0x1FFFF, 0xFFFF, 0x118], 'byte copy crosses a 16-bit count')]
    #[TestWith([630, 3, 0, 0, 0, 0, 0, 0x14], 'quick with no complete longword')]
    #[TestWith([630, 13, 1, 1, 12, 0x2FFFF, 0, 4], 'quick uses complete longwords')]
    #[TestWith([630, 144, 0, 0, 144, 0, 0, 4], 'quick uses whole blocks')]
    #[TestWith([630, 65536, 0, 0, 65536, 0x3FFFF, 0, 4], 'large quick copy')]
    public function testGuestMemoryCopyReturnsTheV40RegistersAndFlags(
        int $vector,
        int $length,
        int $sourceOffset,
        int $destinationOffset,
        int $copied,
        int $d0,
        int $d1,
        int $flags,
    ): void {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The high byte of flags selects whether D1 retains the destination's high word.
            $width = ($length + 7) & ~1;
            $code = pack(
                'H*',
                '2c78000449fa00a045ec001c264ad7ec0018d4ec0002d6ec00043414'
                . '204a224b202c0008223c1234abcd44fc001b4eb6200048e780004eae'
                . 'fdf028004cdf00017e01b0ac0010665a262c00144a2c0006670a2a0b'
                . '0285ffff00008685b28366427e02b82c0007663a7e03262c000c4bf2'
                . '3800b1cd662c4bf33800b3cd66247e044a15661e4a6c000467064a2b'
                . 'ffff66124a83670a0c1b00c36608538366f6702a4e7520074e75',
            ) . pack('n4N5', -$vector, $sourceOffset, $destinationOffset, $flags, $length, $copied, $d0, $d1, $width)
                . str_repeat("\xC3", $width) . str_repeat("\0", $width);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory copy results');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([624, 7, 1, '0000000000000000'], 'byte transfers')]
    #[TestWith([624, 16, 4, '0001020300010203000102030001020300010203'], 'longword transfers')]
    #[TestWith([630, 144, 4,
        '00010203000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f202122232425262728292a2b2c2d2e2f'
        . '2c2d2e2f3435363738393a3b3c3d3e3f404142434445464748494a4b4c4d4e4f505152535455565758595a5b5c5d5e5f'
        . '5c5d5e5f6465666768696a6b6c6d6e6f707172737475767778797a7b7c7d7e7f808182838485868788898a8b8c8d8e8f',
    ], '48-byte block transfers')]
    public function testGuestMemoryCopyUsesTheV40ForwardTransferWidths(int $vector, int $length, int $destination, string $prefix): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $initial = pack('C*', ...range(0, 159));
            $expected = pack('H*', $prefix) . substr($initial, $destination + $length);
            // Compare the entire resulting buffer, including bytes beyond the destination.
            $code = pack(
                'H*',
                '2c78000449fa003845ec000847ea00a0204a224ad0ec0002d2ec0004'
                . '34147000302c00064eb62000263c0000009fb70a660851cbfffa702a'
                . '4e7570ff4e75',
            ) . pack('n4', -$vector, 0, $destination, $length) . $initial . $expected;
            $guest = $machine->startHunk(self::codeHunk($code), 'overlapping memory copy');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([624, 12], 'CopyMem')]
    #[TestWith([630, 12], 'CopyMemQuick')]
    #[TestWith([630, 0], 'CopyMemQuick with no data')]
    public function testGuestMemoryCopyResumesSavingItsCounterAfterAStackFault(int $vector, int $length): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both buffers are mapped. The fault is in the counter save on
            // the user stack, which the handler restores before copying.
            $code = pack(
                'H*',
                '2c78000441fa005421c8000841fa005c43fa00647e00343a006a7000'
                . '303a0066487a000e264f2e7c004000004ef620000c8700000001661e'
                . '41fa003043fa00387000303a0040670a5340b308660851c8fffa702a'
                . '4e7570ff4e750c6f2f01000657c744074e63508f4e73',
            ) . 'abcdefgh0123' . str_repeat("\0", 12) . pack('n*', -$vector, $length);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover a memory copy counter save');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([624, 7, 0xABCDEF01, false], 'byte copy leaves the stack alone')]
    #[TestWith([624, 13, 1, false], 'CopyMem leaves the byte remainder')]
    #[TestWith([624, 121, 1, true], 'CopyMem leaves a saved register block')]
    #[TestWith([630, 0, 0, false], 'empty CopyMemQuick leaves its counter')]
    #[TestWith([630, 144, 0, true], 'CopyMemQuick leaves a saved register block')]
    public function testGuestMemoryCopyLeavesTheExpectedScratchStackContents(
        int $vector,
        int $length,
        int $counter,
        bool $block,
    ): void {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Compare the counter and saved register slots in the caller's stack.
            $code = pack(
                'H*',
                '2c78000441fa008c43fa01202f7cabcdef01fff82f7cabcdef01ffcc'
                . '7000303a01a4323a019e4cfa3cfc00404eb61000203a0194b0affff8'
                . '662c303a018e671841fa002843efffcc7209b388661851c9fffabdd1'
                . '6610600a0cafabcdef01ffcc6604702a4e7570ff4e75',
            ) . pack('N*', 2, 3, 4, 5, 6, 7, 0x102, 0x103, 0x104, 0x105)
                . str_repeat("\0", 304) . pack('nnNn', -$vector, $length, $counter, (int) $block);
            $guest = $machine->startHunk(self::codeHunk($code), 'Inspect a memory copy scratch frame');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestMemoryCopyReadsItsSavedCounterWhenTheSourceOverlapsTheFrame(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The one-longword source occupies the counter's stack slot.
            $code = pack(
                'H*',
                '2c78000441effff820bc1122334443fa001470044eaefd8a4aa16604702a'
                . '4e7570ff4e7500000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'CopyMemQuick reads its saved counter');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([624, 4, 0x1FFFFE, 2, 0, 0x12D8], 'short byte copy')]
    #[TestWith([624, 13, 0x200001, 0, 1, 0x12D8], 'leading byte')]
    #[TestWith([624, 13, 0x1FFFF4, 12, 0, 0x12D8], 'trailing byte')]
    #[TestWith([630, 16, 0x1FFFFC, 4, 0, 0x22D8], 'quick longword copy')]
    #[TestWith([630, 144, 0x1FFFC8, 48, 0, 0x4CD8], 'quick block copy')]
    public function testGuestMemoryCopyResumesAfterAReadBusFault(
        int $vector,
        int $length,
        int $source,
        int $completed,
        int $destinationOffset,
        int $opcode,
    ): void {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Check the bus frame and redirect the read before resuming the interrupted transfer.
            $code = pack(
                'H*',
                '2c78000441fa008a21c8000841f9001fffc8700d20fc1111111151c8'
                . 'fff849fa00d4205443fa0182d2ec000c202c00042c3caabbccdd2e0f'
                . '342c000e4eb62000bfc766480c86aabbccdd664049fa00a60c2c0001'
                . '0012663441fa014ed0ec000c302c0008322c000a924053406b0a0c18'
                . '0011661851c8fff853410c18005a660c51c9fff84a106604702a4e75'
                . '70ff4e7548e7802045fa005e4a2a001266460c6f00110008663e2012'
                . '0c80002000006508b0af000a662e600a0caf00200000000a6622302a'
                . '0010b06f000e6618157c0001001241fa003443fa00d0d2ea0008d2ea'
                . '000c600841faffa62f4800124cdf0401508f4e73',
            ) . pack('N2n5', $source, $length, $completed, $length, $destinationOffset, -$vector, $opcode)
                . "\0\0" . str_repeat("\x5a", 160) . str_repeat("\0", 162);
            $guest = $machine->startHunk(self::codeHunk($code), 'resume a memory copy after a bus fault');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([624, 4, 0x1FFFFE, 0x200000, 2, 2, 2, 0x12D8], 'byte write past RAM')]
    #[TestWith([630, 16, 0x1FFFFC, 0x200000, 4, 12, 4, 0x22D8], 'longword write past RAM')]
    #[TestWith([630, 8, 0x310000, 0x310000, 0, 8, 0, 0x22D8], 'longword write into ROM')]
    #[TestWith([630, 144, 0x1FFFB0, 0x200000, 80, 96, 0xFFFF, 0x48D1], 'partially written block')]
    public function testGuestMemoryCopyResumesAfterAWriteBusFault(
        int $vector,
        int $length,
        int $destination,
        int $faultAddress,
        int $completed,
        int $resumed,
        int $sourceOffset,
        int $opcode,
    ): void {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, romImages: [0x310000 => str_repeat("\x7d", 16)]);
            // A redirected block write repeats the interrupted MOVEM after its partial writes.
            $code = pack(
                'H*',
                '2c78000441fa008021c8000849fa00ca225441fa00da7000302c0008'
                . '2c3caabbccdd2e0f342c00104eb62000bfc766520c86aabbccdd664a'
                . '49fa009e0c2c00010014663e2054b1fc0031000066060c10007d662e'
                . '302c000a53406b0a0c18005a662051c8fff841fa0126302c000c5340'
                . '0c18005a660c51c8fff84a106604702a4e7570ff4e7548e7802045fa'
                . '004c4a2a001466340c6f00010008662c202a0004b0af000a6622302a'
                . '0012b06f000e6618157c0001001443fa00d6302a000e6b1041fa002c'
                . 'd0c0600841faffb82f4800124cdf0401508f4e73',
            ) . pack('N2n6', $destination, $faultAddress, $length, $completed, $resumed, $sourceOffset, -$vector, $opcode)
                . "\0\0" . str_repeat("\x5a", 160) . str_repeat("\0", 162);
            $guest = $machine->startHunk(self::codeHunk($code), 'resume a memory copy after a write bus fault');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestListMutationsExposeTheV40RegistersAndFlags(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Check the seven mutation vectors, including a tail sentinel and both empty ends.
            $code = pack(
                'H*',
                '2c78000441fa019045e80004208a42a800042148000847fa018c49fa01'
                . '964bfa01a07c01224b44fc001b4eaeff1024404eaefdf00c4000104e71'
                . '6600015643fa015ab1c96600014cb5c9660001467c0241fa0144224c4e'
                . 'aeff0ab1cb6600013445fa0138b5c06600012ab3cc660001247c0341fa'
                . '0122244b224d4eaeff16b1cc66000110b9c06600010ab5cb660001047c'
                . '04203c1122334444fc001b4eaeff0424404eaefdf00c4000104e716600'
                . '00e4b5fc11223344660000dab1cc660000d4b3cb660000ce7c0591c845'
                . 'fa00ce224d4eaeff16670000bc4a80660000b6b1cc660000b07c0641fa'
                . '00ae44fc001b4eaefefe24404eaefdf00c4000104e7166000092b5cb66'
                . '00008cb3cc660000867c0744fc001b4eaefef824404eaefdf04a406670'
                . 'b5cd666cb3cc6668b1ec000466627c08224b223c112233444eaefef2b1'
                . 'cc6650b9c0664c0c81112233006644b3cb66407c0941fa00404eaefefe'
                . 'b9c066324eaefef8b7c0662a44fc001b4eaefefe66204a80661c45e800'
                . '04b3ca661444fc001b4eaefef8660a4a806606b3c866027c2a20064e75',
            ) . str_repeat("\0", 56);
            $guest = $machine->startHunk(self::codeHunk($code), 'intrusive list registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFindNameExposesTheQueryAndCandidateCursorOnHitAndMiss(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Search a named node and an unnamed node for a match and an incomplete prefix.
            $code = pack(
                'H*',
                '2c78000449fa00a041ec0004288842ac0004294c000847fa009c41fa00'
                . 'b42748000a204c224b4eaeff0a204c43fa00944eaeff0a204c4bfa009e'
                . '224d247c1122334444fc001b4eaefeec48e780004eaefdf0281f0c8000'
                . '0000106646b7c46642b3cd663eb28d663ab5fc11223344663247fa0064'
                . 'b1cb662a204c4bfa0060224d44fc001b4eaefeec66184a806614b3cd66'
                . '10b28d660c47fa003bb1cb6604702a4e7570fe4e75',
            ) . str_repeat("\0", 42) . "hello\0hello\0he\0\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'list FindName registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFindNameCanContinueAfterATraceHandlerRepairsAListCycle(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The trace handler recognises the repeated successor read and
            // repairs the node's self link to point to the tail.
            $code = pack(
                'H*',
                '2c78000447fa004821cb002449fa005647fa005e43fa006845ec0004'
                . '288b268b7e004bfa00244eaeffe2204c4eaefeec4a8066100c870000'
                . '00016608b5d36604702a4e7570ff4e75005780004e73b7c06610b7ca'
                . '660c4bec0004268d528702577fff4e73',
            ) . str_repeat("\0", 26) . "name\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'Repair a live FindName scan');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2|3|4|5 $mode */
    #[TestWith([0], 'unmapped query byte')]
    #[TestWith([1], 'unmapped candidate byte')]
    #[TestWith([2], 'unmapped list head')]
    #[TestWith([3], 'unmapped query during protected FindPort')]
    #[TestWith([4], 'unmapped successor field')]
    #[TestWith([5], 'unmapped node name field')]
    public function testGuestListLookupResumesAfterABusFault(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Redirect the failed read and resume at the saved PC. Check the original query and A2 on return.
            $code = pack(
                'H*',
                '2c78000441fa00f621c8000841f9001ffffe30bc6e6141fa01cf7e00'
                . '1e1049fa01904bfa019a47fa01b82b4b000a0c070003671441ec0004'
                . '2888294c0008204c224d4eaeff0a600c1b7c0002000e224d4eaefe9e'
                . '204c224b247c112233440c07000167300c07000267340c070004670e'
                . '0c0700056710227c001ffffe602e28bc00400000601e227c001ffff8'
                . '22952889224b60102b7c001ffffe000a6006207c0040000028094eae'
                . 'feec600c28090c07000366f04eaefe7ab08d663cb3c46638b2846634'
                . 'b5fc11223344662c0c2e00ff0127662443fa01100c110001661a0c07'
                . '0003670a43fa00ffb1c9660c6006224d4eaefe98702a4e7570ff4e75'
                . '0c570011660000a241fa00e04a106600009810bc00010c070002673e'
                . '0c07000467520c07000567660caf002000000002660000760c6fb308'
                . '00066600006cb5cd660000660c07000366084a2e01276600005841'
                . 'fa0092224860560caf004000000002660000440c6f201200066600'
                . '003a244c603c0caf0040000000026600002a0c6f20120006660000'
                . '20244d60220caf002000020002660000100c6f4aaa000666000006'
                . '244d600841faff522f48000a508f4e73',
            ) . str_repeat("\0", 48) . "name\0\0\0" . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'resume a list lookup after a bus fault');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0x188, 354, 390, 360], 'ports')]
    #[TestWith([0x150, 486, 498, 492], 'resources')]
    #[TestWith([0x214, 600, 594, 606], 'semaphores')]
    public function testGuestPublicListsUseTheStockListOperationsAndPermit(int $list, int $add, int $find, int $remove): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Patch the underlying public vectors. The protected operations use their stock
            // implementations and expose the list registers and Permit flags on return.
            // Schedule must see each operation's result when attention is pending.
            $code = pack(
                'H*',
                '2c78000449fa0336341447f6200045fa02ea4bfa02d641fa02c02548'
                . '000a157c007e0008157c00f90009157c0002000e0c5401886608257c'
                . '1122334400142b6eff78000441fa024a2d48ff782d48ff062d48fef4'
                . '2d48feee7e01342c0002223c12345678224a4eb6200048e780004eae'
                . 'fdf036004cdf00010c4300146600020eb1cb66000208b08b66000202'
                . 'b3ca660001fc0c81123456f9660001f2b5d3660001ec7e020c540188'
                . '66200c2a007e0008660001da41ea0018b1ea0014660001ce5988b1ea'
                . '001c660001c47e03342c000443fa020d4eb6200048e780004eaefdf0'
                . '36004cdf00010c430014660001a0b08a6600019a43fa01e9b2896600'
                . '019043fa01d85e89b1c9660001847e044eaeff7c43fa01d44eb62000'
                . '48e780004eaefdf036004cdf00010c430004660001604a806600015a'
                . 'b2896600015443fa019c5689b1c9660001484a2e012766000140206d'
                . '00044e907e05342c0006224a203c89abcdef4eb6200048e780004eae'
                . 'fdf036004cdf00010c430014660001120c8089abcdef66000108b3cb'
                . '6600010243eb0004b1c9660000f8b1d3660000f27e06342c000443fa'
                . '013b4eb620004a80660000deb1cb660000d8b289660000d24a156600'
                . '00cc7e0a0c540188661643fa015c204a4eaefe9243fa0152b3ea0014'
                . '660000ae2b6effd8000841fa00ba2d48ffd80c540214660e2b6efdd4'
                . '000c41fa00982d48fdd47e07342c0002224a3d7c800001244eb62000'
                . '0c2d000100016670b08b666c7e0b0c5401886622204a4eaefe8c4a80'
                . '665a43fa00f4204a4eaefe92204a4eaefe8c43fa00e4b08966427e08'
                . '342c000443fa008d3d7c800001244eb620000c2d000200016626b08a'
                . '66227e09342c0006224a3d7c800001244eb620000c2d000300016608'
                . '4a156604702a4e7520074e7552154e75227a00604e913d7c80000124'
                . '4e7548e7008041fa00420c2e00ff0127661a0c87000000096706b5d3'
                . '6708600cb7eb0008660652280001600410bc0001205f2f3a001e4e75'
                . '7075626c6963007075626c6963007075',
            ) . str_repeat("\0", 84) . pack('n*', $list, -$add, -$find, -$remove);
            $guest = $machine->startHunk(self::codeHunk($code), 'protected public lists');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testNamedFindTaskCallsPatchedFindNameForTheReadyAndWaitingQueues(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $exec->addTask(new Task('asleep'), static function () use ($exec): void {
                $exec->wait(1 << 20);
            });
            $exec->run();
            $exec->addTask(new Task('ready', priority: -10), static function (): void {});
            // The patched ready lookup clobbers A1 and returns zero. The waiting
            // lookup must receive the original name while interrupts stay disabled.
            $code = pack(
                'H*',
                '2c78000449fa008c4bfa008c41fa002a2d48feee224d4eaefeda0c940000'
                . '000266120c2e00ff0126660ab0ae01a46604702a4e7570ff4e75b3cd664c'
                . '4a2e012666462214661e43ee0196b1c9663a22502069000a0c9072656164'
                . '662c529493c970004e750c8100000001661c43ee01a4b1c9661422502069'
                . '000a0c9061736c656606529420094e7528bcffffffff70004e7500000000'
                . '706174636865642d6e616d6500',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'patched task name lookup');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0], 'find a waiting task with a separate ExecBase')]
    #[TestWith([1], 'repair ExecBase after a fault on the nesting byte')]
    #[TestWith([2], 'find a ready task without searching the waiting queue')]
    public function testNamedFindTaskUsesTheQueuesAndVectorOfTheLiveExecBase(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Call the saved FindTask entry with a separate base. Its patched
            // FindName checks the queue addresses and nesting, then marks the first call in D1.
            $code = pack(
                'H*',
                '2c780004266efedc49fa021a41fa0094397c4ef9feec2948feee197c00ff'
                . '012643fa00e82a4f2c4c41fa00e57c007e001e100c07000166107c0141fa'
                . '00b021c800082c7c004000004e936a526750694e654c7400d5820c420001'
                . '66424a06663ebfcd663abdcc66360c2e00ff0126662e0c80102030406626'
                . '0c8131415926661e45ee01960c070002670445ee01a4b1ca660c45fa0076'
                . 'b3ca6604702a4e7570ff4e7545fa0066b3ca66f4bdcc66f04a2e012666ea'
                . '45ee0196b1ca671e45ee01a4b1ca66da0c813141592666d20c07000267cc'
                . '203c102030404e75223c314159260c07000267ec93c970004e750caf0040'
                . '0126000266a8b1fc0040019666a07c002c4c41ee0196508f4e73',
            ) . "live\0" . chr($mode) . str_repeat("\0", 276 + 0x1B2);
            $guest = $machine->startHunk(self::codeHunk($code), 'FindTask with a separate ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testFindTaskReloadsTheNameEditedByThePatchedFindName(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The ready lookup edits the saved name. The waiting lookup and
            // final comparison with the current task must both use the edit.
            $code = pack(
                'H*',
                '2c780004286e011447fa007a4bfa007d41fa00822948000a41fa0036'
                . '2d48feee224b4eaefeda24404eaefdf0b5cc661c0c80000000186614'
                . '45fa0063b1ca660c45fa0052b3ca6604702a4e7570ff4e7545ee0196'
                . 'b1ca6610b3cb661eb7ef000466182f4d0004601245ee01a4b1ca6610'
                . 'b3cd660cbbef0004660693c970004e7570ff4e75',
            ) . "absent\0borrowed\0borrowed\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'FindTask saved name');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0], 'empty query and a null task name')]
    #[TestWith([1], 'unmapped query byte')]
    #[TestWith([2], 'unmapped task name under nested Disable')]
    public function testFindTaskComparesTheCurrentTaskNameWithGuestBusSemantics(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Resume the current-task comparison and check both cursors and interrupt nesting.
            $code = pack(
                'H*',
                '2c78000441fa009821c8000893c94eaefeda2a4045fa00d77e001e12'
                . '660e4238000042ad000a43fa00c4602443f9001ffffe32bc6e6141fa'
                . '00ae0c07000267062b48000a600a2b49000a22484eaeff884eaefeda'
                . 'b08d664245fa0092be12663a4a07660eb0fc00016630528ab3ca662a'
                . '601c45fa0077b1ca6620b3ca661c0c070002660a4a2e012666104eae'
                . 'ff820c2e00ff01266604702a4e7570ff4e750c57001166360caf0020'
                . '00000002662c0c6fb308000666240c07000267084a2e012666186008'
                . '0c2e00010126660e41fa001e108741fa00142248600841faffbe2f48'
                . '000a508f4e73',
            ) . "name\0\0\0" . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'FindTask current-task name comparison');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'read ThisTask from the supplied ExecBase')]
    #[TestWith([true], 'resume the ThisTask read after a bus fault')]
    public function testFindTaskWithoutANameUsesTheLiveExecBase(bool $fault): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Call the saved vector with a different A6 and let vector two repair it on a fault.
            $code = pack(
                'H*',
                '2c780004266efedc284e2a2c011441fa01894a1066104dfa00682a3c'
                . '102030402d450114600e41fa002821c800082c7c0040000093c94e93'
                . 'b085661041fa015a43fa0157b3086604702a4e7570ff4e750c570011'
                . '661e0caf00400114000266140c6f202e0006660c41fa012e10bc0001'
                . '2c4c600841faffd62f48000a508f4e73',
            ) . str_repeat("\0", 0x119) . chr((int) $fault);
            $guest = $machine->startHunk(self::codeHunk($code), 'FindTask without a name uses live A6');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSetTaskPriUpdatesAnUnqueuedGuestTaskRecord(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Write a new priority to a caller-owned task record before AddTask.
            // Check the previous byte, its flags, and the absence of a Reschedule call.
            $code = pack(
                'H*',
                '2c78000441fa004c2d48ffd243fa004c137c00fd0009203caa0000074e'
                . 'aefed46a2c0c80000000fd662443fa002e0c290007000966184a29000f'
                . '66120c2e00ff0126660a4a3805006604702a4e7570014e7511fc000105'
                . '004e75',
            ) . str_repeat("\0", 92);
            $guest = $machine->startHunk(self::codeHunk($code), 'SetTaskPri on an unqueued task');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSetTaskPriCallsThePatchedRescheduleBeforeReturningTheOldByte(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The patched vector sees each new priority with interrupts disabled.
            // Its D0 result must not replace the previous priority.
            $code = pack(
                'H*',
                '2c78000449fa00782a6e011441fa00422d48ffd2224d70fb4eaefed44a80'
                . '662c0c94000000016624224d70f84eaefed40c80000000fb66140c2e00ff'
                . '0126660c0c94000000026604702a4e7570ff4e754a2e012666204a94660e'
                . '0c2d00fb00096614529470214e750c2d00f8000966065294702c4e7528bc'
                . 'ffffffff4e7500000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'patched priority reschedule');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSetTaskPriReloadsTheSavedPriorityEditedByReschedule(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Reschedule checks the saved byte and the caller return address,
            // then changes the byte and leaves unrelated condition flags.
            $code = pack(
                'H*',
                '2c780004266e011441fa00322d48ffd2224b70034eaefed424404eaefdf0'
                . 'b4fc008066140c8000000018660c0c2b000300096604702a4e7570ff4e75'
                . '4a2f0004661e41faffd4b1ef000666140c2b00030009660c4a2e01266606'
                . '1f7c0080000444fc00074e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SetTaskPri saved priority');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSetTaskPriExposesTheReadyQueueReinsertionToReschedule(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $order = [];
            $exec->addTask(new Task('ready priority peer', priority: -2), static function () use (&$order): void {
                $order[] = 'peer';
            });
            $exec->addTask(new Task('ready priority target', priority: -4), static function () use (&$order): void {
                $order[] = 'target';
            });
            // Raise the target above its peer. Reschedule sees the new head,
            // insertion registers, and saved priority before either runs.
            $code = pack(
                'H*',
                '2c78000443fa007c4eaefeda4a806732264041fa00322d48ffd2224b'
                . '223c1020304070ff4eaefed40c80000000fc661241fa004e4a10670a'
                . 'b7ee01966604702a4e7570ff4e7524404eaefdf00c000014662c49ee'
                . '0196b5cc6624b1cc6620b3cb661c0c81102030ff66140c2f00fc0004'
                . '660cb7d4660841fa000810bc00014e750000',
            ) . "ready priority target\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'SetTaskPri ready queue', priority: 10);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(['target', 'peer'], $order);
        } finally {
            $exec->shutdown();
        }
    }

    public function testSetTaskPriRestoresInterruptsBeforeReadingTheSavedPriority(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Reschedule requests an interrupt while disabled. Its handler
            // edits the saved priority through the interrupted user stack.
            $code = pack(
                'H*',
                '2c780004266e011441fa004421c8006841fa00322d48ffd233fcc00800df'
                . 'f09a224b70034eaefed424404eaefdf0b4fc0080660c0c80000000186604'
                . '702a4e7570ff4e7533fc800800dff09c4e754e6843faffd6b3e800026608'
                . '4a10660410bc008033fc000800dff09c4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SetTaskPri interrupt boundary');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSetTaskPriRequeuesThroughTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Raise a ready record above its peer on a guest-owned ready list.
            // The live Reschedule vector checks the new head and the saved priority.
            $code = pack(
                'H*',
                '2a7800044dfa00e647fa028449fa029445ee019641ea0004248b254c0008268c274a0004177c00010009'
                . '2888294b0004197c00fc0009197c0003000f2d4b01141d7c00ff01263d7c4ef9ffd041fa00462d48ffd2'
                . '224c70047c004eb816d46b02602c0c80000000fc66240c8600000001661cb9d26618b7d46614b5ec0004'
                . '660e0c2e00ff012666062c4d702a4e752c4d70ff4e756622b3cc661eb1ca661a0c2c0004000966120c2f'
                . '00fc0004660a4a2e012666047c014e757cff4e75',
            ) . str_repeat("\0", 506);
            $guest = $machine->startHunk(self::codeHunk($code), 'SetTaskPri with a live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testFindTaskReturnsTheSameTaskRecordAsExecBaseThisTask(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FindTask(NULL), compare it with ThisTask in ExecBase, and return ln_Type.
            $code = pack(
                'n*',
                0x2C78,
                4,
                0x93C9,
                0x4EAE,
                0xFEDA,
                0xB0AE,
                0x0114,
                0x660A,
                0x2040,
                0x7000,
                0x1028,
                8,
                0x4E75,
                0x7000,
                0x4E75,
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'find self');

            $exec->run();

            self::assertSame(1, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInitSemaphoreReturnsTheWaitQueueAndMoveFlags(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Verify initialisation of a nonzero record and the values visible to callers.
            $code = pack(
                'H*',
                '2c78000447fa0096204b227c11223344203caa112233223cbb445566'
                . '44fc001f4eaefdd248e780004eaefdf028004cdf000149eb0010b1cc'
                . '665e0c4400104e716656b3fc11223344664e0c80aa11223366460c81'
                . 'bb445566663e0c6b0f33000866360cab33333333000a662c4a6b000e'
                . '662645ec0004b5d4661e4aac00046618b9ec000866124aab0028660c'
                . '0c6bffff002c6604702a4e7570ff4e75',
            ) . str_repeat("\x33", 46);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore initialisation');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInitSemaphoreResumesTheOwnerClearAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair the record pointer in the bus handler and check the flags
            // saved before the failed owner clear.
            $code = pack(
                'H*',
                '2c78000443fa004421c9000847fa004c207c0040000044fc00174eaefdd2'
                . '43eb0010b1c966204aab0028661a4a6b000e66140c6bffff002c660c0c2b'
                . '000f00086604702a4e7570ff4e750c2f001700096606204b508f4e734afc',
            ) . str_repeat("\x33", 46);
            $guest = $machine->startHunk(self::codeHunk($code), 'InitSemaphore owner recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInitSemaphoreResumesTheQueueCountWriteWithoutRepeatingEarlierClears(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Put the queue count just past RAM. The handler checks that the
            // earlier clears happened, then directs the remaining writes elsewhere.
            $code = pack(
                'H*',
                '2c78000443fa004c21c9000847fa0058207c001fffd4217c123456780028'
                . '317c1234000e4eaefdd20cab333333330028661c0c6b3333000e66140c6b'
                . 'ffff002c660c0c2b000f00086604702a4e7570ff4e754aa80028660c4a68'
                . '000e6606204b508f4e734afc',
            ) . str_repeat("\x33", 46);
            $guest = $machine->startHunk(self::codeHunk($code), 'InitSemaphore queue count recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'another task allocation')]
    #[TestWith([true], 'static guest RAM')]
    public function testGuestInitSemaphoreSurvivesItsInitialisingTask(bool $static): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The allocator shares a pointer and waits. The initialiser exits,
            // then a third guest obtains and releases the same semaphore.
            $ownerCode = pack('H*', $static
                ? '2c78000421fc00100000060070014eaefec2702a4e75'
                : '2c780004703072004eaeff3a21c0060070014eaefec22278060070304eaeff2e702a4e75');
            $owner = $machine->startHunk(self::codeHunk($ownerCode), 'semaphore allocation');
            $exec->run();
            $initCode = pack('H*', '2c780004207806004eaefdd2702a4e75');
            $initialiser = $machine->startHunk(self::codeHunk($initCode), 'semaphore initialiser');
            $exec->run();
            self::assertSame(42, $machine->exitCode($initialiser));

            $userCode = pack('H*', '2c780004207806004eaefdc04a80670c207806004eaefdc6702a4e7570ff4e75');
            $user = $machine->startHunk(self::codeHunk($userCode), 'semaphore user');
            $exec->run();
            self::assertSame(42, $machine->exitCode($user));

            $exec->signal($owner, 1);
            $exec->run();
            self::assertSame(42, $machine->exitCode($owner));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInitSemaphoreReleasesItsPinWhenThePoolSuballocationIsFreed(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            self::assertInstanceOf(Memory::class, $memory);
            // A second allocation keeps the puddle alive after FreePooled.
            $code = pack(
                'H*',
                '2c7800047000223c000001007440d4424eaefd482640204b70304eaefd3c'
                . '21c0060020404eaefdd2204b70184eaefd3c70014eaefec2204b22780600'
                . '70304eaefd3670014eaefec2204b4eaefd42702a4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled semaphore');
            $exec->run();
            $address = $memory->readLong(0x600);
            $puddle = $memory->blockContaining($address, 46);
            self::assertNotNull($puddle);
            self::assertTrue($memory->isPinned($puddle));

            $exec->signal($guest, 1);
            $exec->run();
            self::assertSame($puddle, $memory->blockContaining($address, 46));
            self::assertFalse($memory->isPinned($puddle));

            $exec->signal($guest, 1);
            $exec->run();
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([576], 'exclusive')]
    #[TestWith([720], 'shared')]
    public function testGuestSemaphoreAttemptsPublishTheResultBeforePermitSchedules(int $vector): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $locked = new SignalSemaphore('sema.locked');
            $exec->semaphores->addSemaphore($locked);
            $exec->semaphores->addSemaphore(new SignalSemaphore('sema.free'));
            $holder = $exec->addTask(new Task('holder'), static function () use ($exec, $locked): void {
                $exec->semaphores->obtainSemaphore($locked);
                $exec->wait(1);
                $exec->semaphores->releaseSemaphore($locked);
            });
            $exec->run();
            // Schedule observes the first acquisition, nesting, and refusal while
            // another task holds the lock. Refusal leaves its record and queue intact.
            $code = pack(
                'H*',
                '2c78000449fa016243fa01484eaefdae4a806700009c264043fa0142'
                . '4eaefdae4a806700008c29400008296b0028000c4aac000c667a2040'
                . '29680028000c6770296effd8000441fa00862d48ffd8343a01287e01'
                . '204b615e0c14000166520c8000000001664a7e02204b614a0c140002'
                . '663e0c800000000166367e03206c000861340c14000366284a806624'
                . '204b4eaefdc6204b4eaefdc64aab002866124a6b000e660c0c6bffff'
                . '002c6604702a4e75700010144e75227c12345678223c876543213d7c'
                . '800001244eb620004e75b3fc1234567866760c8187654321666e0c2e'
                . '00ff012766660c07000367360c80000000016658b1cb6654be68000e'
                . '664e36075343b668002c66440c42fd30670c262e0114b6a800286634'
                . '602a4aa80028662c60224a806626b1ec000866200c680001000e6618'
                . '4a68002c6612262c000cb6a80028660852142f2c00044e7518bc00ff'
                . '60f473656d612e667265650073656d612e6c6f636b6564',
            ) . str_repeat("\0", 17) . pack('n', -$vector);
            $guest = $machine->startHunk(self::codeHunk($code), 'nonblocking semaphore attempt');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame($holder, $locked->owner);
            self::assertSame([], $locked->waiters());
            $exec->signal($holder, 1);
            $exec->run();
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([564], 'exclusive')]
    #[TestWith([678], 'shared')]
    public function testGuestContendedSemaphoreUsesItsStackRecordWithGuestRamFull(int $vector): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $semaphore = new SignalSemaphore('sema.hold');
            $exec->semaphores->addSemaphore($semaphore);
            $holder = $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->wait(1);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            // Exhaust the guest heap. Wait must see the linked request and saved registers
            // at their stack addresses, then return to the original caller after the handoff.
            $code = pack(
                'H*',
                '2c78000449fa011243fa01044eaefdae4a80670000822640296efec4'
                . '000441fa007a2d48fec4223c000200014eaeff284a80676272014eae'
                . 'ff3a4a80675872004eaeff284a80664e343a00d6204b227c11223344'
                . '203caabbccdd223c887766554eb620000c140001662cb1cb6628b3fc'
                . '1122334466200c80aabbccdd66180c818877665566100c6b0001000e'
                . '66084eaefdc6702a4e7570ff4e750c8000000010666645eb0010b1ca'
                . '665e45ef0004b3ca6656b3d06652b1e90004664c45e80004b5d16644'
                . '202e01140c42fd5a6606008000000001b0a90008662e0cafaabbccdd'
                . '001066240caf887766550014661ab7ef001866140caf11223344001c'
                . '660a52147010246c00044ed218bc00ff4e7573656d612e686f6c64',
            ) . str_repeat("\0", 9) . pack('n', -$vector);
            $guest = $machine->startHunk(self::codeHunk($code), 'stack semaphore request');
            $exec->run();

            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertCount(1, $semaphore->waiters());
            $exec->signal($holder, 1);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(0, $semaphore->nestCount);
            self::assertSame([], $semaphore->waiters());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestContendedSemaphoreListUsesEmbeddedRequestsWithGuestRamFull(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $first = new SignalSemaphore('sema.first');
            $second = new SignalSemaphore('sema.second');
            $holders = [];
            foreach ([$first, $second] as $semaphore) {
                $exec->semaphores->addSemaphore($semaphore);
                $holders[] = $exec->addTask(new Task($semaphore->name), static function () use ($exec, $semaphore): void {
                    $exec->semaphores->obtainSemaphore($semaphore);
                    $exec->wait(1);
                    $exec->semaphores->releaseSemaphore($semaphore);
                });
            }
            $exec->run();
            // Both requests must be visible to the first Wait call. The second
            // Wait must see the cursor advance to the remaining contended semaphore.
            $code = pack(
                'H*',
                '2c78000449fa018447fa01884beb0004268d274b000843fa015a6100'
                . '00962a0043fa015b6100008c2c00296efec4000441fa00a02d48fec4'
                . '223c000200014eaeff284a80676872014eaeff3a4a80675e72004eae'
                . 'ff284a806654204b247c11223344243caabbccdd4eaefdba0c140002'
                . '663c4a2c0001663641fa0118b7c8662eb5fc1122334466260c82aabb'
                . 'ccdd661e20450c680001000e661420460c680001000e660a204b4eae'
                . 'fdb4702a4e7570ff4e754eaefdae4a806714280022404eaefda2204b'
                . '22444eaeff0a20044e75588f60dc52140c8000000010665eb5ee0114'
                . '66580c1400016644b7c5664eb486664ab3cd66460c8100000001663e'
                . '224643e90010b1c966342045613e662e0cafaabbccdd000466240caf'
                . '112233440008661a41fa0070b1ef000c66106008b7c6660ab48d6606'
                . '204661106706197c0001000170102f2c00044e7543e8001cb3e80010'
                . '661eb3e80018661843e80010b3e80020660e43e80014b3e8001c6604'
                . 'b5e800244e7573656d612e66697273740073656d612e7365636f6e64',
            ) . str_repeat("\0", 22);
            $guest = $machine->startHunk(self::codeHunk($code), 'embedded semaphore requests');
            $exec->run();

            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertCount(1, $first->waiters());
            self::assertCount(1, $second->waiters());
            $exec->signal($holders[0], 1);
            $exec->run();

            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertSame($guest, $first->owner);
            $exec->signal($holders[1], 1);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertNull($first->owner);
            self::assertNull($second->owner);
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestObtainSemaphoreListResumesBothWalksAtTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The bad list head stays in RAM. The handler repairs the live
            // cursor in each walk. Wait checks and grants the embedded request.
            $code = pack(
                'H*',
                '2a7800042c4d41fa01564eadfdd249fa014e41fa017829480028397c0001'
                . '000e426c002c41fa012c20bc0040000043e800042889226d01144dfa0294'
                . '2d4901143d7cffff012641fa00ae3d7c4ef9fec22d48fec441fa007421c8'
                . '00087c007e00243c10203040247c11223344267c2233445541fa00de4ead'
                . 'fdba0c82102030406644b5fc11223344663cb7fc2233445566340c860000'
                . '0002662c0c870000002a66240c6effff0126661c0c6c0001000e66144a6c'
                . '002c660e41ec0014b1ec00106604702a4e7570ff4e75b3fc004000006604'
                . '224c600ab7fc004000006614264c0c6eff000126660a0c6dffff01266602'
                . '5286508f4e730c6eff00012666520c6dffff0126664a0c80000000106642'
                . 'b7cc663eb5ee011466380caf102030400004662e41ec001cb1ec00106624'
                . 'b5e80008661e294a0028426c000e426c002c41ec00142948001041ec0010'
                . '294800187e2a4e75',
            ) . str_repeat("\0", 700);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore list acquisition and wait walks');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestObtainSemaphoreListFollowsTheCursorsReturnedByWait(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $first = new SignalSemaphore('sema.first');
            $second = new SignalSemaphore('sema.second');
            foreach ([$first, $second] as $semaphore) {
                $exec->semaphores->addSemaphore($semaphore);
            }
            $holder = $exec->addTask(new Task('holder'), static function () use ($exec, $first, $second): void {
                $exec->semaphores->obtainSemaphore($first);
                $exec->semaphores->obtainSemaphore($second);
                $exec->wait(1);
                $exec->semaphores->releaseSemaphore($second);
                $exec->semaphores->releaseSemaphore($first);
            });
            $exec->run();
            // Wait redirects A3 to an owned semaphore and D2 to the tail.
            // Any further wait falls through to the stock vector.
            $code = pack(
                'H*',
                '2c78000443fa00b84eaefdae4a80670000aa284043fa00b34eaefdae'
                . '4a806700009a264041fa00bc4eaefdd241fa00b44eaefdcc41fa00a0'
                . '43e80004208c214b0008288b294800042689274c00042a6efec443fa'
                . '00322d49fec4243c102030407c004eaefdba2d4dfec40c8212345678'
                . '66480c8600000001664041fa00664eaefdc6702a4e7552860c860000'
                . '00016628b7cc66242254b489661e0caf10203040000466142f7c1234'
                . '5678000447fa003443fa002824094e754ed570ff4e7573656d612e66'
                . '697273740073656d612e7365636f6e6400',
            ) . str_repeat("\0", 59);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore list live wait cursors');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertCount(1, $first->waiters());
            self::assertCount(1, $second->waiters());
            $exec->signal($holder, 1);
            $exec->run();

            self::assertSame([], $first->waiters());
            self::assertSame([], $second->waiters());
            self::assertNull($first->owner);
            self::assertNull($second->owner);
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitsForANativeSemaphoreAndSeesTheHandedOverOwner(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('native.lock');
            $exec->semaphores->addSemaphore($semaphore);
            $host = $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->wait(1 << 20);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            $image = pack(
                'H*',
                '000003f3000000000000000100000000000000000000001d000003e90000'
                . '001d2c78000443fa00624eaefdae4a8067542640204b4eaefdc04a806648'
                . '4aab00286742204b4eaefdcc0c6b0001000e6634202b0028b0ae0114662a'
                . '204b4eaefd304a8067200c6b0002000e6618204b4eaefdc6204b4eaefdc6'
                . '0c6bffff002c660470004e7570ff4e756e61746976652e6c6f636b000000'
                . '03f2',
            );
            $guest = $machine->startHunk($image, 'semaphore waiter', priority: 5);
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertSame($host, $semaphore->owner);

            $exec->signal($host, 1 << 20);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertNull($semaphore->owner);
            self::assertSame(0, $semaphore->nestCount);
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0, false], 'exclusive obtain')]
    #[TestWith([0, true], 'removed during exclusive obtain')]
    #[TestWith([1, false], 'shared obtain')]
    #[TestWith([1, true], 'removed during shared obtain')]
    #[TestWith([2, false], 'list obtain with a pending SIGF_SINGLE')]
    #[TestWith([2, true], 'removed while blocked in the Wait patch')]
    public function testGuestContendedSemaphoreObtainUsesTheCurrentWaitVector(int $mode, bool $remove): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $locked = new SignalSemaphore('locked.sema');
            $free = new SignalSemaphore('free.sema');
            $exec->semaphores->addSemaphore($locked);
            $exec->semaphores->addSemaphore($free);
            $holder = $exec->addTask(new Task('holder'), static function () use ($exec, $locked): void {
                $exec->semaphores->obtainSemaphore($locked);
                $exec->wait(1 << 20);
                $exec->semaphores->releaseSemaphore($locked);
            });
            $exec->run();
            // The Wait patch checks SIGF_SINGLE and Forbid nesting, and counts each call.
            // The list case sees the preposted signal first and then waits for the grant.
            $code = pack(
                'H*',
                '2c78000443fa01364eaefdae4a80670000dc2640224e41fa00d8200830'
                . '7cfec24eaefe5c41fa012c2080701072104eaefece183a01340c040002'
                . '665c43fa010a4eaefdae4a80670000a42840224c4eaefda2224b4eaefd'
                . 'a24bfa010041ed00042a882b4d0008204d224c4eaeff0a204d224b4eae'
                . 'ff0a204d4eaefdba203a00d80c800000000266640c6c0001000e665c20'
                . '4d4eaefdb46048702b7234204b224b4a0466064eaefdcc60044eaefd5a'
                . 'b1cb663ab3cb66360c800000002b662e0c81000000346626203a008e0c'
                . '8000000001661a0c6b0001000e6612204b4eaefdc60c2e00ff01276604'
                . '70004e7570ff4e750c800000001066344a2e0127662e41fa0056226e01'
                . '1408290004001d670c0c04000266184a906614600e0c04000266080c90'
                . '0000000166045290600a41fa002820bcffffffff207a001a4ed06c6f63'
                . '6b65642e73656d6100667265652e73656d6100',
            ) . str_repeat("\0", 22) . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'patched semaphore wait');

            $exec->run();

            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertSame($holder, $locked->owner);
            self::assertSame($mode === 2 ? $guest : null, $free->owner);
            if ($remove) {
                $exec->remTask($guest);
                self::assertSame([], $locked->waiters());
                self::assertNull($free->owner);
            }
            $exec->signal($holder, 1 << 20);
            $exec->run();

            self::assertSame($remove ? null : 0, $machine->exitCode($guest));
            self::assertNull($locked->owner);
            self::assertNull($free->owner);
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'exclusive obtain')]
    #[TestWith([true], 'shared obtain')]
    public function testGuestBlockingObtainRepairsQueueAccessThenCallsWaitAtTheLiveExecBase(bool $shared): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The bus handler repairs the queue increment under live Forbid.
            // Wait checks the linked request, its mode and the cleared signal.
            $vector = $shared ? 'fd5a' : 'fdcc';
            $code = pack(
                'H*',
                '2a7800042c4d41fa01144eadfdd249fa010c41fa013629480028397c0001000e'
                . '426c002c246d0114701072104eadfece4dfa025a2d4a01143d7cffff0126'
                . '41fa009c3d7c4ef9fec22d48fec441fa006e21c800087c007e00183a0372'
                . '700b720c227c11223344207c004000004ead' . $vector . '0c800000000b66400c81'
                . '0000000c6638b1cc6634b3fc11223344662c0c860000000166240c870000'
                . '002a661c0c6effff012666144a6c002c660e41ec0014b1ec00106604702a'
                . '4e7570ff4e75b1fc0040000066120c6eff000126660a0c6dffff01266602'
                . '5286204c508f4e730c6eff00012666360c6dffff0126662e0c8000000010'
                . '6626082a0004001d661eb3ec001066180c6c0001002c6610240a4a046702'
                . '5282b4a9000866027e2a4e75',
            ) . str_repeat("\0", 688) . chr((int) $shared);
            $guest = $machine->startHunk(self::codeHunk($code), 'blocking obtain through the live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'exclusive obtain')]
    #[TestWith([true], 'shared obtain')]
    public function testGuestSingleSemaphoreObtainReturnsWhenPatchedWaitReturnsBeforeGrant(bool $shared): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.early');
            $exec->semaphores->addSemaphore($semaphore);
            $holder = $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->wait(1 << 20);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            // Return from the first Wait before the holder releases the semaphore.
            // A second call would enter the stock Wait and leave the guest blocked.
            $code = pack(
                'H*',
                '2c78000443fa008e4eaefdae4a8067542640224e41fa00522008307cfe'
                . 'c24eaefe5c41fa007c2080204b103a007c66064eaefdcc60044eaefd5a'
                . 'b1cb66260c2e00ff0127661e203a005c0c800000000166120c6b000100'
                . '0e660a4a6b002c660470004e7570ff4e7541fa003a52900c9000000001'
                . '66180c8000000010660a4a2e0127660470004e7520bcffffffff207a00'
                . '104ed073656d612e6561726c790000',
            ) . str_repeat("\0", 8) . chr((int) $shared);
            $guest = $machine->startHunk(self::codeHunk($code), 'early semaphore wait return');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertSame($holder, $semaphore->owner);
            self::assertSame([], $semaphore->waiters());
            $exec->signal($holder, 1 << 20);
            $exec->run();
            self::assertNull($semaphore->owner);
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testGuestSingleSemaphoreObtainFollowsTheStackAndRegistersReturnedByWait(bool $shared): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.busy');
            $exec->semaphores->addSemaphore($semaphore);
            $holder = $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->wait(1);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            // Wait moves both return slots and changes the four saved
            // registers. D6 stays live across the guest return.
            $code = pack(
                'H*',
                '2c78000443fa00da4eaefdae4a80670000cc28402a6efec441fa005e'
                . '2d48fec47c052a0f204c70077208227c102030401e3a00b866064eae'
                . 'fdcc60044eaefd5a2d4dfec4280f2e4547efffc0b88b6600008c0c80'
                . '11223344660000820c81223344556678b1fc334455666670b3fc4455'
                . '6677666820064e750c800000001066580caf000000070010664e0caf'
                . '0000000800146644b9ef0018663e0caf10203040001c663447efffc0'
                . '2697277c112233440010277c223344550014277c334455660018277c'
                . '44556677001c276f002000202e4b7c2a70004e757cf04e7570ff4e75'
                . '73656d612e6275737900',
            ) . chr((int) $shared);
            $guest = $machine->startHunk(self::codeHunk($code), 'live Wait stack during single semaphore obtain');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame($holder, $semaphore->owner);
            self::assertSame([], $semaphore->waiters());
            $exec->signal($holder, 1);
            $exec->run();
            self::assertNull($semaphore->owner);
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2|3|4 $mode */
    #[TestWith([0], 'Remove')]
    #[TestWith([1], 'RemHead')]
    #[TestWith([2], 'RemTail')]
    #[TestWith([3], 'direct unlink')]
    #[TestWith([4], 'direct unlink and relink')]
    public function testGuestListRemovalKeepsASemaphoreRequestUnlinked(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.busy');
            $exec->semaphores->addSemaphore($semaphore);
            $holder = $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->wait(1);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            // Wait removes its stack request and checks the unchanged queue count.
            // Direct edits cross an Exec boundary before both links have been written.
            $code = pack(
                'H*',
                '2c78000443fa00e24eaefdae4a80670000d428402a6efec441fa0022'
                . '2d48fec47c00204c4eaefdcc2d4dfec40c0700046606204c4eaefdc6'
                . '20064e7545ec0014b3ec0010660000980c6c0001002c6600008e7e00'
                . '1e3a009c671c0c070003641c41ec00100c07000167064eaefef86022'
                . '4eaefefe601c4eaeff04601647ec0010268a4eaefdf0b5d36654274b'
                . '00084eaefdf0b5ec001066460c6c0001002c663e0c0700046714536c'
                . '002c4eaefdf04a6c002c662a7c2a70004e75294900104eaefdf02949'
                . '00184eaefdf0b3ec0010660e0c6c0001002c66067c2a70104ed57cf0'
                . '70004e7570ff4e7573656d612e6275737900',
            ) . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'remove a stack semaphore request');
            $exec->run();

            self::assertSame($holder, $semaphore->owner);
            if ($mode === 4) {
                self::assertSame(TaskState::Waiting, $guest->state);
                self::assertSame([$guest], array_map(static fn(SemaphoreWaiter $waiter): Task => $waiter->task, $semaphore->waiters()));
                self::assertSame(1, $semaphore->queueCount());
            } else {
                self::assertSame([], $semaphore->waiters());
            }
            $exec->signal($holder, 1);
            $exec->run();
            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(-1, $semaphore->queueCount());
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'Remove')]
    #[TestWith([true], 'direct unlink')]
    public function testGuestRemoveLetsTheCallerReuseAQueuedBidWithoutAReply(bool $raw): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.busy');
            $exec->semaphores->addSemaphore($semaphore);
            $holder = $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->wait(1);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            // Remove leaves the queued bid's result intact and sends no reply.
            // After the owner releases the semaphore, the same bid is reused.
            $code = pack(
                'H*',
                '2c78000443fa00c24eaefdae4a80670000b428404bfa00bc4eaefd66'
                . '4a80670000a426402b4b000e3b7c00180012204c224d4eaefde4bbec'
                . '0010660000882a2d00141e3a00a66608224d4eaeff04601841ec0014'
                . '294800104eaefdf041ec0010294800184eaefdf041ec0014b1ec0010'
                . '6652baad0014664c0c6c0001002c6644536c002c204b4eaefe8c4a80'
                . '66364a6c002c663070014eaefec2204c224d4eaefde4204b4eaefe8c'
                . 'b08d6618b9ed00146612204c224d4eaefdde204b4eaefd60702a4e75'
                . '70ff4e7573656d612e6275737900',
            ) . str_repeat("\0", 24) . chr((int) $raw);
            $guest = $machine->startHunk(self::codeHunk($code), 'remove and reuse a queued semaphore bid');
            $exec->run();

            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertSame([], $semaphore->waiters());
            self::assertSame(0, $semaphore->queueCount());
            $exec->signal($holder, 1);
            $exec->run();
            $exec->signal($guest, 1);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertNull($semaphore->owner);
        } finally {
            $exec->shutdown();
        }
    }

    public function testDirectGuestWaitListReorderingChangesTheNextSemaphoreOwner(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.busy');
            $exec->semaphores->addSemaphore($semaphore);
            $holder = $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->wait(1);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            $wait = self::codeHunk(pack(
                'H*',
                '2c78000443fa00264eaefdae4a8067182840204c4eaefdcc70024eae'
                . 'fec2204c4eaefdc6702a4e7570ff4e7573656d612e6275737900',
            ));
            $first = $machine->startHunk($wait, 'first waiter');
            $exec->run();
            $second = $machine->startHunk($wait, 'second waiter');
            $exec->run();
            self::assertCount(2, $semaphore->waiters());

            // Swap both waiters by writing the list links directly.
            $reorder = pack(
                'H*',
                '2c78000443fa00544eaefdae4a806746284047ec001045ec00142053'
                . 'b1ca67362250b3ca6730b5d1662c2689234b0004228821490004208a'
                . '274800084eaefdf0b3d36612b1eb0008660c0c6c0002002c6604702a'
                . '4e7570ff4e7573656d612e6275737900',
            );
            $editor = $machine->startHunk(self::codeHunk($reorder), 'reorder wait list');
            $exec->run();
            self::assertSame(42, $machine->exitCode($editor));
            self::assertSame([$second, $first], array_map(static fn(SemaphoreWaiter $waiter): Task => $waiter->task, $semaphore->waiters()));

            $exec->signal($holder, 1);
            $exec->run();
            self::assertSame($second, $semaphore->owner);
            $exec->signal($second, 2);
            $exec->run();
            self::assertSame($first, $semaphore->owner);
            $exec->signal($first, 2);
            $exec->run();
            self::assertNull($semaphore->owner);
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'exclusive handoff via Signal')]
    #[TestWith([true], 'release task removed inside the first shared notification')]
    public function testGuestSemaphoreReleaseNotifiesTaskWaitersThroughSignal(bool $remove): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.handoff');
            $exec->semaphores->addSemaphore($semaphore);
            // The hook checks the published owner and nesting. In the shared case
            // it waits before chaining so the releasing task can be removed.
            $code = pack(
                'H*',
                '2c78000443fa00a04eaefdae4a8067442a40204d4eaefdcc700148404e'
                . 'aefec2224e41fa00342008307cfebc4eaefe5c41fa00822080204d4eae'
                . 'fdc6203a007a0c8000000001660c0c2e00ff0127660470004e7570ff4e'
                . '75b5cd663a0c800000001066324a2e0127662c123a0050661eb3ea0028'
                . '66200c6a0001000e66180c290004000f661041fa003052906012700248'
                . '404eaefec241fa002020bcffffffff207a00124ed073656d612e68616e'
                . '646f66660000',
            ) . str_repeat("\0", 8) . chr((int) $remove);
            $owner = $machine->startHunk(self::codeHunk($code), 'guest semaphore owner');
            $exec->run();
            self::assertSame($owner, $semaphore->owner);
            $acquired = [];
            $waiters = [];
            for ($i = 1; $i <= ($remove ? 2 : 1); ++$i) {
                $waiters[] = $exec->addTask(new Task("waiter $i", $i), static function () use ($exec, $semaphore, $remove, $i, &$acquired): void {
                    if ($remove) {
                        $exec->semaphores->obtainSemaphoreShared($semaphore);
                    } else {
                        $exec->semaphores->obtainSemaphore($semaphore);
                        self::assertSame($exec->running(), $semaphore->owner);
                    }
                    $acquired[] = $i;
                    $exec->semaphores->releaseSemaphore($semaphore);
                });
            }
            $exec->run();
            self::assertCount(count($waiters), $semaphore->waiters());

            $exec->signal($owner, 1 << 16);
            $exec->run();
            if ($remove) {
                self::assertSame(TaskState::Waiting, $owner->state);
                self::assertSame(1 << 17, $owner->sigWait);
                self::assertSame([], $acquired);
                $exec->remTask($owner);
                $exec->run();
            } else {
                self::assertSame(0, $machine->exitCode($owner));
            }

            self::assertSame($remove ? [2, 1] : [1], $acquired);
            self::assertSame(0, $semaphore->nestCount);
            self::assertSame([], $semaphore->waiters());
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, false], 'head successor predecessor store')]
    #[TestWith([false, true], 'head waiter read after unlink')]
    #[TestWith([true, false], 'later waiter predecessor store')]
    #[TestWith([false, true, true], 'head waiter read redirected to a different request')]
    #[TestWith([false, true, true, true], 'head waiter read redirected across queues')]
    #[TestWith([false, true, false, false, false], 'head waiter read redirected to a raw bid')]
    #[TestWith([false, true, false, false, true], 'head waiter read redirected to a raw shared bid')]
    public function testGuestSemaphoreReleaseResumesFaultingHandoffStores(
        bool $later, bool $faultHeadRead, bool $redirectHead = false, bool $crossQueue = false, ?bool $rawBidShared = null,
    ): void
    {
        $rawBid = $rawBidShared !== null;
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore($later ? 'sema.later.write' : 'sema.first.write');
            $exec->semaphores->addSemaphore($semaphore);
            // The first link store publishes the bad successor. The guest
            // handler repairs the predecessor write and checks its live frame.
            $code = pack(
                'H*',
                $later
                    ? '2c78000443fa009a4eaefdae4a80674a2840204c4eaefdcc700148404eae'
                        . 'fec241fa005421c8000841fa007220aefebe41fa002c2d48febe7c007a00'
                        . '204c4eaefdc60c860000000166100c85000000026608b1cc6604702a4e75'
                        . '70ff4e7552850c85000000016608277c004000000004207a002a4ed05286'
                        . '0c860000000166dab1fc0040000066d20c6c0001000e66ca41ec00102348'
                        . '0004508f4e730000000073656d612e6c617465722e777269746500'
                    : '2c78000443fa006e4eaefdae4a80673a2840204c4eaefdcc700148404eae'
                        . 'fec22a6c001041fa002821c800082abc004000007c00204c4eaefdc60c86'
                        . '000000016608b1cc6604702a4e7570ff4e7552860c860000000166f20cac'
                        . '00400000001066e8b08d66e443ec0014294900102a89508f4e7373656d61'
                        . '2e66697273742e777269746500',
            );
            if ($faultHeadRead) {
                // After repairing the predecessor store, return a bad head pointer in D0.
                // A second fault handler repairs A1 for the subsequent waiter read.
                $code = substr_replace($code, pack('n', 2), 0x3E, 2);
                $code = substr_replace($code, pack('nn', 0x4EF8, 0x4086), 0x70, 4);
                $repair = match (true) {
                    $crossQueue || $rawBid => '22780500',
                    $redirectHead => '224b',
                    default => '224d',
                };
                $code .= pack('H*', '0041fa001021c80008203c00400000508f4e735286' . $repair . '508f4e73');
            }
            if ($redirectHead && !$crossQueue) {
                // Save the real successor before inducing the first fault. The
                // second handler reads that request instead of the removed head.
                $code = substr_replace($code, pack('nnn', 0x4EF8, 0x40A0, 0x4E71), 0x2C, 6);
                $code = substr_replace($code, pack('nn', 0x224B, 0x4E71), 0x66, 4);
                $code = str_pad($code, 0xA0, "\0") . pack('H*', '26552abc004000004ef84032');
            }
            $owner = $machine->startHunk(self::codeHunk($code), 'semaphore release first link store');
            $exec->run();
            $other = new SignalSemaphore('sema.alternate');
            if ($crossQueue) {
                $exec->semaphores->addSemaphore($other);
                $exec->addTask(new Task('alternate holder'), static function () use ($exec, $other): void {
                    $exec->semaphores->obtainSemaphore($other);
                    $exec->wait(1);
                });
            }
            $completed = [];
            $waiters = $later || $redirectHead ? 2 : 1;
            for ($index = 0; $index < $waiters; ++$index) {
                $queue = $crossQueue && $index === 1 ? $other : $semaphore;
                $exec->addTask(new Task('waiter ' . $index), static function () use ($exec, $semaphore, $queue, $later, $index, &$completed): void {
                    if ($later) {
                        $exec->semaphores->obtainSemaphoreShared($semaphore);
                    } else {
                        $exec->semaphores->obtainSemaphore($queue);
                    }
                    $completed[] = $index;
                    $exec->semaphores->releaseSemaphore($semaphore);
                });
            }
            $exec->run();
            $queued = [...$semaphore->waiters(), ...$other->waiters()];
            self::assertCount($waiters, $queued);
            $otherCount = $other->queueCount();
            if ($crossQueue || $rawBid) {
                $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
                $semaphores = new \ReflectionProperty(Machine::class, 'semaphores')->getValue($machine);
                self::assertInstanceOf(Memory::class, $memory);
                self::assertInstanceOf(GuestSemaphores::class, $semaphores);
                $semaphores->refresh();
                $address = $semaphores->addressOf($rawBid ? $semaphore : $other);
                $head = $memory->readLong($address + GuestSemaphores::WAIT_QUEUE);
                if ($rawBid) {
                    $replies = new MsgPort('raw.bid.reply', action: PortAction::Ignore);
                    $exec->ports->addPort($replies);
                    $ports = new \ReflectionProperty(Machine::class, 'ports')->getValue($machine);
                    self::assertInstanceOf(GuestPorts::class, $ports);
                    $ports->refreshPublicList($exec->ports);
                    $views = [];
                    $replyAddress = $ports->addressOf($replies, $views);
                    self::assertNotSame(0, $replyAddress);
                    // This bid names a reply port but is absent from both wait queues.
                    $bidAddress = $memory->reserve(GuestSemaphoreMessage::RECORD_SIZE);
                    $memory->writeLong(0x500, $bidAddress);
                    $memory->writeLong($bidAddress + 8, (int) $rawBidShared);
                    $memory->writeLong($bidAddress + 14, $replyAddress);
                    $memory->writeWord($bidAddress + 18, GuestSemaphoreMessage::RECORD_SIZE);
                    $memory->writeLong($bidAddress + GuestSemaphoreMessage::RESULT, $memory->readLong($head + 8));
                } else {
                    $memory->writeLong(0x500, $head);
                }
            }

            $exec->signal($owner, 1 << 16);
            $exec->run();

            self::assertSame(42, $machine->exitCode($owner));
            self::assertSame($rawBid ? [] : ($redirectHead ? [1] : range(0, $waiters - 1)), $completed);
            self::assertSame([], $semaphore->waiters());
            self::assertSame([], $other->waiters());
            self::assertSame($otherCount, $other->queueCount());
            if ($redirectHead) {
                self::assertNull($queued[0]->grantedLock);
                self::assertSame($semaphore, $queued[1]->grantedLock[0] ?? null);
            }
            if ($rawBid) {
                self::assertNull($queued[0]->grantedLock);
                self::assertSame($address, $memory->readLong($bidAddress + GuestSemaphoreMessage::RESULT));
                $reply = $exec->ports->getMsg($replies);
                self::assertInstanceOf(GuestSemaphoreMessage::class, $reply);
                self::assertSame($bidAddress, $reply->guestAddress());
                self::assertSame($semaphore, $reply->semaphore);
                self::assertNull($exec->ports->getMsg($replies));
            }
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSemaphoreReleaseReturnsLiveSignalRegisters(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.live.signal');
            $exec->semaphores->addSemaphore($semaphore);
            // A patched Signal changes D6 and A4 before waking the waiter.
            // ReleaseSemaphore restores the caller's saved A0 and exposes both changes.
            $code = pack(
                'H*',
                '2c78000443fa00604eaefdae4a8067522640204b4eaefdcc700148404eaefec241fa0056'
                . '20aefebe41fa002c2d48febe7c03287c12345678204b4eaefdc60c860000002a661c43fa'
                . '001eb9c96614b1cb6610702a4e757c2a49fa000c207a001a4ed070ff4e7573656d612e6c'
                . '6976652e7369676e616c000000000000',
            );
            $owner = $machine->startHunk(self::codeHunk($code), 'semaphore release live Signal registers');
            $exec->run();
            self::assertSame($owner, $semaphore->owner);
            $exec->addTask(new Task('waiter', 1), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                self::assertSame($exec->running(), $semaphore->owner);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            self::assertCount(1, $semaphore->waiters());

            $exec->signal($owner, 1 << 16);
            $exec->run();

            self::assertSame(42, $machine->exitCode($owner));
            self::assertSame(0, $semaphore->nestCount);
            self::assertSame([], $semaphore->waiters());
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'exclusive')]
    #[TestWith([true], 'shared with an exclusive waiter between recipients')]
    public function testGuestSemaphoreHandoffExposesTheQueueAndSavedRegistersToSignal(bool $shared): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            $semaphore = new SignalSemaphore('sema.links');
            $exec->semaphores->addSemaphore($semaphore);
            // Signal sees the saved caller frame. The second shared notification
            // sees the skipped exclusive request as its predecessor and D1 from the first hook.
            $code = pack(
                'H*',
                '2c78000449fa016643fa01564eaefdae4a806700008a2a40204d4eae'
                . 'fdcc296efec40004296efebe000841fa00762d48febe700148404eae'
                . 'fec2206d00102950000c204d227c11223344247c55667788267c1234'
                . '5678203cabcdef12223c3456789a4eaefdc6b1cd6634b3fc11223344'
                . '662cb5fc556677886624b7fc12345678661c0c80abcdef1266140c81'
                . '3456789a660c4a2c00016606700010144e7570ff4e750c8000000010'
                . '6600009cb5cd660000960cafabcdef1200046600008a0caf3456789a'
                . '0008667ebbef000c66780caf112233440010666e0caf556677880014'
                . '66640caf123456780018665a4a2c00106610b3ed0028664eb7fc1234'
                . '56786646600cb7ec000c66204aad0028663845ed0010b1ca66300c81'
                . '3456789a66280c6d0001000e66206024b1ec000c661845ed0014b7ca'
                . '66100c811234987666080c6d0002000e6706197c0001000152142f0d'
                . '246c00084e92245f223c123498764e7573656d612e6c696e6b73',
            ) . str_repeat("\0", 18) . chr((int) $shared);
            $owner = $machine->startHunk(self::codeHunk($code), 'semaphore release register frame');
            $exec->run();
            $acquired = [];
            $modes = $shared ? [true, false, true] : [false];
            foreach ($modes as $index => $sharedWaiter) {
                $exec->addTask(new Task("waiter $index"), static function () use ($exec, $semaphore, $index, $sharedWaiter, &$acquired): void {
                    if ($sharedWaiter) {
                        $exec->semaphores->obtainSemaphoreShared($semaphore);
                    } else {
                        $exec->semaphores->obtainSemaphore($semaphore);
                    }
                    $acquired[] = $index;
                    $exec->semaphores->releaseSemaphore($semaphore);
                });
                $exec->run();
            }
            self::assertCount(count($modes), $semaphore->waiters());

            $exec->signal($owner, 1 << 16);
            $exec->run();

            self::assertSame($shared ? 2 : 1, $machine->exitCode($owner));
            self::assertSame($shared ? [0, 2, 1] : [0], $acquired);
            self::assertSame(0, $semaphore->nestCount);
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'exclusive bid')]
    #[TestWith([true], 'shared bid')]
    public function testGuestSemaphoreHandoffExposesTheQueueAndFlagsToReplyMsg(bool $shared): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            $semaphore = new SignalSemaphore('sema.bid');
            $exec->semaphores->addSemaphore($semaphore);
            // A second guest bids while the first holds the lock. The reply hook sees
            // the published grant, the unlinked bid's neighbours and the mode-specific flags.
            $ownerCode = pack(
                'H*',
                '2c78000449fa00f243fa00e44eaefdae4a8067522a40204d4eaefdcc'
                . '296efe88000441fa00462d48fe88700148404eaefec2296d00100008'
                . '206c000829680014000c204d203cabcdef12223c3456789a4eaefdc6'
                . '0c80abcdef12660a0c1400016604702a4e7570ff4e7548e7080048e7'
                . '80004eaefdf028004cdf00014a80665e0c813456789a6656b5cd6652'
                . 'b3ec0008664c45ed0010b1ca664445ed0014b7ca663cbbe900146636'
                . '4aa9000866300c6d0001000e66284a2c001066104a84661e202c000c'
                . 'b0ad00286614600e0c8400000004660a4aad002866045214600418bc'
                . '00ff4cdf0010244d2f2c00044e7573656d612e626964',
            ) . str_repeat("\0", 18) . chr((int) $shared);
            $owner = $machine->startHunk(self::codeHunk($ownerCode), 'semaphore release reply registers');
            $exec->run();
            $bidCode = pack(
                'H*',
                '2c78000443fa00604eaefdae4a8067522a404eaefd664a8067482840'
                . '47fa00522740000e103a00626708277c00000001000a204d224b4eae'
                . 'fde4204c4eaefe80204c4eaefe8cb08b6618bbeb00146612204d224b'
                . '4eaefdde204c4eaefd60702a4e7570ff4e7573656d612e6269640000'
                . '0000000000000000000000000000000000000018',
            ) . str_repeat("\0", 4) . chr((int) $shared);
            $bidder = $machine->startHunk(self::codeHunk($bidCode), 'semaphore bidder');
            $exec->run();
            self::assertSame($owner, $semaphore->owner);
            self::assertCount(1, $semaphore->waiters());

            $exec->signal($owner, 1 << 16);
            $exec->run();

            self::assertSame(42, $machine->exitCode($owner));
            self::assertSame(42, $machine->exitCode($bidder));
            self::assertSame(0, $semaphore->nestCount);
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSemaphoreReleaseRepliesToGrantedBidThroughReplyMsg(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Hold the semaphore exclusively and queue a shared bid. The reply hook sees
            // the granted semaphore pointer, cleared waiter field and the shared hold.
            $code = pack(
                'H*',
                '2c78000447fa00d249fa00fc204b4eaefdd24eaefd664a8067702a40'
                . '294d000e297c00000001000a224e41fa00622008307cfe864eaefe5c'
                . '41fa00962080204b4eaefdcc204b224c4eaefde4204b4eaefdc6203a'
                . '00800c8000000001662c0c2e00ff01276624204d4eaefe8cb08c661a'
                . '0c2c000700086612204b224c4eaefdde204d4eaefd6070004e7570ff'
                . '4e75b3cc662eb5ef000c6628b5e9001466224a2e0127661c4aaa0028'
                . '66160c6a0001000e660e4aa90008660841fa001a5290600a41fa0012'
                . '20bcffffffff207a00044ed0',
            ) . str_repeat("\0", 72) . pack('nN', 24, 0);
            $guest = $machine->startHunk(self::codeHunk($code), 'guest semaphore bid handoff');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([null], 'reply sees each complete grant')]
    #[TestWith(['shared'], 'trace sees result before the shared marker is cleared')]
    #[TestWith(['exclusive'], 'trace sees exclusive owner and result before the nest increment')]
    #[TestWith(['nest fault'], 'bus handler repairs the nest increment after exclusive publication')]
    #[TestWith(['result fault'], 'bus handler repairs the bid result after the owner write')]
    public function testGuestHandoffPublishesEachBidBeforeCallingItsReplyHook(?string $tracePublication): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Before the first reply the second bid is still queued and the nest count
            // is one. Before the second reply the queue is empty and the count is two.
            $bidRecord = str_repeat("\0", 18) . pack('nN', 24, 0);
            $code = pack(
                'H*',
                '2c78000447fa012c49fa01564bfa016a204b4eaefdd24eaefd664a80'
                . '6700008e2a002940000e2b40000e297c00000001000a2b7c00000001'
                . '000a224e41fa00722008307cfe864eaefe5c41fa00de2080204b4eae'
                . 'fdcc204b224c4eaefde4204b224d4eaefde4204b4eaefdc6203a00c0'
                . '0c8000000002663420454eaefe8cb08c662a20454eaefe8cb08d6620'
                . '204b224c4eaefdde204b224d4eaefdde4a6b000e660a20454eaefd60'
                . '70004e7570ff4e75b5ef000c66644a2e0127665e4aaa002866580c6a'
                . '0001002c6650b5e90014664a41fa005c4a90661eb3cc663e0c6a0001'
                . '000e6636bbea00106630222e0114b2ad0014662660200c9000000001'
                . '661cb3cd66180c6a0002000e661043ea0014b3ea00106606224d5290'
                . '600a41fa001220bcffffffff207a00044ed0',
            ) . str_repeat("\0", 54) . $bidRecord . $bidRecord;
            if ($tracePublication !== null) {
                $code = substr_replace($code, pack('nn', 0x4EB8, 0x4190), 0x68, 4);
                $code = substr_replace($code, pack('nn', 0x4EF8, $tracePublication === 'shared' ? 0x41D8 : 0x41DA), 0x6C, 4);
            }
            if ($tracePublication === 'shared') {
                // Trace until the first bid has its result but still has its shared marker.
                $code .= pack(
                    'H*',
                    '43fa001c21c900242f0d4bfa000c4eaeffe22a5f4eeefdc6005780004e73'
                    . '0caf0000406c0002671ab3cc661ab5ec001466140cac000000010008660a'
                    . '11fc002a050002577fff4e730c38002a050066082038412e4ef840704ef840ac',
                );
            }
            if ($tracePublication !== null && $tracePublication !== 'shared') {
                // Hold the lock shared so the exclusive bids queue, then forward their replies directly.
                $code = substr_replace($code, pack('n', -678), 0x54, 2);
                $code = substr_replace($code, pack('N', 0), 0x2C, 4);
                $code = substr_replace($code, pack('N', 0), 0x34, 4);
                $code = substr_replace($code, pack('n', 0x01B4), 0x3E, 2);
                $code .= pack(
                    'H*',
                    '43fa001c21c900242f0d4bfa000c4eaeffe22a5f4eeefdc6005780004e73'
                    . '0caf0000406c0002671cb3cc661cb5ec001466164aaa002867104a6a000e'
                    . '660a11fc002a050002577fff4e730c38002a0500660c0c6b0003000e6604'
                    . '70004e754ef840ac2078412a4ed0',
                );
            }
            if ($tracePublication === 'nest fault' || $tracePublication === 'result fault') {
                $code = substr_replace($code, pack('nnn', 0x4EF8, 0x41F8, 0x4E71), 0x1CE, 6);
            }
            if ($tracePublication === 'nest fault') {
                // Once the owner and result are visible, redirect A2 to unmapped RAM.
                // The bus handler checks that both writes survived before repairing A2.
                $code .= pack(
                    'H*',
                    '41fa000e21c8000845f880004ef841d4b4fc8000661a246c00144aaa0028'
                    . '67104a6a000e660a11fc002a0500508f4e734ef840ac',
                );
            }
            if ($tracePublication === 'result fault') {
                // Arm the fault as soon as the owner is visible, before the result changes.
                $code = substr_replace($code, pack('nnn', 0x4E71, 0x4E71, 0x4E71), 0x1BC, 6);
                $code .= pack(
                    'H*',
                    '41fa000e21c8000843f880004ef841d4b2fc800066222f00202a0028671a'
                    . 'b0ac001466144a6a000e660e201f224c11fc002a0500508f4e734ef840ac',
                );
            }
            $guest = $machine->startHunk(self::codeHunk($code), 'ordered semaphore grants');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSharedHandoffFollowsTheCursorReturnedByReplyMsg(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The first reply redirects A3 to the third bid. The release
            // replies to that bid next and leaves the second in the wait list.
            $code = pack(
                'H*',
                '2c78000449fa00ec204c4eaefdd24eaefd664a80670000d82a4041fa'
                . '0104214d000e317c00180012217c00000001000a41fa0106214d000e'
                . '317c00180012217c00000001000a41fa0108214d000e317c00180012'
                . '217c00000001000a282efe8841fa007c2d48fe88204c4eaefdcc204c'
                . '43fa00ae4eaefde4204c43fa00bc4eaefde4204c43fa00ca4eaefde4'
                . '204c4eaefdc62d44fe88204d4eaefe8c41fa0082b088664a204d4eae'
                . 'fe8c41fa00a4b088670c41fa0084b088663470114e75204d4eaefe8c'
                . '4a80662641fa006eb1ec0010661c0c6c0002000e6614702a4e7541fa'
                . '0040b3c8660447fa006820444ed070ff4e75',
            ) . str_repeat("\0", 118);
            $guest = $machine->startHunk(self::codeHunk($code), 'shared handoff follows ReplyMsg cursor');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 'cursor'|'successor'|'waiter field'|'unqueued bid'|'unqueued task' $access */
    #[TestWith(['cursor'])]
    #[TestWith(['successor'])]
    #[TestWith(['waiter field'])]
    #[TestWith(['unqueued bid'])]
    #[TestWith(['unqueued task'])]
    public function testGuestSharedHandoffRepairsTheCandidateScan(string $access): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Make a scan read cross out of RAM and repair its pointer to the third bid.
            $code = pack(
                'H*',
                '2c78000449fa00ec204c4eaefdd24eaefd664a80670000d82a4041fa'
                . '0104214d000e317c00180012217c00000001000a41fa0106214d000e'
                . '317c00180012217c00000001000a41fa0108214d000e317c00180012'
                . '217c00000001000a282efe8841fa007c2d48fe88204c4eaefdcc204c'
                . '43fa00ae4eaefde4204c43fa00bc4eaefde4204c43fa00ca4eaefde4'
                . '204c4eaefdc62d44fe88204d4eaefe8c41fa0082b088664a204d4eae'
                . 'fe8c41fa00a4b088670c41fa0084b088663470114e75204d4eaefe8c'
                . '4a80662641fa006eb1ec0010661c0c6c0002000e6614702a4e7541fa'
                . '0040b3c8660447fa006820444ed070ff4e75',
            ) . str_repeat("\0", 118);
            $code = substr_replace($code, pack('nn', 0x6000, 0x0166), 0, 4);
            if ($access === 'unqueued bid' || $access === 'unqueued task') {
                // Leave the third request outside Exec's queue and repair A3 to its list.
                $code = substr_replace($code, pack('nn', 0x4E71, 0x4E71), 0x88, 4);
                $code = substr_replace($code, pack('nn', 0x6000, 0x00D2), 0xDA, 4);
                $code = substr_replace($code, pack('nn', 0x47F8, 0x8000), 0xE6, 4);
                $code .= pack(
                    'H*',
                    '2c78000441fa000a21c800084ef8400447f8415026bc00000524277c0000'
                    . '05200004277c000000010008276e0114001421cb052042b8052421cb052831fc002a'
                    . '0500508f4e730cb800000524052066100cb8000005200528660630380500'
                    . '4e7570ff4e75',
                );
                if ($access === 'unqueued task') {
                    // ThisTask | 1 marks a shared task request in the same record.
                    $code = substr_replace($code, pack('H*', '202e011408c00000274000084e71'), 0x18A, 14);
                    $code = substr_replace($code, pack('nn', 0x4EF8, 0x41AE), 0xA4, 4);
                }
            } else {
                [$setup, $cursor, $repair] = match ($access) {
                    'cursor' => ['', '47f88000', '47f84150'],
                    'successor' => ['21fcffff80000500', '47f80500', '47f84150'],
                    // The node's successor fits in RAM, but its waiter field does not.
                    'waiter field' => ['21fc001ffff8050023fc00004106001ffff8', '26780500', '43f84150'],
                };
                $code = substr_replace($code, pack('nn', 0x6000, 0x00AA + intdiv(strlen($setup), 2)), 0xDA, 4);
                $code = substr_replace($code, pack('H*', $cursor), 0xE6, 4);
                $code .= pack('H*', $setup . '2c78000441fa000a21c800084ef84004' . $repair . '31fc002a0500508f4e73303805004e75');
            }
            $guest = $machine->startHunk(self::codeHunk($code), 'shared handoff repairs ' . $access);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            if ($access === 'unqueued task') {
                self::assertSame(Semaphores::SIGF_SINGLE, $guest->sigRecvd & Semaphores::SIGF_SINGLE);
            }
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSharedHandoffUsesTheGrantDestinationReturnedByReplyMsg(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // A2 redirects the second bid's grant. Its request still belongs to the original queue.
            $code = pack(
                'H*',
                '2c78000449fa00d8204c4eaefdd241fa00fc4eaefdd24eaefd664a80'
                . '670000982a4043fa01166100009243fa01266100008a282efe8841fa'
                . '00962d48fe88204c4eaefdcc204c43fa00f24eaefde4204c43fa0100'
                . '4eaefde4204c4eaefdc62d44fe8843fa00ee45fa00a4b5e90014670a'
                . 'b9e90014664070114e750c6c0001000e66340c6a0001000e662c0c6c'
                . '0001002c66240c6affff002c661c204a4eaefdde45fa006a4a6a000e'
                . '660c0c6c0001000e6604702a4e7570ff4e75234d000e337c00180012'
                . '237c00000001000a4e7541fa006ab3c8660445fa003420444ed0',
            ) . str_repeat("\0", 140);
            $guest = $machine->startHunk(self::codeHunk($code), 'shared handoff uses returned A2');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSharedHandoffRepairsTheSecondGrantDestination(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The first reply returns an unmapped A2. A bus handler replaces it
            // with the destination semaphore before the second grant proceeds.
            $code = pack(
                'H*',
                '2c78000449fa00d8204c4eaefdd241fa00fc4eaefdd24eaefd664a80'
                . '670000982a4043fa01166100009243fa01266100008a282efe8841fa'
                . '00962d48fe88204c4eaefdcc204c43fa00f24eaefde4204c43fa0100'
                . '4eaefde4204c4eaefdc62d44fe8843fa00ee45fa00a4b5e90014670a'
                . 'b9e90014664070114e750c6c0001000e66340c6a0001000e662c0c6c'
                . '0001002c66240c6affff002c661c204a4eaefdde45fa006a4a6a000e'
                . '660c0c6c0001000e6604702a4e7570ff4e75234d000e337c00180012'
                . '237c00000001000a4e7541fa006ab3c8660445fa003420444ed0',
            ) . str_repeat("\0", 140);
            $code = substr_replace($code, pack('nn', 0x6000, 0x0168), 0, 4);
            $code = substr_replace($code, pack('nn', 0x6000, 0x00D4), 0xB2, 4);
            $code = substr_replace($code, pack('nn', 0x45F8, 0x8000), 0xD6, 4);
            $code .= pack('H*', '2c78000441fa000a21c800084ef8400445f8410c31fc002a0500508f4e73303805004e75');
            $guest = $machine->startHunk(self::codeHunk($code), 'shared handoff repaired A2');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSharedHandoffKeepsTheNestCountWrittenByReplyMsg(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // The first reply redirects A2 and writes three holds to the destination.
            // The next grant adds one hold and leaves both queue counts as written.
            $code = pack(
                'H*',
                '2c78000449fa00ec204c4eaefdd241fa01104eaefdd24eaefd664a80'
                . '670000a62a4043fa012a610000a043fa013a61000098282efe8841fa'
                . '00a42d48fe88204c4eaefdcc204c43fa01064eaefde4204c43fa0114'
                . '4eaefde4204c4eaefdc62d44fe8843fa010245fa00b8b5e90014670a'
                . 'b9e90014664e70114e750c6c0001000e66420c6a0004000e670c0c6a'
                . '0001000e663270134e750c6c0001002c66260c6affff002c661e204a'
                . '4eaefdde45fa00720c6a0003000e660c0c6c0001000e6604702a4e75'
                . '70ff4e75234d000e337c00180012237c00000001000a4e7541fa0070'
                . 'b3c8660a45fa003a357c0003000e20444ed0',
            ) . str_repeat("\0", 140);
            $guest = $machine->startHunk(self::codeHunk($code), 'shared handoff reads the live nest count');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSemaphoreVectorsUseTheOwnerWrittenByTheGuest(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // Replace the owner before AttemptSemaphoreShared and before a nested release.
            $code = pack(
                'H*',
                '2c78000449fa008a204c4eaefdd2204c4eaefdcc297c123456780028'
                . '204c4eaefd304a8066620cac123456780028665c0c6c0001000e6654'
                . '42ac0028204c4eaefd300c800000000166424aac0028663c0c6c0002'
                . '000e66340c6c0001002c662c297c876543210028204c4eaefdc60cac'
                . '8765432100286614204c4eaefdc64aac00286608702a4e7570114e75'
                . '70ff4e75',
            ) . str_repeat("\0", 46);
            $guest = $machine->startHunk(self::codeHunk($code), 'attempt shared uses the guest owner');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSharedHandoffCanFollowAReplyMsgCursorIntoAnotherQueue(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // A3 selects a bid from a second queue. Its reply must still carry the semaphore in A2.
            $code = pack(
                'H*',
                '2c78000449fa00ec204c4eaefdd241fa01104eaefdd24eaefd664a80'
                . '670000a82a4043fa012a610000a243fa013a6100009a204c4eaefdcc'
                . '41fa00e64eaefdcc204c43fa010a4eaefde441fa00d443fa01164eae'
                . 'fde4282efe8841fa00822d48fe88204c4eaefdc62d44fe88204d4eae'
                . 'fe8c43fa00dab089664c204d4eaefe8c4a80673e43fa00e0b089663a'
                . 'b9e90014663445fa008c43ea0014b3ea001066260c6a0001000e661e'
                . '0c6c0002000e66160c6a0001002c660e4a6c002c6608702a4e757011'
                . '4e7570ff4e75234d000e337c00180012237c00000001000a4e7541fa'
                . '006eb3c8660841fa00382668001020444ed0',
            ) . str_repeat("\0", 140);
            $guest = $machine->startHunk(self::codeHunk($code), 'shared handoff follows A3 to another queue');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testReleaseSemaphoreWakesARequestLinkedDirectlyInGuestRam(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // Write the request and its links separately. Release must signal the task and unlink the request.
            $code = pack(
                'H*',
                '2c78000449fa0070204c4eaefdd2204c4eaefdcc93c94eaefeda0080'
                . '0000000143fa00822340000845ec001047ec0014228b234a00042489'
                . '29490018397c0001002c204c4eaefdc6700072004eaefece08000004'
                . '6718b7ec001066160c6c0001000e660e4a6c002c6608702a4e757011'
                . '4e7570ff4e75',
            ) . str_repeat("\0", 58);
            $guest = $machine->startHunk(self::codeHunk($code), 'release a directly linked semaphore request');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testReleaseSemaphoreSeesARequestMovedIntoAnEarlierSemaphoreQueue(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Initialise the destination first. Move a known request there and release it in one batch.
            $code = pack(
                'H*',
                '2c7800044bfa00e6204d4eaefdd2204d4eaefdcc49fa00a8204c4eae'
                . 'fdd2204c4eaefdcc93c94eaefeda00800000000147fa00e827400008'
                . '45ec001043ec00142689274a0004248b294b0018397c0001002c4eae'
                . 'ff7c45ec001043ec00142489294a0018426c002c45ed001043ed0014'
                . '2689274a0004248b2b4b00183b7c0001002c204d4eaefdc64eaeff76'
                . '700072004eaefece08000004671c43ed0014b3ed001066160c6d0001'
                . '000e660e4a6d002c6608702a4e7570114e7570ff4e75',
            ) . str_repeat("\0", 104);
            $guest = $machine->startHunk(self::codeHunk($code), 'release a semaphore request moved between queues');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testVacateRepliesToTheOriginalBidAfterAGuestMovesItToAnotherSemaphore(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Procure queues a bid on the source. Relink it into the earlier queue before Vacate.
            $code = pack(
                'H*',
                '2c7800044bfa00e2204d4eaefdd2204d4eaefdcc49fa00a4204c4eae'
                . 'fdd2204c4eaefdcc4eaefd664a806700008a280047fa00e4277c0000'
                . '0001000a2744000e377c00180012204c224b4eaefde445ec001043ec'
                . '00142489294a0018426c002c45ed001043ed00142689274a0004248b'
                . '2b4b00183b7c0001002c204d224b4eaefdde20444eaefe8cb08b662a'
                . '4aab001466240c6d0001000e661c4a6d002c66164a6c002c6610204d'
                . '4eaefdc6204c4eaefdc6702a4e7570ff4e75',
            ) . str_repeat("\0", 116);
            $guest = $machine->startHunk(self::codeHunk($code), 'vacate a semaphore bid moved between queues');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testReleaseSemaphoreUsesTheModeWrittenToAQueuedGuestRequest(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // Link a shared request, then clear the shared bit. The handoff should set an exclusive owner.
            $code = pack(
                'H*',
                '2c78000449fa0080204c4eaefdd2204c4eaefdcc93c94eaefeda2800'
                . '00800000000143fa00902340000845ec001047ec0014228b234a0004'
                . '248929490018397c0001002c23440008204c4eaefdc6700072004eae'
                . 'fece080000046722b7ec001066200c6c0001000e66184a6c002c6612'
                . 'b8ac0028670470124e75702a4e7570114e7570ff4e75',
            ) . str_repeat("\0", 58);
            $guest = $machine->startHunk(self::codeHunk($code), 'release a guest request with an edited mode');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testReleaseSemaphoreSignalsTheTaskWrittenToAQueuedGuestRequest(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            $wait = pack('n*', 0x2C78, 4, 0x7010, 0x4EAE, 0xFEC2, 0x4E75);
            $target = $machine->startHunk(self::codeHunk($wait), 'edited target');
            $exec->run();
            self::assertSame(TaskState::Waiting, $target->state);

            // Link a request for the caller, then change its task pointer before releasing.
            $code = pack(
                'H*',
                '2c78000449fa0086204c4eaefdd2204c4eaefdcc93c94eaefeda0080'
                . '0000000143fa00982340000845ec001047ec0014228b234a00042489'
                . '29490018397c0001002c43fa00824eaefeda00800000000143fa0068'
                . '23400008204c4eaefdc6700072004eaefece080000046618b7ec0010'
                . '66160c6c0001000e660e4a6c002c6608702a4e7570114e7570ff4e75',
            ) . str_repeat("\0", 58) . "edited target\0";
            $releaser = $machine->startHunk(self::codeHunk($code), 'release a retargeted semaphore request');
            $exec->run();

            self::assertSame(42, $machine->exitCode($releaser));
            self::assertSame(16, $machine->exitCode($target));
        } finally {
            $exec->shutdown();
        }
    }

    public function testReleaseSemaphoreGrantsAnExclusiveBidToTheTaskWrittenInGuestRam(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            $wait = pack('n*', 0x2C78, 4, 0x7001, 0x4EAE, 0xFEC2, 0x4E75);
            $target = $machine->startHunk(self::codeHunk($wait), 'edited target');
            $exec->run();

            // Change the pending bid's task pointer and verify that the same bid is replied and vacated.
            $code = pack(
                'H*',
                '7c002c78000449fa00c8204c4eaefdd2204c4a8666064eaefd5a6004'
                . '4eaefdcc4eaefd664a80670000a42a4093c94eaefeda43fa00ca2340'
                . '001423460008234d000e337c0018001245ec001047ec0014228b234a'
                . '0004248929490018397c0001002c43fa00b24eaefeda4a80675e2a00'
                . '43fa008c23450014204c4eaefdc6204d4eaefe8c4a80674043fa0074'
                . 'b089663cb9e900146636b7ec00106630baac002866220c6c0001000e'
                . '6622204c4eaefdde4a6c000e661643fa00464aa90014660c702a4e75'
                . '70124e7570114e7570ff4e75',
            ) . str_repeat("\0", 70) . "edited target\0";
            $releaser = $machine->startHunk(self::codeHunk($code), 'release a retargeted semaphore bid');
            $exec->run();

            self::assertSame(42, $machine->exitCode($releaser));
            self::assertSame(TaskState::Waiting, $target->state);
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'exclusive bid')]
    #[TestWith([1], 'shared bid')]
    public function testReleaseSemaphoreRepliesToABidLinkedDirectlyInGuestRam(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // Build the bid without Procure and use the original message address with GetMsg and Vacate.
            $code = pack('n', 0x7C00 | $mode) . pack(
                'H*',
                '2c78000449fa00a8204c4eaefdd2204c4a8666064eaefd5a6004'
                . '4eaefdcc4eaefd664a80670000842a4093c94eaefeda43fa00aa2340'
                . '001423460008234d000e337c0018001245ec001047ec0014228b234a'
                . '0004248929490018397c0001002c204c4eaefdc6204d4eaefe8c4a80'
                . '673643fa006ab0896632b9e90014662cb7ec001066260c6c0001000e'
                . '661e204c4eaefdde4a6c000e661243fa00424aa900146608702a4e75'
                . '70114e7570ff4e75',
            ) . str_repeat("\0", 70);
            $guest = $machine->startHunk(self::codeHunk($code), 'release a directly linked semaphore bid');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'exclusive bid')]
    #[TestWith([1], 'shared bid')]
    public function testReleaseSemaphoreRepliesToAnUnregisteredGuestPort(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // Both the reply port and the pending bid are built in RAM before ReleaseSemaphore.
            $code = pack('n', 0x7C00 | $mode) . pack(
                'H*',
                '2c78000449fa00b6204c4eaefdd2204c4a8666064eaefd5a6004'
                . '4eaefdcc4bfa00e21b7c0002000e41ed00182b48001441ed00142b48'
                . '001c93c94eaefeda43fa00aa2340001423460008234d000e337c0018'
                . '001245ec001047ec0014228b234a0004248929490018397c0001002c'
                . '204c4eaefdc6204d4eaefe8c4a80673643fa006ab0896632b9e90014'
                . '662cb7ec001066260c6c0001000e661e204c4eaefdde4a6c000e6612'
                . '43fa00424aa900146608702a4e7570114e7570ff4e75',
            ) . str_repeat("\0", 104);
            $guest = $machine->startHunk(self::codeHunk($code), 'reply to a guest-built semaphore bid port');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'reply port changed while the bid is pending')]
    #[TestWith([true], 'reply port changed inside the patched ReplyMsg vector')]
    public function testSemaphoreBidCanChangeItsReplyPortToOneOwnedByAnotherGuest(bool $patched): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // The owner publishes the raw port address in tc_UserData and waits without registering the port.
            $ownerCode = pack(
                'H*',
                '2c78000449fa004e197c0002000e41ec00182948001441ec00142948'
                . '001c93c94eaefeda2040214c005870014eaefec2204c4eaefe8c4a80'
                . '67162a40224d206d00144eaefdde4aad00146604702a4e7570ff4e75',
            ) . str_repeat("\0", 34);
            $owner = $machine->startHunk(self::codeHunk($ownerCode), 'raw reply owner');
            $exec->run();
            self::assertSame(TaskState::Waiting, $owner->state);

            $code = pack(
                'H*',
                $patched ? '2c78000443fa00a64eaefeda4a806700009020402a6800584eaefd66'
                . '280049fa009c204c4eaefdd2204c4eaefdcc93c94eaefeda43fa00b4'
                . '23400014237c0000000100082344000e337c0018001245ec001047ec'
                . '0014228b234a0004248929490018397c0001002c4eaeff7c2a2efe88'
                . '41fa00322d48fe88204c4eaefdc62d45fe884eaeff7643fa0062b9e9'
                . '0014661070024eaefec24a6c000e6604702a4e7570ff4e75234d000e'
                . '20454ed0' : '2c78000443fa00964eaefeda4a806700008820402a6800584eaefd66'
                . '280049fa008c204c4eaefdd2204c4eaefdcc93c94eaefeda43fa00a4'
                . '23400014237c0000000100082344000e337c0018001245ec001047ec'
                . '0014228b234a0004248929490018397c0001002c4eaeff7c43fa006c'
                . '234d000e204c4eaefdc64eaeff7643fa005ab9e90014661070024eae'
                . 'fec24a6c000e6604702a4e7570ff4e75',
            ) . "raw reply owner\0" . str_repeat("\0", 70);
            $bidder = $machine->startHunk(self::codeHunk($code), 'semaphore bidder with edited reply port');
            $exec->run();
            self::assertSame(TaskState::Waiting, $bidder->state);

            $exec->signal($owner, 1);
            $exec->run();
            $exec->signal($bidder, 2);
            $exec->run();

            self::assertSame(42, $machine->exitCode($owner));
            self::assertSame(42, $machine->exitCode($bidder));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSharedHandoffFollowsTheCursorReturnedBySignal(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.busy');
            $exec->semaphores->addSemaphore($semaphore);
            $holder = $this->startReleaseWithRedirectedHandoff($machine, reply: false);
            $exec->run();
            $wait = self::codeHunk(pack(
                'H*',
                '2c78000443fa00264eaefdae4a8067182840204c4eaefd5a70024eae'
                . 'fec2204c4eaefdc6702a4e7570ff4e7573656d612e6275737900',
            ));
            $first = $machine->startHunk($wait, 'first waiter');
            $second = $machine->startHunk($wait, 'second waiter');
            $third = $machine->startHunk($wait, 'third waiter');
            $exec->run();

            self::assertSame(3, $semaphore->queueCount());
            $exec->signal($holder, 1);
            $exec->run();
            self::assertSame(2, $machine->exitCode($holder));
            self::assertSame(2, $semaphore->nestCount);
            self::assertSame([$second], array_map(static fn(SemaphoreWaiter $waiter): Task => $waiter->task, $semaphore->waiters()));
            $exec->signal($first, 2);
            $exec->signal($third, 2);
            $exec->run();
            self::assertSame(1, $semaphore->nestCount);
            $exec->signal($second, 2);
            $exec->run();

            self::assertSame([42, 42, 42], [$machine->exitCode($first), $machine->exitCode($second), $machine->exitCode($third)]);
            self::assertSame(0, $semaphore->nestCount);
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'redirected cursor')]
    #[TestWith([true], 'owner read beyond RAM')]
    public function testGuestExclusiveBidHandoffFollowsTheCursorReturnedByReplyMsg(bool $repairOwnerRead): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.busy');
            $exec->semaphores->addSemaphore($semaphore);
            $holder = $this->startReleaseWithRedirectedHandoff($machine, reply: true, repairOwnerRead: $repairOwnerRead);
            $exec->run();
            $bids = pack(
                'H*',
                '2c78000443fa00b04eaefdae4a80670000a228404eaefd664a806700'
                . '00962a4043fa009e617a43fa00b0617443fa00c2616e70014eaefec2'
                . '204d4eaefe8c41fa0080b088666c204d4eaefe8c41fa00a2b088665e'
                . '204d4eaefe8c4a80665443fa0078204c4eaefdde204d4eaefe8c43fa'
                . '0068b089663c4aa90014663643fa0042204c4eaefdde43fa0068204c'
                . '4eaefdde204c4eaefdc6204d4eaefd60702a4e75234d000e337c0018'
                . '0012204c4eaefde44e7570ff4e7573656d612e6275737900',
            ) . str_repeat("\0", 72);
            $bidder = $machine->startHunk(self::codeHunk($bids), 'three exclusive bids');
            $exec->run();

            self::assertSame(3, $semaphore->queueCount());
            $exec->signal($holder, 1);
            $exec->run();
            self::assertSame(2, $machine->exitCode($holder));
            self::assertSame($bidder, $semaphore->owner);
            self::assertSame(3, $semaphore->nestCount);
            self::assertCount(1, $semaphore->waiters());
            $exec->signal($bidder, 1);
            $exec->run();

            self::assertSame(42, $machine->exitCode($bidder));
            self::assertSame(0, $semaphore->nestCount);
        } finally {
            $exec->shutdown();
        }
    }

    private function startReleaseWithRedirectedHandoff(Machine $machine, bool $reply, bool $repairOwnerRead = false): Task
    {
        // The first notification advances A3 past one wait-list entry.
        $code = pack(
            'H*',
            '2c78000443fa004c4eaefdae4a80673e2840204c4eaefdcc70014eae'
            . 'fec23e3a003c2836700041fa00162d8870007a00204c4eaefdc62d84'
            . '700020054e7552850c85000000016602265320444ed070ff4e757365'
            . '6d612e6275737900',
        ) . pack('n', $reply ? 0xFE88 : 0xFEBE);
        if ($repairOwnerRead) {
            // Return A2 at the end of RAM where the nest word fits but the owner does not.
            // The bus handler restores the original semaphore from A4.
            $code = substr_replace($code, pack('nn', 0x6000, 0x005C), 0, 4);
            $code = substr_replace($code, pack('n', 0x6024), 0x48, 2);
            $code .= pack('H*', '2c78000441fa001621c800084ef840042653247c001fffe84ef8404a244c508f4e73');
        }

        return $machine->startHunk(self::codeHunk($code), 'release redirects handoff');
    }

    /** @param 0|1|2 $nest */
    #[TestWith([0], 'underflow')]
    #[TestWith([1], 'last hold')]
    #[TestWith([2], 'nested hold')]
    public function testGuestSemaphoreReleaseResumesTheNestWriteAtTheLiveExecBase(int $nest): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair the first nest-count access after Forbid. On underflow
            // the Alert hook verifies the live A6 and the saved A0 slot.
            $code = pack(
                'H*',
                '2a7800042c4d41fa00fa4eadfdd249fa00f24dfa018c41fa00c03d7c4ef9'
                . 'ff942d48ff9641fa009221c800083d7cffff01267c0078007e0d7600163a'
                . '02a43943000e6710240353823942002c41fa00e229480028207c00400000'
                . '4eadfdc6b1cc66520c6effff0126664a0c860000000166420c870000000d'
                . '663a4a03670a4a8466325343661260080c840000000166244aac0028661e'
                . '600a43fa0096b3ec00286612b66c000e660c5343b66c002c6604702a4e75'
                . '70ff4e75b1fc0040000066120c6eff000126660a0c6dffff012666025286'
                . '204c508f4e730c870100000866200c6eff00012666180c6dffff01266610'
                . '0c6cffff000e6608b9ef0008660252844e75',
            ) . str_repeat("\0", 478) . chr($nest);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore release through the live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSemaphoreOverReleaseExposesItsSavedRegistersToAlert(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Alert sees the underflow flags and the saved D7 and A0. Its
            // changes to scratch registers survive recovery.
            $code = pack(
                'H*',
                '2c78000447fa00ce49fa00c8204b4eaefdd241fa00642d48ff96204b'
                . '227c10203040203c11223344223c556677882e3caabbccdd4eaefdc6'
                . '0c1400016636b1cb6632b3fc99aabbcc662a0c80dd44332266220c81'
                . '88776655661a0c87aabbccdd66124a6b000e660c0c6bffff002c6604'
                . '702a4e7570ff4e7548e780004eaefdf00c4000104e714cdf00016640'
                . '0c87010000086638b1cb66340cafaabbccdd0004662ab7ef00086624'
                . '0c68ffff000e661c4a2e012766165214203cdd443322223c88776655'
                . '227c99aabbcc4e7518bc00ff4e75',
            ) . str_repeat("\0", 48);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore underflow alert frame');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSemaphoreOverReleaseRaisesRecoverableAlertAndResetsThePublicRecord(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The patched Alert sees the underflow before recovery and changes ln_Type.
            // Recovery restores the record in place and preserves its public links.
            $code = pack(
                'H*',
                '2c78000447fa010e43fa00f82749000a177c00090009224b4eaefda822'
                . '4e41fa00a82008307cff944eaefe5c224e41fa00c62008307cfdd24eae'
                . 'fe5c204b4eaefdc6b1cb667e203a00c80c800000000166720c2e00ff01'
                . '27666a0c2b000f000866620c2b00090009665a4a6b000e66540c6bffff'
                . '002c664c41eb0014b1eb0010664241eb0010b1eb001866384aab002866'
                . '3243fa006e4eaefdaeb08b6626204b4eaefdc04a80671c204b4eaefdc6'
                . '224b4eaefda2203a005a0c8000000001660470004e7570ff4e75b1cb66'
                . '2a0c870100000866224a2e0127661c0c6bffff000e66140c6bffff002c'
                . '660c422b000841fa002052904e7541fa001820bcffffffff4e7573656d'
                . '612e7265636f7665727900',
            ) . str_repeat("\0", 50);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore over-release');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSemaphoreOverReleaseCarriesLiveAlertRegisters(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Alert checks the saved D7 and A0 and changes D6 and A4.
            // Recovery restores the saved slots and keeps both changes.
            $code = pack(
                'H*',
                '2c78000447fa005e204b4eaefdd241fa00322d48ff967c047e05204b4eaefdc60c860000'
                . '002a66380c87000000056630b9cb662cb1cb66284a6b000e6622702a4e750c8701000008'
                . '66140caf000000050004660ab7ef000866047c2a284b4e7570ff4e75',
            ) . str_repeat("\0", 46);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore underflow live Alert registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSemaphoreUnderflowResumesTheFaultingInitialiser(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Alert redirects the saved record to unmapped RAM. Vector two
            // repairs the InitSemaphore operand and the outer saved slot.
            $code = pack(
                'H*',
                '2c78000447fa009249fa00bc204b4eaefdd27c0041fa005a2d48ff9641fa'
                . '005c21c80008297cabcdef120028397c7654000e204b4eaefdc60c860000'
                . '0001662cb1cc66284aac002866224a6c000e661c0c6cffff002c66140c2c'
                . '000f0008660c0c6bffff000e6604702a4e7570ff4e752f7c004000000008'
                . '4e7552860c860000000166e80c6f42a8000666e0204c4e69234c0004508f'
                . '4e73',
            ) . str_repeat("\0", 92);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore underflow initialiser recovery');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSemaphoreOverReleaseReinitialisesTheEditedSavedAddress(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Alert changes the saved A0 to a second record. That record
            // gets a fresh node type and the original retains its underflow.
            $code = pack(
                'H*',
                '2c78000447fa005449fa007e204b4eaefdd2204c4eaefdd2422c000841fa00242d48ff96'
                . '204b4eaefdc6b1cc66280c2c000f000866200c6bffff000e6618702a4e750c8701000008'
                . '660ab7ef000866042f4c00084e7570ff4e75',
            ) . str_repeat("\0", 92);
            $guest = $machine->startHunk(self::codeHunk($code), 'redirected semaphore underflow recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSemaphoreRecoveryResetsAHeldPublicSemaphoreInPlace(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.reset');
            $exec->semaphores->addSemaphore($semaphore);
            $replies = new MsgPort(action: PortAction::Ignore);
            $active = new SemaphoreMessage(replyPort: $replies);
            $pending = new SemaphoreMessage(replyPort: $replies);
            $deferred = new SignalSemaphore();
            $exec->addTask(new Task('blocks the list'), static function () use ($exec, $deferred): void {
                $exec->semaphores->obtainSemaphore($deferred);
                $exec->wait(1);
            });
            $exec->run();
            $holder = $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore, $active, $deferred): void {
                $exec->semaphores->procure($semaphore, $active);
                $list = new NodeList();
                $list->addTail($semaphore);
                $list->addTail($deferred);
                $exec->semaphores->obtainSemaphoreList($list);
            });
            $exec->run();
            $exec->addTask(new Task('bidder'), static function () use ($exec, $semaphore, $pending): void {
                $exec->semaphores->procure($semaphore, $pending);
                $exec->wait(1);
            });
            $waiter = $exec->addTask(new Task('waiter'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            self::assertSame($holder, $semaphore->owner);
            self::assertCount(2, $semaphore->waiters());
            self::assertCount(1, $deferred->waiters());

            // Alert redirects the reset to the held public record. The guest
            // checks its empty queue and can immediately acquire it again.
            $code = pack(
                'H*',
                '2c78000447fa00aa204b4eaefdd243fa00944eaefdae4a8067000086'
                . '28404a6c000e677c41fa00662d48ff96204b4eaefdc6b1cc666a0c6b'
                . 'ffff000e66624a6c000e665c4aac002866560c6cffff002c664e41ec'
                . '0014b1ec001066444aac0014663e41ec0010b1ec0018663443fa0036'
                . '4eaefdaeb08c6628204c4eaefdc04a80671e204c4eaefdc6702a4e75'
                . '0c8701000008660ab7ef000866042f4c00084e7570ff4e7573656d61'
                . '2e726573657400',
            ) . str_repeat("\0", 47);
            $guest = $machine->startHunk(self::codeHunk($code), 'reset a held public semaphore');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame($semaphore, $exec->semaphores->findSemaphore('sema.reset'));
            self::assertSame([], $semaphore->waiters());
            self::assertNull($semaphore->owner);
            self::assertSame(0, $semaphore->nestCount);
            self::assertSame(TaskState::Waiting, $waiter->state);
            self::assertNull($active->semaphore);
            self::assertNull($pending->pendingOn);
            self::assertSame($active, $exec->ports->getMsg($replies));
            self::assertNull($exec->ports->getMsg($replies));

            $exec->remTask($holder);
            self::assertSame([], $deferred->waiters());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSemaphoreRecoveryLetsTheCallerReuseADiscardedBidRecord(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.reset');
            $exec->semaphores->addSemaphore($semaphore);
            $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->wait(1);
            });
            $exec->run();
            // Resetting the target abandons the bid without changing its
            // result or replying. A second Procure reuses the same record.
            $code = pack(
                'H*',
                '2c78000447fa00be204b4eaefdd243fa00a84eaefdae4a806700009a'
                . '28404bfa00d24eaefd664a806700008a2a002b40000e3b7c00180012'
                . '204c224d4eaefde42c2d00146602606cbbec0010666641fa00502d48'
                . 'ff96204b4eaefdc6bcad0014665241ec0014b1ec0010664820454eae'
                . 'fe8c4a80663e204c224d4eaefde420454eaefe8cb08d662cb9ed0014'
                . '6626204c224d4eaefdde20454eaefd60702a4e750c8701000008660a'
                . 'b7ef000866042f4c00084e7570ff4e7573656d612e726573657400',
            ) . str_repeat("\0", 70);
            $guest = $machine->startHunk(self::codeHunk($code), 'reuse a discarded semaphore bid');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertNull($semaphore->owner);
            self::assertSame([], $semaphore->waiters());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSemaphoreRecoveryKeepsAnExistingReplyUntilItIsCollected(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('sema.reset');
            $exec->semaphores->addSemaphore($semaphore);
            $replies = new MsgPort('sema.replies', action: PortAction::Ignore);
            $exec->ports->addPort($replies);
            // Procure replies before Alert resets that same lock. PHP takes
            // the old reply before the guest resubmits the bid.
            $code = pack(
                'H*',
                '2c78000447fa00ac204b4eaefdd243fa008a4eaefdae4a80677c2840'
                . '43fa00874eaefe7a4a80676e4bfa00b62a002b40000e3b7c00180012'
                . '204c224d4eaefde441fa00402d48ff96204b4eaefdc6b9ed00146642'
                . '203c000040004eaefec2204c224d4eaefde420454eaefe8cb08d6626'
                . 'b9ed00146620204c224d4eaefdde702a4e750c8701000008660ab7ef'
                . '000866042f4c00084e7570ff4e7573656d612e72657365740073656d'
                . '612e7265706c69657300',
            ) . str_repeat("\0", 70);
            $guest = $machine->startHunk(self::codeHunk($code), 'collect a reply surviving semaphore reset');
            $exec->run();

            self::assertSame(TaskState::Waiting, $guest->state);
            $bid = $exec->ports->getMsg($replies);
            self::assertInstanceOf(SemaphoreMessage::class, $bid);
            self::assertNull($bid->semaphore);
            self::assertNull($exec->ports->getMsg($replies));
            $exec->signal($guest, 0x4000);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertNull($semaphore->owner);
            self::assertNull($exec->ports->getMsg($replies));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSemaphoreRecoveryCanInitialiseAnUnusedRecord(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Redirect recovery to a new record. The original shows
            // -1 and -2 during each alert, with X set only on the first release.
            // Explicitly reinitialising the original clears its underflow.
            $code = pack(
                'H*',
                '2c78000447fa009049fa00ba204b4eaefdd241fa00542d48ff967a00204b4eaefdc6b1cc'
                . '666c0c2c000f000866640c6bffff000e665c0c85000000016654204b4eaefdc6b1cc664a'
                . '0c6bfffe000e66420c8500000002663a204b4eaefdd24a6b000e662e702a4e754eaefdf0'
                . '0280000000104a8567064a80661660044a80671072ff9245b26b000e660652852f4c0008'
                . '4e7570ff4e75',
            ) . str_repeat("\0", 92);
            $guest = $machine->startHunk(self::codeHunk($code), 'redirected semaphore recovery and nest counts');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddSemaphoreUsesTheInitialiserAndListAtTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Only the alternate ExecBase has the InitSemaphore patch. It must
            // be called and the new node must link exclusively to that base.
            $code = pack(
                'H*',
                '2a7800044dfa00c64dee022e41fa007a3d7c4ef9fdd22d48fdd445ee0214'
                . '41ea00042488254a00081d7c00ff012747fa006e41fa005a2748000a177c'
                . '00f90009224b4eadfda80c860000002a6636b1ca6632b3cb662eb7d2662a'
                . 'b7ea00086624b5eb0004661e41ea0004b1d366160c2e00ff0127660e41ed'
                . '0218b1ed02146604702a4e7570ff4e757c2a4eedfdd273656d612e616c74'
                . '65726e6174650000',
            ) . str_repeat("\0", 1152);
            $guest = $machine->startHunk(self::codeHunk($code), 'AddSemaphore alternate ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertNull($exec->semaphores->findSemaphore('sema.alternate'));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddSemaphoreResumesTheHeadLinkWriteWhileForbidden(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The bad predecessor faults after the tail and node links have
            // changed. A bad name pointer must not affect list insertion.
            $code = pack(
                'H*',
                '2c78000441fa004821c8000845ee021447fa0066257c004000000008277c'
                . '00400000000a224b4eaefda8b3cb661cb7d26618b7ea00086612b5eb0004'
                . '660c0c2e00ff01276604702a4e7570ff4e754a2e01276622b7ea0008661c'
                . '41ea0004b1d366140cab004000000004660a274a0004204a508f4e734afc',
            ) . str_repeat("\0", 46);
            $guest = $machine->startHunk(self::codeHunk($code), 'AddSemaphore head link recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            $published = $exec->semaphores->publicSemaphores();
            self::assertCount(1, $published);
            self::assertNull($published[0]->name);
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddSemaphoreKeepsTheInsertionOrderSelectedFromLivePriorities(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $exec->semaphores->addSemaphore(new SignalSemaphore('sema.existing'));
            // Change the existing node's priority in guest RAM, then add a
            // node that sorts ahead of the edited priority in the guest list.
            $code = pack(
                'H*',
                '2c78000443fa003c4eaefdae4a80672e2440157c00f6000947fa004041fa'
                . '00322748000a177c00fb0009224b4eaefda8b7ee02146608b5d36604702a'
                . '4e7570ff4e7573656d612e6578697374696e670073656d612e6e65770000',
            ) . str_repeat("\0", 46);
            $guest = $machine->startHunk(self::codeHunk($code), 'AddSemaphore live priorities');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(
                ['sema.new', 'sema.existing'],
                array_map(static fn(SignalSemaphore $node): ?string => $node->name, $exec->semaphores->publicSemaphores()),
            );
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddSemaphorePublishesTheRecordFromTheSavedStackSlot(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // InitSemaphore changes the saved A1 to a second record and
            // supplies D6. The alternate name is the one published.
            $code = pack(
                'H*',
                '2c78000447fa008e49fa00b8204b4eaefdd2204c4eaefdd241fa00582748000a41fa0062'
                . '2948000a41fa00322d48fdd47c04224b4eaefda80c860000002a662e43fa00424eaefdae'
                . 'b08c662243fa00244eaefdae4a806616702a4e75b1cb660cb7ef000466062f4c00047c2a'
                . '4e7570ff4e7573656d612e6164642e6f726967696e616c0073656d612e6164642e616c69'
                . '61730000',
            ) . str_repeat("\0", 92);
            $guest = $machine->startHunk(self::codeHunk($code), 'AddSemaphore saved record');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testExecBaseLinksNativeAndGuestPublicSemaphoresInPriorityOrder(): void
    {
        $exec = new Exec();
        try {
            $exec->semaphores->addSemaphore(new SignalSemaphore('native.low', priority: -4));
            $exec->semaphores->addSemaphore(new SignalSemaphore('native.top', priority: 5));
            $machine = $this->machine($exec);
            // The guest inserts its original record between the native entries.
            // It checks both list directions and removes the middle entry through Remove().
            $code = pack(
                'H*',
                '2c78000449ee02140c2c000f000c66784aac0004667247fa008c41fa0070'
                . '2748000a177c00010009224b4eaefda843fa00694eaefdae4a80674eb094'
                . '664a2040b9e800046642b7d0663eb0ab000466382a53bbec00086630b7ed'
                . '0004662a43ec0004b3d56622224b4eaeff0443fa001e4eaefdae4a806610'
                . '2054bbd0660ab1ed0004660470004e7570ff4e7567756573742e6d696464'
                . '6c65006e61746976652e746f700000',
            ) . str_repeat("\0", 46);
            $guest = $machine->startHunk(self::codeHunk($code), 'public semaphore list');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertNull($exec->semaphores->findSemaphore('guest.middle'));
        } finally {
            $exec->shutdown();
        }
    }

    public function testExecBaseUpdatesARepublishedNativeSemaphoreAtItsRetainedAddress(): void
    {
        $exec = new Exec();
        try {
            $semaphore = new SignalSemaphore('old', priority: 5);
            $exec->semaphores->addSemaphore($semaphore);
            $exec->semaphores->addSemaphore(new SignalSemaphore('native.peer'));
            $machine = $this->machine($exec);
            // Keep the address returned by FindSemaphore, then check the new name
            // and list position after native code republishes the same semaphore.
            $code = pack(
                'H*',
                '2c78000449ee021443fa004e4eaefdae4a8067402640b7d4663a70104840'
                . '4eaefec2204c43fa00364eaefeecb7c066240c2b00f90009661c2054b7d0'
                . '6616b7ec0008661043fa00124eaefdae4a80660470004e7570ff4e756f6c'
                . '64006e61746976652e72657075626c697368656400',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'republished public semaphore');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            $exec->semaphores->remSemaphore($semaphore);
            $semaphore->name = 'native.republished';
            $semaphore->priority = -7;
            $exec->semaphores->addSemaphore($semaphore);
            $exec->signal($guest, 0x100000);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCanReleaseANativeSemaphoreObtainedFromTheListAfterUnpublication(): void
    {
        $exec = new Exec();
        try {
            $semaphore = new SignalSemaphore('native.removed');
            $exec->semaphores->addSemaphore($semaphore);
            $machine = $this->machine($exec);
            // Obtain the native semaphore directly from the list. After it is
            // unpublished, the same address remains usable until the lock is released.
            $code = pack(
                'H*',
                '2c78000449ee02144a946732265443ec0004b7c96728204b4eaefdcc7010'
                . '48404eaefec243ec0004b3d466120c6b0001000e660a204b4eaefdc67000'
                . '4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'hold an unpublished semaphore');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertSame($guest, $semaphore->owner);

            $exec->semaphores->remSemaphore($semaphore);
            $exec->signal($guest, 0x100000);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertNull($semaphore->owner);
        } finally {
            $exec->shutdown();
        }
    }

    public function testAddSemaphoreCallsThePatchedInitSemaphoreVector(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patch checks A0, records the call and chains to the original
            // initialiser. AddSemaphore must then publish the same record.
            $code = pack(
                'H*',
                '2c780004224e307cfdd245fa0046200a4eaefe5c41fa0050208043fa0058'
                . '41fa004c2348000a4eaefda841fa003e0c100001661a43fa00364eaefdae'
                . '41fa0036b1c0660a22484eaefda270004e7570ff4e7543fa0020b1c96606'
                . '43fa000e52112f3a00044e750000000000007061746368656400',
            ) . str_repeat("\0", 46);
            $guest = $machine->startHunk(self::codeHunk($code), 'patched semaphore initialiser');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testPublicSemaphoreMirrorSurvivesAWaitingNativeTaskWithGuestRamFull(): void
    {
        $exec = new Exec();
        try {
            $semaphore = new SignalSemaphore('native.full');
            $exec->semaphores->addSemaphore($semaphore);
            $holder = $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                try {
                    $exec->wait(0x100000);
                } finally {
                    $exec->semaphores->releaseSemaphore($semaphore);
                }
            });
            $exec->run();
            $machine = $this->machine($exec);
            // Fill guest RAM, then check the native semaphore's queue count and
            // empty guest wait list after a new native waiter has queued.
            $code = pack(
                'H*',
                '2c780004720248414eaeff2872004eaeff3a4a80672c701048404eaefec2'
                . '43fa00264eaefdae4a80671820400c680001002c660e43e80014b3e80010'
                . '660470004e7570ff4e756e61746976652e66756c6c00',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'full RAM semaphore observer');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            $waiter = $exec->addTask(new Task('waiter'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            self::assertSame(TaskState::Waiting, $waiter->state);

            $exec->signal($guest, 0x100000);
            $exec->run();
            self::assertSame(0, $machine->exitCode($guest));
            $exec->signal($holder, 0x100000);
            $exec->run();

            self::assertSame(TaskState::Removed, $waiter->state);
            self::assertNull($semaphore->owner);
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCanPublishSemaphoresAndLockAnIntrusiveList(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $image = pack(
                'H*',
                '000003f300000000000000020000000000000001000000310000001b0000'
                . '03e9000000312c78000447f90000000049f90000002e204b4eaefdd20c2b'
                . '000f00086600009441fa00942948000a224c4eaefda843fa00864eaefdae'
                . 'b08c66000078224c4eaefda243fa00724eaefdae4a806600006445f90000'
                . '005c41ea00042488254a0008204a224b4eaeff0a204a224c4eaeff0a204a'
                . '4eaefdba0c6b0001000e660000340c6c0001000e6600002a204a4eaefdb4'
                . '204b4eaefd5a4aab0028660000160c6b0001000e6600000c204b4eaefdc6'
                . '70004e7570ff4e7567756573742e6c6f636b00004e71000003f700030001'
                . '0006000c00520000000003f2000003eb0000001b000003f2',
            );
            $guest = $machine->startHunk($image, 'semaphore list');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertNull($exec->semaphores->findSemaphore('guest.lock'));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestReleaseSemaphoreListResumesTheSuccessorReadAtTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs A0 at the faulting successor read.
            // Both release callbacks run at the alternate ExecBase.
            $code = pack(
                'H*',
                '2a7800044dfa030443fa007e3d7c4ef9fdc62d49fdc843fa005e21c90008'
                . '41fa009c20bc0040000043fa009e45fa009e228a43e8000424897c007e00'
                . '243c123456784eadfdb443fa02c2bdc9662443fa0070b1c9661c0c821234'
                . '567866140c8600000001660c0c87000000026604702a4e7570ff4e75b1fc'
                . '00400000660641fa00485286508f4e730caf12345678000466264a87660e'
                . '43fa0030b1c9661a43fa002c600c43fa0026b1c9660c43fa0012b3c26604'
                . '52874e757eff4e75',
            ) . str_repeat("\0", 910);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore release list fault recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'exclusive')]
    #[TestWith([true], 'shared')]
    public function testGuestSemaphoreAttemptsResumeTheQueueWriteAtTheLiveExecBase(bool $shared): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The faulting queue increment uses the caller's Forbid state.
            // Uncontended exclusive acquisition uses the caller's ThisTask.
            $vector = $shared ? 'fd30' : 'fdc0';
            $code = pack(
                'H*',
                '2a78000441fa00b64eadfdd24dfa00de49fa021a2d4c01143d7cffff0126'
                . '43fa008421c90008207c004000007c001e3a02044ead' . $vector . '0c8000000001'
                . '66620c8600000001665a45fa0074b1ca66520c6effff0126664a0c6a0001'
                . '000e66424a6a002c663c4a076608b9ea0028663260064aaa0028662a47fa'
                . '01b8254b0028204a4ead' . $vector . '4a8066184a6a002c66120c6a0001000e660a'
                . 'b7ea00286604702a4e7570ff4e754a2e0127660a0c2d00ff012766025286'
                . '41fa0006508f4e73',
            ) . str_repeat("\0", 376) . chr((int) $shared);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore attempt fault recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestReleaseSemaphoreListPreservesD2AndReturnsTheTailCursor(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both paths leave A0 at the tail and set N from the restored D2.
            $code = pack(
                'H*',
                '2c78000447fa009449eb0004268c274b00087e016136663045fa008c'
                . '204a4eaefdd2204a4eaefdcc204b224a4eaeff0a7e02611866124a6a'
                . '000e660c0c6affff002c6604702a4e7520074e75204b203caa112233'
                . '223cbb445566243ccc77889944fc001b4eaefdb448e780004eaefdf0'
                . '28004cdf0001b1cc661e0c4400184e7166160c80aa112233660e0c81'
                . 'bb44556666060c82cc7788994e75',
            ) . str_repeat("\0", 58);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore release list return state');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestReleaseSemaphoreListUsesTheCurrentVectorForEachNode(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The first hook unlinks its node and replaces the vector. The second hook
            // skips a release, then chains on the last node. Each call sees the saved successor.
            $code = pack(
                'H*',
                '2c78000447fa011a49fa01444bfa016e204b4eaefdd2204c4eaefdd220'
                . '4d4eaefdd245fa00ee41ea00042488254a0008204a224b4eaeff0a204a'
                . '224c4eaeff0a204a224d4eaeff0a204a4eaefdba224e41fa0052200830'
                . '7cfdc64eaefe5c41fa00aa2080742a204a4eaefdb40c820000002a662c'
                . '4a6b000e66260c6c0001000e661e4a6d000e6618203a00840c80000000'
                . '03660c204c227a00724e9170004e7570ff4e75b1cb6656b48c665243fa'
                . '00605291224b4eaeff044293224e41fa00102008307cfdc64eaefe5c20'
                . '4b602a43fa003e0c9100000001660cb1cc6620b48d661c52914e75b1cd'
                . '661443ea0004b489660c43fa001a5291227a00104ed143fa000e22bcff'
                . 'ffffff4e75',
            ) . str_repeat("\0", 160);
            $guest = $machine->startHunk(self::codeHunk($code), 'patched semaphore list release');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestReleaseSemaphoreListFollowsTheLiveSuccessorAndRestoresTheSavedD2(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The release hook uses D2 to skip the middle node and edits the
            // caller's saved D2. The restored value sets N on return.
            $code = pack(
                'H*',
                '2c78000447fa009e49fa00a64bfa00aa43fa00ae41eb0004268c27490008288d2a892288'
                . '41fa003c2d48fdc87c007e00243c10203040204b4eaefdb46a620c8288aa1234665a0c86'
                . '0000000266520c870000002a664a43eb0004b1c96642702a4e75b1cc671643fa0058b1c9'
                . '662e43eb0004b489662652867e2a4e750caf1020304000046616b48d66122f7c88aa1234'
                . '000443fa002c240952864e757cf04e7570ff4e75',
            ) . str_repeat("\0", 36);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore list live successor');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestProcureAndVacateAlertOnAnObsoleteSemaphoreLayout(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // A nonzero wait-queue tail identifies the old record. Both calls reach the
            // current Alert vector before changing the bid or forbidding task switches.
            $code = pack(
                'H*',
                '2c780004224e41fa00742008307cff944eaefe5c47fa00ae49fa00c641'
                . 'eb0018274800147a017e2b7011204b224c4eaefde40c870000002b663e'
                . '7a02204b224c4eaefdde0c870000002b662c203a00720c800000000266'
                . '200cac11223344000866160cac556677880014660c0c2e00ff01276604'
                . '70004e7570ff4e75b1cb6634b3cc66300c878100001066280c2e00ff01'
                . '2766200c8500000001660a0c800000001166106006b0ab0014660841fa'
                . '001252904e7541fa000a20bcffffffff4e75',
            ) . str_repeat("\0", 40) . pack('N4', 0x11223344, 0, 0, 0x55667788);
            $guest = $machine->startHunk(self::codeHunk($code), 'obsolete semaphore alert');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestObsoleteSemaphoreAlertsExposeTheSavedD7(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Both alerts enter with the sign flag set and the old D7 on
            // the stack. A returning hook changes D6 and the live D7.
            $code = pack(
                'H*',
                '2c78000441fa00502d48ff9647fa006a49fa008e277c0000001100147e217c00204b224c'
                . '4eaefde40c860000002a66440c8700000021663c7c00204b224c4eaefdde0c860000002a'
                . '662a0c87000000216622702a4e756a180c878100001066100caf00000021000466067c2a'
                . '7e374e757cff4e7570ff4e75',
            ) . str_repeat("\0", 72);
            $guest = $machine->startHunk(self::codeHunk($code), 'obsolete semaphore saved D7');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestProcureAndVacateExposePatchedVectorRegistersAndScheduleQueuedBids(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Inspect the grant, the release of a granted bid and the withdrawal.
            // A queued Procure has no reply, but its Permit must run pending Schedule.
            $code = pack(
                'H*',
                '2c78000447fa024649fa02324bfa026c204b4eaefdd24eaefd664a80'
                . '670001062a002b40000e2b7c00000001000a296efe88000441fa00f2'
                . '2d48fe88296efdc8000841fa01562d48fdc8296effd8000c41fa018e'
                . '2d48ffd87c01204b224d203c11223344223c556677884eaefde40c14'
                . '0001660000b020454eaefe8cb08d660000a47c02204b224d223c5566'
                . '77884eaefdde0c2c000100016600008a4a6b000e66000082204b4eae'
                . 'fdcc7c03204b224d203c11223344223c556677883d7c800001244eae'
                . 'fde40c2c00010002665645eb0010b1ca664e45eb0014b08a6646b3cd'
                . '66420c8100000001663a7c04204b224d223c556677884eaefdde0c14'
                . '0002662420454eaefe8cb08d661a0c6b0001000e6612204b246c0008'
                . '4e9220454eaefd60702a4e7520064e7548e70820610000fe4a846658'
                . 'b3cd66544a2e0127664e4aad000866480c86000000016618b1cb663c'
                . '4a8066380c81000000016630b7ed0014662a60240c86000000046620'
                . '45eb0014b1ca6618b08d6614b28d66104aad0014660ab5eb00106604'
                . '5214600418bc00ff4cdf04102f2c00044e7548e708206100008c0c84'
                . '000000146626b1cb662245eb0014b3ca661a4a806616b28d66124a2e'
                . '0127660c4aad00146606522c00016006197c00ff00014cdf04102f2c'
                . '00084e7548e700200c8600000003663245eb0010b1ca662a45eb0014'
                . 'b08a66220c8100000001661ab3d0661645fa0070b3ca660e0c2e00ff'
                . '01276606522c00026006197c00ff0002245f2f2c000c4e7548e78000'
                . '4eaefdf028004cdf00014e75',
            ) . str_repeat("\0", 80) . pack('nN', 24, 0);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore bid callback registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'static bid returned through the live ReplyMsg vector')]
    #[TestWith([1], 'repair the obsolete-layout check before creating the bid')]
    #[TestWith([2], 'untracked message releases its semaphore through live A6')]
    #[TestWith([3], 'repair a fault while Vacate follows the waiting list')]
    public function testGuestProcureAndVacateUseLiveRecordsAndVectors(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both stock entries are called with a different A6. The bid
            // occupies static RAM and the last case starts with a raw hold.
            $code = pack('n', 0x7E00 | $mode) . pack(
                'H*',
                '2a7800042c4d49fa014a204c4eadfdd24eadfd664a80670000fa26404dfa'
                . '039c1d7c00ff01271d7c00ff01262d6d0114011441fa00e23d7c4ef9fe86'
                . '2d48fe8841fa00e23d7c4ef9fdc62d48fdc841fa00e221c80008227c0001'
                . '0000234b000e337c001800127c000c0700026740204c0c0700016606207c'
                . '004000004eadfde40c86000000016600008a204b2f0e2c4d4eadfe8c2c5f'
                . '0c80000100006674b9f900010014666c227c0001000060182f0e2c4d204c'
                . '4eadfdcc2c5f227c00010000234c00147c010c0700036608297c00400000'
                . '0010204c4eadfdde0c86000000026630227c000100004aa9001466244a6c'
                . '000e661e0c2e00ff012766160c07000167060c0700036606080700086704'
                . '702a4e7570ff4e7552862f0e2c4d4eadfe862c5f4e7552862f0e2c4d4ead'
                . 'fdc62c5f4e750807000866da08c700080c0700036704204c600843ec0014'
                . '29490010508f4e73',
            ) . str_repeat("\0", 46 + 570 + 0x280);
            $guest = $machine->startHunk(self::codeHunk($code), 'static semaphore bid and alternate ExecBase');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestProcureDeliversAContendedBidToAStaticReplyPort(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both the bid and its private reply port are in static RAM.
            // Releasing the exclusive hold must deliver the queued shared bid.
            $code = pack(
                'H*',
                '2c78000449fa0080204c4eaefdd22a7c00010000267c00010040177c0004'
                . '0008177c0002000e41eb001443e800042089214800082b4b000e3b7c0018'
                . '00122b7c00000001000a204c4eaefdcc204c224d4eaefde4bbec00106628'
                . '204c4eaefdc6204b4eaefe8cb08d6618b9ed00146612204c224d4eaefdde'
                . '4a6c000e6604702a4e7570ff4e75',
            ) . str_repeat("\0", 46);
            $guest = $machine->startHunk(self::codeHunk($code), 'static reply port on a contended semaphore bid');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestProcureAndVacateReturnLiveCallbackRegisters(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // ReplyMsg returns D6 on a grant and a withdrawal. The release
            // of a granted bid returns D5 from ReleaseSemaphore.
            $code = pack(
                'H*',
                '2c78000447fa00ce49fa00f8204b4eaefdd24eaefd664a80670000ae2a40294d000e397c'
                . '0018001241fa00a220aefe8841fa009e20aefdc841fa007e2d48fe8841fa007e2d48fdc8'
                . '7c047a05204b224c4eaefde40c860000002a666c204d4eaefe8cb08c6662204b224c4eae'
                . 'fdde0c850000002b6652204b4eaefdcc297c00000001000a204b224c4eaefde47c06204b'
                . '224c4eaefdde0c860000002a662a204d4eaefe8cb08c6620204b4eaefdc6204d4eaefd60'
                . '702a4e757c2a207a00104ed07a2b247a000c4ed270ff4e75',
            ) . str_repeat("\0", 78);
            $guest = $machine->startHunk(self::codeHunk($code), 'semaphore bid live callback registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestProcureAndVacateUseTheCurrentReplyAndReleaseVectors(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // An immediate grant calls ReplyMsg, and its Vacate calls ReleaseSemaphore.
            // Cancelling a queued bid calls ReplyMsg with the semaphore pointer cleared.
            // The hooks see the updated bid while task switching is forbidden.
            $code = pack(
                'H*',
                '2c78000447fa016649fa0190204b4eaefdd24eaefd664a80670000ce2a'
                . '40294d000e224e41fa00c62008307cfe864eaefe5c41fa01282080224e'
                . '41fa00f02008307cfdc64eaefe5c41fa011620807601204b224c4eaefd'
                . 'e4203a010a0c800000000166000084204d4eaefe8cb08c66787602204b'
                . '224c4eaefdde203a00ec0c800000000166624a6b000e665c204b4eaefd'
                . 'cc297c00000001000a204b224c4eaefde4203a00c00c8000000001663a'
                . '7603204b224c4eaefdde203a00aa0c80000000026624204d4eaefe8cb0'
                . '8c661a204b227a008e4e91204d4eaefd600c2e00ff0127660470004e75'
                . '70ff4e75b3cc662c4a2e012766260c83000000016608b7ec0014661860'
                . '0e0c8300000003660e4aac0014660841fa004e5290600a41fa004620bc'
                . 'ffffffff207a00344ed0b1cb661c4a2e012766160c8300000002660e4a'
                . 'ac0014660843fa00225291600a43fa001a22bcffffffff227a00084ed1',
            ) . str_repeat("\0", 80) . pack('nN', 24, 0);
            $guest = $machine->startHunk(self::codeHunk($code), 'patched semaphore bid');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false,
        '000003f3000000000000000200000000000000010000002c000000060000'
        . '03e90000002c2c78000443fa009c4eaefdae4a806700008e28404eaefd66'
        . '4a8067000082264045f900000000254b000e257c00000001000a357c0018'
        . '0012204c224a4eaefde4200ab0ac001066000056202a0014b0ae01146600'
        . '004a204b4eaefe80204b4eaefe8cb08a660000380c2a000700086600002e'
        . '202a0014b08c660000244aac00286600001c204c224a4eaefdde4aaa0014'
        . '6600000c204b4eaefd6070004e7570ff4e756e61746976652e6c6f636b00'
        . '4e71000003f70001000100220000000003f2000003eb00000006000003f2',
    ], 'grant and release shared bid')]
    #[TestWith([true,
        '000003f30000000000000002000000000000000100000027000000060000'
        . '03e9000000272c78000443fa008a4eaefdae4a806700007c28404eaefd66'
        . '4a8067000070264045f900000000254b000e257c00000001000a357c0018'
        . '0012204c224a4eaefde4200ab0ac001066000044202a0014b0ae01146600'
        . '0038204c224a4eaefdde204b4eaefe80204b4eaefe8cb08a6600001e0c2a'
        . '00070008660000144aaa00146600000c204b4eaefd6070004e7570ff4e75'
        . '6e61746976652e6c6f636b00000003f70001000100220000000003f20000'
        . '03eb00000006000003f2',
    ], 'cancel pending bid')]
    public function testGuestProcureAndVacateUseTheOriginalBidAndReplyPort(bool $cancel, string $program): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('native.lock');
            $exec->semaphores->addSemaphore($semaphore);
            $host = $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->wait(1 << 20);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            $guest = $machine->startHunk(pack('H*', $program), 'guest bidder', priority: 5);
            $exec->run();
            self::assertSame($cancel ? TaskState::Removed : TaskState::Waiting, $guest->state);
            self::assertCount($cancel ? 0 : 1, $semaphore->waiters());
            self::assertSame($host, $semaphore->owner);

            $exec->signal($host, 1 << 20);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertSame(0, $semaphore->nestCount);
            self::assertSame([], $semaphore->waiters());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSharedBidQueuesBehindItsOwnExclusiveHoldAndVacateLeavesOneReply(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000002600000012'
                . '000003e9000000262c78000449f900000000204c4eaefdd2204c4eae'
                . 'fdcc4eaefd664a806776264045f90000002e254b000e257c00000001'
                . '000a357c00180012204c224a4eaefde4b5ec0010664e0c6c0001000e'
                . '6646204c4eaefdc6b9ea0014663a0c2a000700086632204c224a4eae'
                . 'fdde4aaa001466244a2a0008661e204b4eaefe8cb08a6614204b4eae'
                . 'fe8c4a80660a204b4eaefd6070004e7570ff4e75000003f700020001'
                . '0006002200000000000003f2000003eb00000012000003f2',
            );
            $guest = $machine->startHunk($program, 'guest bidder');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'only the two bids')]
    #[TestWith([true], 'an unrelated waiter remains queued')]
    public function testGuestExclusiveBidsCountTheLaterHandoffTwiceWithoutChangingTheQueueCount(bool $withWaitingTask): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            $semaphore = new SignalSemaphore('sema.repeat');
            $exec->semaphores->addSemaphore($semaphore);
            // Both replies see the same queue count even though the second
            // exclusive bid contributes two holds.
            $ownerCode = pack(
                'H*',
                '2c78000449fa00a843fa00984eaefdae4a80673e2a40204d4eaefdcc'
                . '296efe88000441fa00322d48fe88700148404eaefec2206d00102968'
                . '00140008204d223c123456784eaefdc60c1400026604702a4e7570ff'
                . '4e75b5cd663c4a806638bbe900146632303a0054b06d002c66284a14'
                . '66120c8112345678661c0c6d0001000e6614600eb2ac0008660c0c6d'
                . '0003000e66045214600418bc00ff70002f2c00044e7573656d612e72'
                . '6570656174',
            ) . str_repeat("\0", 13) . pack('n', $withWaitingTask ? 2 : 1);
            $owner = $machine->startHunk(self::codeHunk($ownerCode), 'exclusive semaphore release');
            $exec->run();
            $bidRecord = str_repeat("\0", 18) . pack('nN', 24, 0);
            $bidderCode = pack(
                'H*',
                '2c78000443fa010a4eaefdae4a80670000fc2a404eaefd664a806700'
                . '00f02a003c3a012a47fa00f649fa010a2745000e2945000e204d224b'
                . '4eaefde4204d224c4eaefde420454eaefe8020454eaefe8cb08b6600'
                . '00b820454eaefe8cb08c660000ac0c6d0003000e660000a2bc6d002c'
                . '6600009a204d224b4eaefdde0c6d0002000e660000885346bc6d002c'
                . '667e204d224c4eaefdde0c6d0001000e666e5346bc6d002c6666204d'
                . '4eaefdc64a6d000e665a5346bc6d002c66520c46ffff6728204d4eae'
                . 'fdc04a806642204d4eaefd300c800000000166340c6dffff002c662c'
                . '204d4eaefdc6601a204d4eaefdc00c80000000016616204d4eaefdc6'
                . 'bc6d002c660a20454eaefd60702a4e7570ff4e7573656d612e726570'
                . '656174',
            ) . str_repeat("\0", 1) . $bidRecord . $bidRecord . pack('n', $withWaitingTask ? 2 : 1);
            $bidder = $machine->startHunk(self::codeHunk($bidderCode), 'two bids from one task');
            $exec->run();
            self::assertSame($owner, $semaphore->owner);
            self::assertSame(TaskState::Waiting, $bidder->state);
            $unrelated = null;
            if ($withWaitingTask) {
                $unrelated = $exec->addTask(new Task('unrelated waiter'), static function () use ($exec, $semaphore): void {
                    $exec->semaphores->obtainSemaphore($semaphore);
                    $exec->semaphores->releaseSemaphore($semaphore);
                });
                $exec->run();
            }

            $exec->signal($owner, 1 << 16);
            $exec->run();

            self::assertSame(42, $machine->exitCode($owner));
            self::assertSame(42, $machine->exitCode($bidder));
            self::assertSame(0, $semaphore->nestCount);
            if ($unrelated !== null) {
                self::assertSame(TaskState::Waiting, $unrelated->state);
                self::assertCount(1, $semaphore->waiters());
                $exec->remTask($unrelated);
            }
            self::assertSame([], $semaphore->waiters());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExclusiveBidAlsoWakesTheBiddersBlockingObtain(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $semaphore = new SignalSemaphore('native.lock');
            $exec->semaphores->addSemaphore($semaphore);
            $host = $exec->addTask(new Task('holder'), static function () use ($exec, $semaphore): void {
                $exec->semaphores->obtainSemaphore($semaphore);
                $exec->wait(1 << 20);
                $exec->semaphores->releaseSemaphore($semaphore);
            });
            $exec->run();
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000001f00000006'
                . '000003e90000001f2c78000443fa00684eaefdae4a80675a28404eae'
                . 'fd664a806750264045f900000000254b000e357c00180012204c224a'
                . '4eaefde4204c4eaefdcc0c6c0002000e6628204b4eaefe8cb08a661e'
                . 'b9ea00146618204c4eaefdc6204c224a4eaefdde204b4eaefd607000'
                . '4e7570ff4e756e61746976652e6c6f636b004e71000003f700010001'
                . '001e0000000003f2000003eb00000006000003f2',
            );
            $guest = $machine->startHunk($program, 'guest bidder', priority: 5);
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertCount(2, $semaphore->waiters());

            $exec->signal($host, 1 << 20);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertSame(0, $semaphore->nestCount);
            self::assertSame([], $semaphore->waiters());
        } finally {
            $exec->shutdown();
        }
    }

    public function testAddTaskUsesTheSuppliedStackAndFinaliserBeforeReturningToTheCreator(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The higher-priority child sees zeroed registers and the argument at tc_SPReg.
            // Its explicit finaliser increments the result and removes the child.
            $binary = pack(
                'H*',
                '000003f30000000000000002000000000000000100000027000000480000'
                . '03e9000000272c78000449f900000000197c0005000941fa007c2948000a'
                . '41f90000005c2948003a41f90000011c2948003e518820bc112233442948'
                . '0036224c45fa002247fa003c4eaefee6b08c66100c2c0006000f66082039'
                . '0000011c4e7570ff4e754a80660e2008660a23ef00040000011c4e7523fc'
                . 'ffffffff0000011c4e7552b90000011c2c78000493c94eaefee04afc6368'
                . '696c64207461736b00004e71000003f7000700010006001a00240054006a'
                . '0076007e0000000003f2000003eb00000048000003f2',
            );
            $creator = $machine->startHunk($binary, 'creator');

            $exec->run();

            self::assertSame(0x11223345, $machine->exitCode($creator));
            self::assertNull($exec->findTask('child task'));
        } finally {
            $exec->shutdown();
        }
    }

    public function testChildCanReadItsInheritedHunksAfterTheCreatorExits(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $memoryProbe = self::codeHunk(pack('n*', 0x2C78, 4, 0x7200, 0x4EAE, 0xFF28, 0x4E75));
            $before = $machine->startHunk($memoryProbe, 'memory probe');
            $exec->run();
            $available = $machine->exitCode($before);
            self::assertIsInt($available);
            self::assertGreaterThan(0, $available);
            $binary = pack(
                'H*',
                '000003f3000000000000000300000000000000020000001a000000010000'
                . '0047000003e90000001a2c78000443f900000000137c00fb000941fa0044'
                . '2348000a41f90000005c2348003a41f90000011c2348003e2348003645fa'
                . '001c97cb4eaefee60c290003000f66084a806704700d4e7570ff4e752039'
                . '000000004e75737572766976696e67206368696c64004e71000003f70001'
                . '00010050000300020006001a002400000000000003f2000003ea00000001'
                . '11223344000003f2000003eb00000047000003f2',
            );
            $creator = $machine->startHunk($binary, 'creator');
            $child = null;
            $exec->addTask(new Task('observer', -1), static function () use ($exec, $machine, &$child, $creator): void {
                self::assertSame(13, $machine->exitCode($creator));
                $child = $exec->findTask('surviving child');
                self::assertInstanceOf(Task::class, $child);
                self::assertSame(TaskState::Ready, $child->state);

                // A fresh run allocates and clears a stack while the child is still ready.
                $competitor = $machine->startHunk(self::codeHunk(pack('n*', 0x7029, 0x4E75)), 'competing allocation');
                self::assertSame(41, $machine->exitCode($competitor));
            });

            $exec->run();

            self::assertInstanceOf(Task::class, $child);
            self::assertSame(0x11223344, $machine->exitCode($child));
            $after = $machine->startHunk($memoryProbe, 'memory probe');
            $exec->run();
            self::assertSame($available, $machine->exitCode($after));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([
        '000003f3000000000000000200000000000000010000002a000000010000'
        . '03e90000002a2c78000472004eaeff282a0041fa007a4eaeff224a806f60'
        . '2a40286d0010197c00050009222d00182941003a0681000000c02941003e'
        . '2941003641ec004a43e80004208921480008224d4eaeff10224c45fa002a'
        . '97cb4eaefee6b08c661a72004eaeff28b08566100cb90000006300000000'
        . '660470004e7570ff4e7523fc00000063000000004e750000000000000000'
        . '0000000000000002000100010000005c00010001000000c0000003f70002'
        . '0001006e008200000000000003f2000003eb00000001000003f2',
    ], 'normal task return')]
    #[TestWith([
        '000003f3000000000000000200000000000000010000002b000000010000'
        . '03e90000002b2c78000472004eaeff282a0041fa007c4eaeff224a806f62'
        . '2a40286d0010197c00fc0009222d00182941003a0681000000c02941003e'
        . '2941003641ec004a43e80004208921480008224d4eaeff10224c45fa002c'
        . '97cb4eaefee6b08c661c224c4eaefee072004eaeff28b085660c4ab90000'
        . '0000660470004e7570ff4e7523fc00000063000000004e75000000000000'
        . '00000000000000000002000100010000005c00010001000000c04e710000'
        . '03f7000200010070008400000000000003f2000003eb00000001000003f2',
    ], 'removal before first dispatch')]
    public function testGuestTaskMemoryEntriesAreReclaimedEvenIfItNeverRuns(string $program): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The caller allocates the TCB and stack with AllocEntry and links the list to
            // the child. Both variants check AvailMem and whether the child actually ran.
            $creator = $machine->startHunk(pack('H*', $program), 'creator with memory entries');

            $exec->run();

            self::assertSame(0, $machine->exitCode($creator));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'the new ready head is rescheduled')]
    #[TestWith([1], 'allocation failure leaves the task unqueued')]
    public function testAddTaskUsesTheCurrentAllocVecAndRescheduleVectors(int $failAllocation): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // AllocVec sees TS_ADDED and supplies tc_ETask. Reschedule sees the
            // child at the head of TaskReady before it runs, with nesting restored.
            $code = pack('n*', 0x2C78, 4, 0x7C00 | $failAllocation) . pack(
                'H*',
                '49fa01124bfa011a41fa01722b48003a43e801002b490036'
                . '2b49003e1b7c000a00091b7c0008000e296efd56000841fa00562d48fd56'
                . '41fa00802d48ffd2224d45fa00a897cb4eaefee64a866616b08d66300c94'
                . '0000000366284aac00046722702a4e754a80661a0c940000000166124aad'
                . '0022660c0c2d0001000f6604702a4e7570ff4e750c800000005666520c81'
                . '00010001664ab3cd66460c2d0001000f663e52944a86660c206c00084e90'
                . '294000044e7570004e75b3cd6624bbee0196661e0c6effff012666160c94'
                . '00000001660e0c2d0003000f6606529470634e7528bcfffffffe70004e75'
                . '41fa00280c900000000266162c780004226e011420290022b0a800046604'
                . '52904e7520bcfffffffd4e75',
            ) . str_repeat("\0", 360);
            $guest = $machine->startHunk(self::codeHunk($code), 'patched extended task creation');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testExtendedAddTaskUsesTheLiveExecBaseThroughPermit(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Both callbacks and the extension's parent and counter use the
            // supplied ExecBase. Permit returns to the ordinary task scheduler.
            $code = pack(
                'H*',
                '2a7800042c4d4eaeff7c7056223c000100014eaefd544a80670000a028404dfa038247fa05c241fa0622'
                . '2748003a41fa081a274800362748003e177c0008000e177c00f800091d7c00ff01272d7c123456780114'
                . '2d7c0000007202403d7c4ef9fd5441fa00602d48fd563d7c4ef9ff7641fa00702d48ff78224b45fa0076'
                . '97cb7c004eb816e62c4d0c8600000001662a47fa0554b7c06622b9eb0022661c0cac0000007300186612'
                . '0cac12345678001466084eaeff76702a4e752c4d4eaeff7670ff4e75b3ef000466140c8000000056660c'
                . '0c81000100016604200c4e7570004e754a2e01276606532e01277c012c4d4e7570004e75',
            ) . str_repeat("\0", 1876);
            $guest = $machine->startHunk(self::codeHunk($code), 'extended task with a live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAddTaskBuildsTheInitialFrameAndUsesTheLiveReadyList(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Inspect the child's inherited defaults and saved context before
            // dispatch, then let its entry and the selected finaliser run.
            $code = pack(
                'H*',
                '2a7800042c4d4eaeff7c4dfa017c49fa031a41fa037a2948003a41fa0572294800362948003e197c0005'
                . '0009297cffffffff0016297cffffffff001a297cffffffff001e297cffffffff00221d7c00ff01262d7c'
                . '80000010013c3d7c4321014041fa00da2d48013041fa00d22d48013441fa00d42d48013847ee019641eb'
                . '00042688274b00083d7c4ef9ffd041fa009e2d48ffd27c00224c45fa00a497cb4eb816e60c8600000001'
                . '6678b9c0667447ee0196b9d3666cb7ec000466660cac800000100012665c202c001680ac001a80ac001e'
                . '664e0cac4321000000226644206e0130b1ec0032663a206e0134b1ec002a6630246c003641fa0046b1d2'
                . '66244a6a0004661e41fa0040b1ea004266142c4d4eaeff7641fa00400c100002660a702a4e752c4d4eae'
                . 'ff7670ff4e75660ab9ef000466047c014e757cff4e754e7541fa001652104e7541fa000e52102c780004'
                . '93c94eeefee0',
            ) . str_repeat("\0", 1080);
            $guest = $machine->startHunk(self::codeHunk($code), 'AddTask frame and ready list at live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAddTaskResumesWritingTheInitialFrameAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair the first stack write, then verify both entries of the frame.
            $code = pack(
                'H*',
                '2c7800044eaeff7c41fa006821c8000849fa006c41fa00c82948003a41fa02c02948003e297c00400004'
                . '0036197c00fb000945fa004847fa0044224c7e004eaefee60c87000000016620b9c0661c206c0036b5d0'
                . '6614b7e80042660e224c4eaefee04eaeff76702a4e754eaeff7670ff4e75528741fa0268508f4e734e75',
            ) . str_repeat("\0", 608);
            $guest = $machine->startHunk(self::codeHunk($code), 'AddTask frame write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAddTaskClearsTheIncomingFlagsOnAPlainTask(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Forbid while adding the child so the creator can inspect tc_Flags.
            $code = pack(
                'H*',
                '2c7800044eaeff7c49fa003a41fa00922948003a41fa028a29480036'
                . '2948003e197c0001000e224c45fa001697cb4eaefee67e001e2c000e'
                . '4eaeff7620074e7570004e75',
            ) . str_repeat("\0", 604);
            $guest = $machine->startHunk(self::codeHunk($code), 'plain AddTask clears flags');
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testExtendedAddTaskMasksTheIncomingFlagsBeforeAllocVecCanFail(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched allocator records tc_Flags and returns a failed allocation.
            $code = pack(
                'H*',
                '2c78000443fa003041fa00222d48fd56137c00c9000e95ca97cb4eae'
                . 'fee64a806606103805004e7570ff4e7511e9000e050070004e75',
            ) . str_repeat("\0", 92);
            $guest = $machine->startHunk(self::codeHunk($code), 'extended AddTask clears flags');
            $exec->run();

            self::assertSame(8, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testExtendedAddTaskUsesTheTaskEntryAndFinaliserReturnedThroughAllocVec(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AllocVec inspects and replaces the task pointer saved on the stack.
            // Its live A2 and A3 select a replacement entry and finaliser.
            $code = pack(
                'H*',
                '2c7800044eaeff7c21eefd56050041fa00622d48fd5643fa00a6137c'
                . '0008000e49fa00f8197c0008000e197c0001000941fa01442948003a'
                . '41fa033c294800362948003e45fa005897cb4eaefee62d780500fd56'
                . 'b08c66124aac002267104eaeff767000303805044e7570ff4e7570fe'
                . '4e750c290008000e6618b3ef000466122f4c000445fa001047fa001c'
                . '207805004ed070004e7531fc000105044e7531fc000905044e750c78'
                . '00010504660631fc002a05042c78000493c94eeefee0',
            ) . str_repeat("\0", 696);
            $guest = $machine->startHunk(self::codeHunk($code), 'extended AddTask reads the AllocVec frame');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0x7FFFFFFE, 0x7FFFFFFF, 1024], 'signed overflow resets the counter to 1024')]
    #[TestWith([0xFFFFFFFF, 0, 1], 'unsigned carry wraps to zero')]
    public function testExtendedAddTaskReadsAndUpdatesTheLiveExecBaseTaskId(int $counter, int $firstId, int $secondId): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Write ex_TaskID and compare it with each of two new ETask IDs.
            $first = sprintf('%08x', $firstId);
            $second = sprintf('%08x', $secondId);
            $code = pack(
                'H*',
                '2c7800044eaeff7c2d7c' . sprintf('%08x', $counter) . '024049fa007a41fa012e61460ca8'
                . $first . '001866300cae' . $first . '0240662e49fa00b841fa03106128'
                . '0ca8' . $second . '001866160cae' . $second . '024066104eaeff76702a4e75'
                . '70ff4e7570fe4e7570fd4e752948003a41e80200294800362948003e'
                . '197c0008000e224c45fa000e97cb4eaefee6206c00224e7570004e75',
            ) . str_repeat("\0", 1208);
            $guest = $machine->startHunk(self::codeHunk($code), 'extended AddTask uses live ex_TaskID');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testExtendedAddTaskCallsPermitAfterPublishingTheParentAndIdBeforeQueuing(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Supply a preallocated ETask so the patched Permit can observe AddTask's
            // own protected update. It verifies TS_ADDED and edits the published ID.
            $code = pack(
                'H*',
                '2c7800047056223c000100014eaefd5421c0050021eefd56050421ee'
                . 'ff78050841fa00882d48fd5641fa00862d48ff782d7c7fffffff0240'
                . '49fa00c041fa01182948003a41fa0310294800362948003e197c0008'
                . '000e197c00ff0009224c45fa009697cb4eaefee62d780504fd562d78'
                . '0508ff78b08c66224a78050c6720206c00220ca80000456700186616'
                . '0cae0000040002406610702a4e7570ff4e7570fe4e7570fd4e7570fc'
                . '4e75203805004e75b3cc663cb1f805006636b1e9002266300c290001'
                . '000f66284a2e01276622222e0114b2a8001466180ca8000004000018'
                . '660e217c00004567001831fc0001050c207805084ed070004e75',
            ) . str_repeat("\0", 604);
            $guest = $machine->startHunk(self::codeHunk($code), 'extended AddTask publishes the extension before Permit');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, 0x2A2A2A00], 'pending interrupt precedes Reschedule')]
    #[TestWith([true, 0x2A002A00], 'interrupt edits ready head in D0')]
    public function testAddTaskDeliversPendingInterruptBeforeItsRescheduleDecision(bool $editHead, int $expected): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Hold a pending interrupt until AddTask restores interrupt delivery.
            // Its handler checks the ready head, enqueue registers and caller stack.
            // The handler can edit the live head in D0 to skip Reschedule.
            $code = pack(
                'H*',
                '2c78000441fa005c21c8006841fa00962d48ffd243fa00bc137c000500'
                . '0941fa010e2348003a41fa0306234800362348003e45fa009c97cb33fc'
                . '800800dff09a33fc400000dff09a33fc800800dff09c4eaefee633fc00'
                . '0800dff09c203805004e7511fc002a050248e7c0e0b08966240c810000'
                . 'ff05661c45ee0196b1ca6614b3d266104e6845faffccb5d0660611fc00'
                . '2a050033fc000800dff09c4cdf0703' . ($editHead ? '7000' : '4e71')
                . '4e7366280c38002a05006620b089661cb3ef000466160c810000ff0566'
                . '0e45ee0196b1ca660611fc002a05014e754e75',
            ) . str_repeat("\0", 604);
            $guest = $machine->startHunk(self::codeHunk($code), 'AddTask pending interrupt');

            $exec->run();

            self::assertSame($expected, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, 0x2A2A2A2A], 'ExitIntr dispatches the child')]
    #[TestWith([true, 0x2A00002A], 'Forbid delays dispatch until Permit')]
    public function testExitIntrCanDispatchTheNewTaskBeforeAddTaskResumes(bool $forbid, int $expected): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The Exec interrupt handler requests scheduling. The patched
            // Reschedule records whether the added task has already run.
            // The caller records the child's state before and after Permit.
            $code = pack(
                'H*',
                '2c78000443fa009441fa006a2348001270034eaeff5e41fa00722d48ff'
                . 'd243fa0090137c0005000941fa00e22348003a41fa02da234800362348'
                . '003e45fa005497cb' . ($forbid ? '4eaeff7c' : '4e714e71')
                . '33fc800800dff09a33fc400000dff09a33fc800800dff09c4eaefee6'
                . '203805002f00' . ($forbid ? '4eaeff76' : '4e714e71')
                . '201f103805024e7511fc002a0500006e8000012433fc000800dff09c4e7511f8'
                . '050205014e7511fc002a05024e75',
            ) . str_repeat("\0", 626);
            $guest = $machine->startHunk(self::codeHunk($code), 'ExitIntr during AddTask');

            $exec->run();

            self::assertSame($expected, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAddTaskReturnsTheTaskPointerEditedOnTheStackByReschedule(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Reschedule sees the equal ready head and updates the saved AddTask result.
            $code = pack(
                'H*',
                '2c7800044eaeff7c21eeffd2050041fa00442d48ffd249fa005641fa'
                . '00ae2948003a41fa02a6294800362948003e224c45fa003897cb4eae'
                . 'fee62d780500ffd20c800000123466084eaeff76702a4e7570ff4e75'
                . '6612b089660eb3ef000466082f7c0000123400044e7570004e75',
            ) . str_repeat("\0", 604);
            $guest = $machine->startHunk(self::codeHunk($code), 'AddTask result edited by Reschedule');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAddTaskCreatesAndReclaimsAnExtendedTaskRecord(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The child checks its caller-supplied node type, parent and task ID, then
            // allocates and frees a trap bit. The parent checks AvailMem after the child returns.
            $program = pack(
                'H*',
                '000003f30000000000000002000000000000000100000034000000490000'
                . '03e9000000342c78000423ee01140000011c72004eaeff28280043f90000'
                . '0000137c00050009137c0008000e137c000d000841f90000005c2348003a'
                . '41f90000011c2348003e2348003645fa002297cb4eaefee64a8067127200'
                . '4eaeff28b08466082039000001204e7570ff4e752c78000493c94eaefeda'
                . '20400c28000d000866462428002267402842222c0014b2b90000011c6632'
                . '4aac0018672c70ff4eaefeaa0c800000000e661e0c6cc000002866164eae'
                . 'fea44a6c00286a0c23fc00000007000001204e7523fcffffffff00000120'
                . '4e754e71000003f70008000100080016002e0038005e008a00bc00c80000'
                . '0000000003f2000003eb00000049000003f2',
            );
            $creator = $machine->startHunk($program, 'creator of extended task');

            $exec->run();

            self::assertSame(7, $machine->exitCode($creator));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestTaskExceptionRunsBeforeSignalReturnsAndWhileWaiting(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Install tc_ExceptCode/Data and check self-signals, the Exception vector,
            // and exception-only wakeups. The handler also changes a preserved register.
            $code = pack(
                'H*',
                '2c780004266e011441fa00782748002a41fa008827480026700872084eae'
                . 'fec87e2a224b70084eaefebc41fa006e0c100001664a0c870000002a6642'
                . '4eaeff7c224b70084eaefebc4eaeffbe4eaeff7641fa00480c1000026624'
                . '70104eaefec20c8000000010661641fa00300c100003660c0c870000002a'
                . '660470004e7570ff4e750c800000000866f441fa000eb3c866ec52117eff'
                . '70084e750000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest exception', priority: 5);
            $exec->run();

            self::assertSame(TaskState::Waiting, $guest->state);
            $exec->signal($guest, 8);
            $exec->run();

            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertSame(0, $guest->sigRecvd & 8);
            $exec->signal($guest, 16);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([null, 0x002A0000], 'only runnable task')]
    #[TestWith([0, 0x002A0007], 'equal-priority peer runs first')]
    #[TestWith([-1, 0x002A0000], 'lower-priority peer stays ready')]
    public function testGuestScheduleRedispatchesBeforeDeliveringAPendingTaskException(?int $peerPriority, int $expected): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The guest signals itself. Its exception handler checks that tc_Switch
            // and tc_Launch have run. The low word records whether the peer ran first.
            $code = pack(
                'H*',
                '2c780004266e011441fa003a2748004241fa003a27480046002b00c0'
                . '000e41fa003c2748002a203c0000100022004eaefec8203c00001000'
                . '22004eaefece203805004e7531fc000105004e750c78000105006606'
                . '31fc000205004e750c7800020500660a31fc002a050070004e7531fc'
                . '0009050070004e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'task with a pending exception');
            $peer = $peerPriority === null ? null : $machine->startHunk(
                self::codeHunk(pack('n*', 0x31FC, 7, 0x502, 0x702B, 0x4E75)),
                'exception scheduling peer',
                priority: $peerPriority,
            );
            $exec->run();

            self::assertSame($expected, $machine->exitCode($guest));
            if ($peer !== null) {
                self::assertSame(43, $machine->exitCode($peer));
            }
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([6], 'standard supervisor frame')]
    #[TestWith([8], 'extended supervisor frame')]
    public function testGuestExceptionReturnsThroughSupervisorAndRestoresTheSavedTaskState(int $frameSize): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler checks its stack against tc_SPReg and edits the saved flags and TDNestCnt.
            // Supervisor sees the user stack and checks the transition frame below the dispatch return slot.
            $code = pack(
                'H*',
                '2c780004266e011441fa00502748002a226effe421c9050441fa0084'
                . '2d48ffe4700872084eaefec82e0f224b70084eaefebcbe8f66200c38'
                . '000305006618082b0004000e67100c6eff00012666084eaeff76702a'
                . '4e7570ff4e750c80000000086638266e011441ef0008b1eb0036662a'
                . '202b000eb0af0004662008ef00040004422f0007323a006c0c410008'
                . '660608ee0000012911fc0001050070084e750c3800010500661e0c80'
                . '0000000866160c971002ff00660e11fc0002050021cd05084bfa0008'
                . '2f3805044e75222e0036928f5981b27a001e66140c41000866080c6f'
                . '00200006660611fc000305002a7805084ed5',
            ) . pack('n', $frameSize);
            $guest = $machine->startHunk(self::codeHunk($code), 'task exception return and saved state');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestLaunchHookCanDeferAnExceptionUntilTheNextDispatch(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // The first tc_Launch clears the exception option in D2. The signal and TF_EXCEPT
            // stay pending until the task explicitly schedules itself again.
            $code = pack(
                'H*',
                '2c780004266e011441fa00742748002a700872084eaefec841fa0080'
                . '2748004608eb0007000e7407224b70084eaefebc0c82000000076642'
                . '0c78a0a00500663a4a3805026634082b0005000e672c0cab00000008'
                . '001a66224beeffd64eaeffe20c38000105026612082b0005000e660a'
                . '4aab001a6604702a4e7570ff4e750c8000000008660a11fc00010502'
                . '70084e7511fc00ff050270004e75523805030c3800010503660c11c0'
                . '050011c20501088200054e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'launch hook defers one exception');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestLaunchHookCanRequestAnExceptionWithoutAPendingSignal(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A regular Wait signal launches the task. Its hook adds TF_EXCEPT to D2
            // so the handler gets a zero exception mask before Wait returns the actual signal.
            $code = pack(
                'H*',
                '2c780004266e011441fa003a2748002a41fa00402748004608eb0007'
                . '000e70104eaefec20c800000001066140c7880800500660c0c380001'
                . '05026604702a4e7570ff4e754a80660611fc0001050270004e7511c0'
                . '050011c2050108c200054e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'launch hook requests an exception');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            $exec->signal($guest, 16);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'direct return from the launch hook')]
    #[TestWith([true], 'another task uses the supervisor stack while the exception waits')]
    public function testGuestLaunchHookCanEditTheDispatchReturnSlot(bool $waitInException): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The hook checks both supervisor return slots and replaces the outer one.
            // Its alternate continuation checks that Dispatch restored the stack before chaining.
            $code = pack(
                'H*',
                '2c780004266e011441fa00522748002a700872084eaefec841fa0018'
                . '2748004608eb0007000e70104eaefec2203805004e7508ab0007000e'
                . '262e0036968f0c83000000086614262f0004b697670c21c3050441fa'
                . '00122f4800044e7570204eaefec270084e75bfee0036660821fc0000'
                . '002a0500207805044ed0',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest with an edited dispatch return slot');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            $exec->signal($guest, $waitInException ? 24 : 16);
            $exec->run();
            if ($waitInException) {
                self::assertSame(TaskState::Waiting, $guest->state);
                $peer = $machine->startHunk(self::codeHunk(pack('H*', '2c78000493c94eaefee04afc')), 'peer calls RemTask');
                $exec->run();
                self::assertSame(TaskState::Removed, $peer->state);
                $exec->signal($guest, 32);
                $exec->run();
            }

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExceptionRestoresTheEditedFrameThroughTheCurrentLaunchPoint(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Launch checks the live supervisor context from the handler return before editing saved D6.
            // The resumed task gets its saved D2 and the edited D6.
            $code = pack(
                'H*',
                '2c780004266e011441fa00302748002a21ee02300504700872084eae'
                . 'fec87c077407224b70084eaefebc0c8200000007660420064e7570ff'
                . '4e75266e0114206b0036217c00000015001e41fa002c2d480230207c'
                . '10203040247c20304050267c30405060223c11223344243c55667788'
                . '700844fc00104e75c1454eaefdf00c0000186656c1450c8000000008'
                . '664c0c811122334466440c8255667788663cb1fc102030406634b5fc'
                . '20304050662cb7ee01146626b3cd66224e685888b1cd661abfee0036'
                . '66140cad00000015001e660a2b7c0000002a001e60082b7cfffffffe'
                . '001e207805044ed0',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'task exception edits the launch frame');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExceptionReturnRecoversTheSignalRestoreThroughTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Return through an alternate ExecBase and repair ThisTask
            // after LaunchPoint is loaded, at the exception-mask update.
            $code = pack(
                'H*',
                '2c78000421ce050849fa00b0397c4ef9ffe2296effe4ffe4296e0230'
                . '0230297c001fffe2011441fa004621c80008266e011441fa002e2748'
                . '002a700872084eaefec8224b70084eaefebc0c3800010500660c082b'
                . '000300216704702a4e7570ff4e7541fa005621c8000470084e75b7fc'
                . '001fffe266240c8000000008661c24780508b9ea02306612266a0114'
                . '21ca000411fc00010500508f4e734afc',
            ) . str_repeat("\0", 594);
            $guest = $machine->startHunk(self::codeHunk($code), 'task exception live signal restore');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExceptionRecoversTheHandlerReadAfterClearingTheRequest(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The launch hook selects a task record that ends before tc_ExceptCode.
            // The bus handler sees TF_EXCEPT already cleared and repairs A3.
            $code = pack(
                'H*',
                '2c780004266e011421cb050841fa004e2748002a41fa003a27480046'
                . '08eb0007000e207c001ffff0117c0020000e41fa004221c800087010'
                . '4eaefec20c800000001066087000303805004e7570ff4e7508c20005'
                . '267c001ffff04e754a80660e0c7800010500660631fc002a05007000'
                . '4e75b7fc001ffff0661c082b0005000e66142678050808ab0005000e'
                . '31fc00010500508f4e734afc',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'task exception handler read recovery');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            $exec->signal($guest, 16);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExceptionReloadsExecBaseBeforeEnteringTheSupervisorVector(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The trace sees A6 reloaded after the handler returns, while A5
            // still contains the value the handler left there.
            $code = pack(
                'H*',
                '2c780004266e011441fa00422748002a41fa00f22748003641fa005021c8'
                . '00244bfa000e4eaeffe27000103805004e75277c00000010001a277c0000'
                . '0010001e08eb0005000e4eaeffbe4e734bfa00164eaeffe22c7c00bad000'
                . '2a7c00abcdef70104e75005780004e73bbfc00abcdef6610bdf80004660a'
                . '11fc002a050002577fff4e73',
            ) . str_repeat("\0", 132);
            $guest = $machine->startHunk(self::codeHunk($code), 'trace the Exception return ExecBase load');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'baseline frame')]
    #[TestWith([true], '68010-compatible frame')]
    public function testGuestExceptionReturnRecoversTheSupervisorFrameWrite(bool $extended): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3, quickInterrupts: $extended);
            // After the status store, redirect SSP to the last word of RAM.
            // The return-PC store faults, and the bus handler restores SSP.
            $code = pack(
                'H*',
                '2c780004266e011441fa004a2748002a41fa013a2748003641fa004c21c8'
                . '002441fa007a21c800084bfa000e4eaeffe27000103805004e75277c0000'
                . '0010001a277c00000010001e08eb0005000e4eaeffbe4e734bfa000a4eae'
                . 'ffe270104e75005780004e73206f00020c502f7c662a41ef000621c80508'
                . '33d0001ffffe33d7001ffff802797fff001ffff823ef0002001ffffa4ff9'
                . '001ffff84e730caf0020000000026624227805083c39001ffffebc516616'
                . '5d8932af0008236f000a00022e4911fc002a05004e734afc',
            ) . str_repeat("\0", 132);
            $guest = $machine->startHunk(self::codeHunk($code), 'repair the Exception return frame store');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'baseline frame')]
    #[TestWith([true], '68010-compatible frame')]
    public function testGuestExceptionDiscardsTheSupervisorFrameThroughGuestInstructions(bool $extended): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3, quickInterrupts: $extended);
            // Trace the final stack adjustment. The baseline frame is still
            // intact and the extended frame has advanced past its status word.
            $code = pack(
                'H*',
                '2c780004266e011441fa00422748002a41fa01022748003641fa004421c8'
                . '00244bfa000e4eaeffe27000103805004e75277c00000010001a277c0000'
                . '0010001e08eb0005000e4eaeffbe4e734bfa000a4eaeffe270104e750057'
                . '80004e73206f00020c505c8f662a43ef0006082e00000129670a0c690020'
                . '0004661655890ca900000b4c0002660a11fc002a050002577fff4e73',
            ) . str_repeat("\0", 132);
            $guest = $machine->startHunk(self::codeHunk($code), 'trace the Exception frame discard');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExceptionVectorReturnsToItsSupervisorCaller(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Call -66 from supervisor mode. The exception handler uses tc_SPReg,
            // and its supervisor return leaves the result and LaunchPoint live.
            $code = pack(
                'H*',
                '2c780004266e011441fa006e2748002a277c00abcdef002641fa0108'
                . '274800364bfa000e4eaeffe27000303805004e75277c00000008001a'
                . '277c00000008001e08eb0005000e4eaeffbe0c80000000106624b9ee'
                . '0230661e0cab00000010001e66144aab001a660e0c78002a05006606'
                . '31fc002a05004e730c8000000008661eb3fc00abcdef661641fa0090'
                . 'bfc8660e082b0005000e660631fc002a050070104e75',
            ) . str_repeat("\0", 128);
            $guest = $machine->startHunk(self::codeHunk($code), 'direct supervisor Exception call');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExceptionWithoutAHandlerConsumesTheRequestAndCanBeRearmed(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Count switches with no exception handler. SetSignal raises a request,
            // Schedule alone leaves it consumed, and Signal can raise it again.
            $code = pack(
                'H*',
                '2c780004266e011442ab002a41fa007a2748004208eb0006000e203c'
                . '0000100022004eaefec8203c0000100022004eaefece0c7800010500'
                . '663a4beeffd64eaeffe20c7800010500662e224b203c000010004eae'
                . 'febc0c7800020500661e0cab00001000001a6618082b0005000e6614'
                . '702a4e7570ff4e7570fe4e7570fd4e7570fc4e7570fb4e7552780500'
                . '4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest exception without a handler');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([1], 'across instruction batches')]
    #[TestWith([256], 'same instruction batch')]
    public function testGuestScheduleHonoursADirectExceptionFlagWriteWithNoSignalBits(int $batch): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: $batch);
            // Set TF_EXCEPT directly with empty signal masks. The handler must see D0 zero.
            $code = pack(
                'H*',
                '2c780004266e011441fa001c2748002a08eb0005000e4beeffd64eae'
                . 'ffe27000303805004e754a80660831fc002a05004e7531fc00090500'
                . '70004e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest writes TF_EXCEPT');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExceptionReturnReenablesSignalsWithoutRaisingAnotherRequest(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first handler posts its own temporarily masked signal and returns
            // its bit. Only a later Signal should raise a second exception request.
            $code = pack(
                'H*',
                '2c780004266e011441fa00562748002a700872084eaefec870087208'
                . '4eaefece0c7800010500662c0cab00000008001a6626082b0005000e'
                . '6622224b70084eaefebc0c7800020500660a4aab001a6608702a4e75'
                . '70ff4e7570fe4e7570fd4e75527805000c7800010500660a226e0114'
                . '70084eaefebc70084e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest exception re-enables its signal');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSignalRunsThePatchedRescheduleBeforeDispatchingTheWokenTask(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The sleeper publishes its Task pointer and returns the marker left by the hook.
            $wait = pack('H*', '2c78000493c94eaefeda21c00500701048404eaefec27000103805044e75');
            $sleeper = $machine->startHunk(self::codeHunk($wait), 'signal sleeper', priority: 1);
            // An unrelated signal leaves the task waiting. For the matching signal, the hook
            // checks the ready state, both received bits and scheduling attention before chaining.
            $send = pack(
                'H*',
                '2c780004224e307cffd045fa0042200a4eaefe5c45fa007a248022780500'
                . '70104eaefebc4a3805046620227805000c290004000f6614701048404eae'
                . 'febc0c3800010504660470004e7570ff4e75b3f8050066300c8000000010'
                . '66280c2e00ff01266620082e0007012467180c290003000f66100ca90010'
                . '0010001a660652380504600611fc00630504207a00044ed000000000',
            );
            $signaler = $machine->startHunk(self::codeHunk($send), 'guest signaler');

            $exec->run();

            self::assertSame(1, $machine->exitCode($sleeper));
            self::assertSame(0, $machine->exitCode($signaler));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSignalPassesTheReadyPredecessorAndPriorityToReschedule(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $wait = pack('H*', '2c78000493c94eaefeda21c0050070014eaefec27000103805044e75');
            $sleeper = $machine->startHunk(self::codeHunk($wait), 'ready queue signal target', priority: 5);
            // The patched Reschedule sees the ready-list sentinel as the predecessor
            // of the newly readied head, and the task's priority in D1.
            $send = pack(
                'H*',
                '2c78000441fa00142d48ffd22278050070014eaefebc70004e75b3f8'
                . '0500661a45ee0196b1ca66120c8100000005660a4a80660611fc002a'
                . '05044e75',
            );
            $signaler = $machine->startHunk(self::codeHunk($send), 'ready queue signaler');
            $exec->run();

            self::assertSame(42, $machine->exitCode($sleeper));
            self::assertSame(0, $machine->exitCode($signaler));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSignalResumesUnlinkingTheWaiterBeforeMarkingItReady(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $wait = pack('H*', '2c78000493c94eaefeda21c0050070014eaefec2702a4e75');
            $sleeper = $machine->startHunk(self::codeHunk($wait), 'Signal unlink target', priority: 5);
            // The bad successor faults after the wait-list head is updated.
            // The handler verifies the task is still waiting and repairs A0.
            $send = pack(
                'H*',
                '2c78000441fa001e21c800082678050026bc00400000224b70017e00'
                . '4eaefebc20074e75b7c066140cae0040000001a4660a0c2b0004000f'
                . '66027e2a41ee01a82d4801a4508f4e73',
            );
            $signaler = $machine->startHunk(self::codeHunk($send), 'Recover a Signal wait-list unlink');
            $exec->run();

            self::assertSame(42, $machine->exitCode($sleeper));
            self::assertSame(42, $machine->exitCode($signaler));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSignalResumesTheReadyListScanAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $wait = pack('H*', '2c78000493c94eaefeda21c0050070014eaefec2702a4e75');
            $sleeper = $machine->startHunk(self::codeHunk($wait), 'Signal ready-link target', priority: 5);
            // The bad ready head faults in Enqueue. Its handler checks that
            // the task is ready and repairs the live list cursor.
            $send = pack(
                'H*',
                '2c78000441fa002021c80008267805002d7c004000000196224b7001'
                . '7e004eaefebc20074e75b1fc004000006614b7c966100c2b0003000f'
                . '66084a2e012666027e2a41ee019a2d480196508f4e73',
            );
            $signaler = $machine->startHunk(self::codeHunk($send), 'Recover a Signal ready-list scan');
            $exec->run();

            self::assertSame(42, $machine->exitCode($sleeper));
            self::assertSame(42, $machine->exitCode($signaler));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSignalRepairsSchedulingAttentionAfterPublishingTheReadyTask(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $wait = pack('H*', '2c78000493c94eaefeda21c0050070014eaefec2702a4e75');
            $sleeper = $machine->startHunk(self::codeHunk($wait), 'Signal wake target', priority: 5);
            // Repair the list cursor first. Leave A6 unmapped so the
            // attention write also faults after Enqueue has finished.
            $send = pack(
                'H*',
                '2a78000441fa001c21c80008227805002c7c0040000070017e004ead'
                . 'febc20074e750c6f20100006660641ed0196602e0c6f08ee0006670a'
                . '45edffd02f4a000a601a45ed0196b5c86612b5c0660e0c0100056608'
                . '4a2d012666027e2a2c4d508f4e73',
            );
            $signaler = $machine->startHunk(self::codeHunk($send), 'Recover the Signal wake path');
            $exec->run();

            self::assertSame(42, $machine->exitCode($sleeper));
            self::assertSame(42, $machine->exitCode($signaler));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([324], 'Signal')]
    #[TestWith([306], 'SetSignal')]
    #[TestWith([312], 'SetExcept')]
    public function testSignalVectorsReloadThePreviousMaskAfterAPendingInterrupt(int $offset): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Hold a pending IRQ until the vector enables interrupts. The IRQ
            // checks the saved mask and return PC before editing the mask.
            $code = pack(
                'H*',
                '2c780004266e011441fa004a21c8006833fc400000dff09a33fc800800df'
                . 'f09a33fc800800dff09c224b203c0100000022004eae',
            ) . pack('n', -$offset) . pack(
                'H*',
                '24404eaefdf0b5fc84200000660c0c4000184e716604702a4e7570ff4e75'
                . '4e6843faffdeb3e80004660a4a90660620bc8420000033fc000800dff09c4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'previous signal mask after an interrupt');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSignalPassesTheInterruptEditedMaskToRescheduleBeforeTheException(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The IRQ changes the stacked mask. Reschedule sees the edit,
            // and the task's exception handler runs after the Reschedule hook.
            $code = pack(
                'H*',
                '2c780004266e011441fa006421c8006841fa00802d48ffd241fa00922748'
                . '002a277c01000000001e33fc400000dff09a33fc800800dff09a33fc8008'
                . '00dff09c224b203c010000004eaefebc41fa00680c10000166140c280001'
                . '0001660c0c80842000006604702a4e7570ff4e752f094e6843faffd8b3e8'
                . '0004660a4a90660620bc84200000225f33fc000800dff09c4e730c808420'
                . '00006610b3cb660c41fa00164a280001660252104e7541fa000852280001'
                . '4e750000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'signal mask across IRQ and Reschedule');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSignalRescheduleCanEditTheOriginalCallerReturnAddress(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched Reschedule changes the caller's stacked return PC.
            // The first instruction at the new PC reads the exception marker.
            $code = pack(
                'H*',
                '2c780004266e011441fa006a21c8006841fa00862d48ffd241fa00a62748'
                . '002a277c01000000001e33fc400000dff09a33fc800800dff09a33fc8008'
                . '00dff09c224b203c010000004eaefebc70ff4e75143a00790c0200016616'
                . '41fa006e0c100001660c0c80842000006604702a4e7570ff4e752f094e68'
                . '43faffd2b3e80004660a4a90660620bc84200000225f33fc000800dff09c'
                . '4e7341faffb2b1d7661e0c80842000006616b3cb661241fa001c4a280001'
                . '6608521041faff962e884e7541fa0008522800014e750000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Signal tail return address');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSignalResumesTheOldMaskReadUsingRepairedTaskRegisters(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Check the failed field address and interrupt nesting, then
            // redirect A0 and A1 before Signal retries the old-mask save.
            $code = pack(
                'H*',
                '2c78000441fa004621c8000849fa0058297c10203040001a7e00227c'
                . '0040000070034eaefebc0c8700000001661a0c801020304066120cac'
                . '10203043001a6608b3cc6604702a4e7570ff4e75b1fc0040001a6608'
                . '4a2e012666025287224c41ec001a508f4e73',
            ) . str_repeat("\0", 34);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover a guest Signal mask read');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSignalWakesAWaitingTaskForTheBitsBeingPosted(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $received = null;
            $peer = $exec->addTask(new Task('pending signal peer'), static function () use ($exec, &$received): void {
                $received = $exec->wait(1 << 24);
            });
            $exec->run();
            self::assertSame(TaskState::Waiting, $peer->state);

            // Write the awaited bit directly, then call Signal for a different
            // bit. Only a later Signal of the awaited bit can wake the task.
            $code = pack(
                'H*',
                '2c78000443fa002e4eaefeda4a806720224000a901000000001a203c0200'
                . '00004eaefebc0c80010000006604702a4e7570ff4e75',
            ) . "pending signal peer\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'signal a different bit');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(TaskState::Waiting, $peer->state);
            self::assertSame((1 << 24) | (1 << 25), $peer->sigRecvd);
            $exec->signal($peer, 1 << 24);
            $exec->run();
            self::assertSame(1 << 24, $received);
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSignalMaskChangesResumeUsingTheRepairedExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both setters fault while reading ThisTask. The handler repairs
            // A6 to a separate ExecBase with known received and exception masks.
            $code = pack(
                'H*',
                '2a78000441fa009021c8000849fa009047fa01a4294b0114277c0000'
                . '0101001a277c00000200001e7e002c7c00400000700472054eadfece'
                . '0c800000010166524a81664eb3cb664a45eb001ab1ca66420c920000'
                . '0104663a2c7c00400000704072404eadfec80c800000020066244a81'
                . '6620b3cb661c45eb001eb1ca66140c9200000240660c0c8700000002'
                . '6604702a4e7570ff4e7552872c4c508f4e73',
            ) . str_repeat("\0", 314);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover guest signal setters');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([-306], 'SetSignal')]
    #[TestWith([-312], 'SetExcept')]
    public function testGuestSignalMaskChangesTailCallRescheduleFromTheLiveExecBase(int $vector): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Only the alternate ExecBase has the Reschedule hook. It
            // checks that A6 and the target task survive the setter.
            $code = pack(
                'H*',
                '2a7800044dfa00a447fa01b841fa005c3d7c4ef9ffd02d48ffd22d4b'
                . '0114277c00000020001a277c00000010001e7e00343a01b270100c42'
                . 'fece6702702022004eb520000c8700000001661a76200c42fece6702'
                . '7610b083660c082b0005000e6704702a4e7570ff4e7545fa003ebdca'
                . '6606b3cb660252874e75',
            ) . str_repeat("\0", 362) . pack('n', $vector);
            $guest = $machine->startHunk(self::codeHunk($code), 'Post a signal through the live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSetSignalResumesRestoringTheOldMaskAfterAStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // An interrupt redirects USP after SetSignal updates the record.
            // The bus handler repairs USP when the saved-mask load faults.
            $code = pack(
                'H*',
                '2c78000441fa007621c8000841fa005621c80068246e0114257c1122'
                . '3344001a33fc400000dff09a33fc800800dff09a33fc800800dff09c'
                . '700172017e004eaefece0c801122334466160c8700000001660e0caa'
                . '11223345001a6604702a4e7570ff4e752f084e6b207c004000004e60'
                . '205f33fc000800dff09c4e730c6f201f0006660252874e63508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover the SetSignal saved-mask read');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSignalMaskChangesRescheduleBeforeDeliveringAnException(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // SetExcept first enables a received bit. Then SetSignal raises it again.
            // Only those two calls reach the hook, each before its exception handler runs.
            $code = pack(
                'H*',
                '2c780004266e011441fa00a02748002a224e307cffd045fa0068200a4eae'
                . 'fe5c45fa008e24804a3805046650700072204eaefece4a38050466427020'
                . '72204eaefece4a3805046634702072204eaefec80c380001050466240c38'
                . '00010505661c702072204eaefece0c3800020504660c0c38000205056604'
                . '70004e7570ff4e75b3cb661a4a8066160c2e00ff0126660e08290005000e'
                . '670652380504600611fc00630504207a000a4ed0523805054e7500000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest signal masks');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([324, false], 'Signal')]
    #[TestWith([306, false], 'SetSignal')]
    #[TestWith([312, false], 'SetExcept')]
    #[TestWith([306, true], 'SetSignal under Disable')]
    #[TestWith([312, true], 'SetExcept under Disable')]
    public function testSignalVectorsPassTheUpdatedFieldAndExceptionMaskToReschedule(int $offset, bool $nested): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched Reschedule sees the affected field, the previous mask
            // and its flags, pending exceptions, and the old interrupt nesting.
            $code = pack(
                'H*',
                '2c7800042a6e011441fa007e2b48002a343a00d20c42fec867187008'
                . '72084eaefece702072204eaefec8760845ed001a600e702872284eae'
                . 'fece760045ed001e41fa004a2d48ffd2183a009c67044eaeff881804'
                . '530449f62000224d702072604e94b0836616103a007f0c000001660c'
                . '4a046b044eaeff82702a4e754a046b044eaeff8270ff4e7570004e75'
                . '26404eaefdf07a004a046a027a104a83660408c50002b085663c200b'
                . '47fa003d16bc00ffb1ca662eb3cd662a0c81000000206622b083661e'
                . 'b82e012666180cad00000028001a660e0cad00000020001e660416bc'
                . '00014e75',
            ) . pack('nCC', -$offset, (int) $nested, 0);
            $guest = $machine->startHunk(self::codeHunk($code), 'signal vector Reschedule arguments');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testNestedGuestExceptionUsesTheSuspendedHandlersStack(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first exception waits with a value on its stack. A second exception
            // writes to its own stack before the first handler can return from Wait.
            $code = pack(
                'H*',
                '2c780004266e011441fa00262748002a41fa005227480026701872184eae'
                . 'fec87008224b4eaefebc7000303a00384e750c800000001067202f3c1234'
                . '567870204eaefec243fa001e0c9f12345678670432bc000170084e752f3c'
                . '87654321588f70104e750000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'nested exception');
            $exec->run();
            $exec->signal($guest, 16);
            $exec->run();
            $exec->signal($guest, 32);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestLaunchAndSwitchHooksCanEditTheSavedTaskFrame(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A wrapper installs the hook flags after AddTask under Forbid. The child
            // checks task state and the changes the hooks make to the saved D7.
            $code = pack(
                'H*',
                '2c78000443fa010041fa0258234800362348003e41fa014c2348003a41fa'
                . '00c02348004241fa0078234800464eaeff7c4e71137c0005000945fa0032'
                . '97cb610002244a80672241fa00bc0c100002661843fa00b470104eaefebc'
                . '41fa00a80c100004660470004e7570ff4e752c7800040c870000002a66f0'
                . '70104eaefec20c800000001066e20c870000004766da41fa00740c100003'
                . '66d0521070004e750c2b0002000f6636202e0114b08b662e206b003643fa'
                . '00504a11661245faffb0b5d0661a217c0000002a0022600e0ca800000046'
                . '0022660652a8002252114e750c2b0004000f661c206b00360ca80000002a'
                . '0022660e217c00000046002243fa000652114e75',
            ) . str_repeat("\0", 352) . pack('H*', '4eaefee64a8067082240137c00c0000e4eaeff764e75');
            $parent = $machine->startHunk(self::codeHunk($code), 'task hook owner');
            $exec->run();

            self::assertSame(0, $machine->exitCode($parent));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSwitchHookRunsWithTheNestingCountersReset(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Wait under two Forbids. The switch hook checks the saved counters in D0
            // and in the task record while the live counters are reset and interrupts are enabled.
            $wait = pack(
                'H*',
                '2c780004266e011421cb050041fa002e2748004208eb0006000e4eae'
                . 'ff7c4eaeff7c203c000010004eaefec24eaeff764eaeff7670001038'
                . '05044e7511fc00010504b06b001066240c40ff02661e11fc00020504'
                . '0c6effff012666100839000600dff01c670611fc002a05044e75',
            );
            // The peer checks its own counters before waking the switched-out task.
            $signal = pack('H*', '2c780004742b0c6effff0126670274ff22780500203c000010004eaefebc20024e75');
            $guest = $machine->startHunk(self::codeHunk($wait), 'switch hook inspects nesting', priority: 1);
            $peer = $machine->startHunk(self::codeHunk($signal), 'wake the switched-out task');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(43, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSwitchHookReceivesTheSavedNestingWordAndSupervisorFlags(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // A direct Switch keeps the high word of D0 for the hook and sets
            // the supervisor condition codes. The resumed task gets its saved D0 back.
            $code = pack(
                'H*',
                '2c780004266e011441fa00322748004208eb0006000e4beeffca203c'
                . '1234abcd44fc001f4eaeffe20c801234abcd66087000103805044e75'
                . '70ff4e75c1444eaefdf0c14411fc000105040c801234ffff661011fc'
                . '000205044a04660611fc002a05044e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'direct switch register observer');
            $exec->addTask(new Task('ready peer', -1), static function (): void {});
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'idle before the next dispatch')]
    #[TestWith([1], 'ready guest successor')]
    #[TestWith([2], 'ready native successor')]
    public function testGuestSwitchCarriesA4ToTheNextDispatch(int $scenario): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The switch hook changes A4 and writes a different address to ex_LaunchPoint.
            // Only the next dispatch gets the live A4. Later switches load the new ExecBase value.
            $code = pack(
                'H*',
                '2c780004266e011421ee0230050841fa00522748004208eb0006000e'
                . '70104eaefec2323a006e66100c3800010500662eb7f8050466286022'
                . '0c3800020500661e4ab80504670e0c4100016612b7f80504670c6006'
                . '0c4100026604702a4e7570ff4e7508ab0006000e49fa001021cc050c'
                . '41fa00142d4802304e7511fc0001050021cb0504600611fc00020500'
                . '207805084ed0',
            ) . pack('n', $scenario);
            $peer = null;
            if ($scenario === 1) {
                $wait = pack('H*', '2c780004266e011441fa001a2748004608eb0007000e70104eaefec27000103805104e75b9f8050c660611fc002b05104e75');
                $peer = $machine->startHunk(self::codeHunk($wait), 'next guest checks A4 in tc_Launch');
                $exec->run();
                self::assertSame(TaskState::Waiting, $peer->state);
                $exec->signal($peer, 16);
            } elseif ($scenario === 2) {
                $exec->addTask(new Task('next native task'), static function (): void {});
            }
            $guest = $machine->startHunk(self::codeHunk($code), 'outgoing switch-hook task', priority: 1);
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            $exec->signal($guest, 16);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            if ($peer !== null) {
                self::assertSame(43, $machine->exitCode($peer));
            }
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, 0], 'ready-list tail')]
    #[TestWith([true, 0], 'guest successor')]
    #[TestWith([false, 1], 'wrapped dispatch count')]
    #[TestWith([false, 3], 'missing exception handler with wrapped dispatch count')]
    #[TestWith([false, 4], 'native successor without a guest record')]
    public function testGuestLaunchExposesTheReadyListAfterSelectingATask(bool $hasGuestPeer, int $scenario): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            $peer = null;
            if ($hasGuestPeer) {
                $wait = pack('H*', '2c78000421ee0114050870104eaefec2702b4e75');
                $peer = $machine->startHunk(self::codeHunk($wait), 'ready-list successor');
                $exec->run();
            }
            // Launch checks the dequeued list's head and predecessor, the dispatch flags and A5.
            // The resumed task still sees its saved D6 after the hook uses it to check the counter.
            $code = pack(
                'H*',
                '2c78000421ee0114050c21ee0230050441fa00522d4802303c3a0106'
                . '08060001670e266e011442ab002a08eb0005000e0806000067082d7c'
                . 'ffffffff011c2c3c11223344223c4433221170104eaefec20c861122'
                . '334466087000103805004e7570ff4e75c1444eaefdf0c144b7f8050c'
                . '660000a811fc0001050045ee0196b1ca6600009811fc00020500b3d0'
                . '6600008c2e380508662c3e3a008808070002671e0c290003000f6672'
                . '2469000ab4fc000067680c926e61746966602e0960042e085887b3c7'
                . '66542e08bea90004664c11fc000305002e090287ffffff003c3a0042'
                . '0806000167084a81663000070020b087662811fc000405007a040806'
                . '000067027a14b805661445faff5cb9ca660cbbeb0036660611fc002a'
                . '0500207805044ed0',
            ) . pack('n', $scenario);
            $guest = $machine->startHunk(self::codeHunk($code), 'observe dispatcher registers', priority: 1);
            $exec->run();
            if (($scenario & 4) !== 0) {
                $exec->addTask(new Task('native successor'), static function (): void {});
            }
            if ($peer !== null) {
                $exec->signal($peer, 16);
            }
            $exec->signal($guest, 16);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            if ($peer !== null) {
                self::assertSame(43, $machine->exitCode($peer));
            }
        } finally {
            $exec->shutdown();
        }
    }

    public function testExecBaseLaunchPointCanRedirectTheSavedFrameOnFirstRunAndResume(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The wrapper enables tc_Launch before the child's first dispatch. The
            // hook sets saved D7 to 40, then the launch entry changes the frame and
            // points A5 to a copy with D7 set to 42. The copy includes the
            // Wait continuations and the task's exit address on resume.
            $code = pack(
                'H*',
                '2c780004202e0230677c41fa0108208041fa00c42d48023043fa0102137c'
                . '000100094eaeff7c4e7141fa009e2348004641fa008a2348002a41fa013e'
                . '2348003a41fa03362348003e2348003645fa003c97cb610003284a80672c'
                . '224041fa00ba0c1000016620203c001000204eaefebc41fa00a60c100002'
                . '660c0c2800010001660470004e7570ff4e752c7800040c870000002a66f0'
                . '702072204eaefec8701048404eaefec20c870000002a66d841fa0068117c'
                . '0001000170004e7541fa005a117c000100024e75206b0036217c00000028'
                . '00224e75bbeb003666320cad000000280022662841fa00304a1067064a28'
                . '0002671a521043edffa0204d2a49702632d851c8fffc2b7c0000002a0022'
                . '2f3a00044e750000000000000000',
            ) . str_repeat("\0", 608) . pack('H*', '4eaefee64a8067082240137c0080000e4eaeff764e75');
            $parent = $machine->startHunk(self::codeHunk($code), 'launch point patch owner');

            $exec->run();

            self::assertSame(0, $machine->exitCode($parent));
        } finally {
            $exec->shutdown();
        }
    }

    public function testFailedGuestSwitchHookDoesNotStrandATaskOnTheWaitList(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The switch hook incorrectly calls Wait before the original Wait has suspended.
            $code = pack('H*', '2c780004266e011441fa00142748004208eb0006000e70104eaefec24e7570104eeefec2');
            $guest = $machine->startHunk(self::codeHunk($code), 'invalid switch hook');
            try {
                $exec->run();
                self::fail('A switch hook cannot enter Wait');
            } catch (\LogicException $error) {
                self::assertStringContainsString('Cannot Wait()', $error->getMessage());
            }

            self::assertSame(TaskState::Removed, $guest->state);
            self::assertNull($exec->findTask('invalid switch hook'));
            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x702A, 0x4E75)), 'scheduler still usable');
            $exec->run();
            self::assertSame(42, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExecBaseTaskListsFollowPriorityAndWaitOrder(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Queue two children under Forbid, inspect a saved initial PC, let them
            // wait, then signal one under Forbid and inspect both lists again.
            $code = pack(
                'H*',
                '2c7800044eaeff7c49fa00a24bfa00fa224c41fa015070046168224d41fa'
                . '01c67007615e206e0196b1cd66522050b1cc664c2068003643fa0068b3d0'
                . '66404eaeff76206e01a4b1cd6634b9d066304eaeff7c224c70104eaefebc'
                . 'b9ee0196661e206e01a4b1cd661643ee01a8b3d0660e4eaeff76224d4eae'
                . 'fee070004e7570ff4e75134000092348003a41e80080234800362348003e'
                . '45fa000897cb4eeefee62c78000470104eaefec24e75',
            ) . str_repeat("\0", 440);
            $parent = $machine->startHunk(self::codeHunk($code), 'task queue observer');
            $exec->run();

            self::assertSame(0, $machine->exitCode($parent));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0], 'direct Reschedule')]
    #[TestWith([1], 'last Permit after a signal')]
    #[TestWith([2], 'Reschedule inside Signal')]
    public function testGuestSchedulingGoesThroughSupervisorAndScheduleBeforeDispatch(int $mode): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            $peer = null;
            if ($mode !== 0) {
                // Wait for a signal, then read the order markers before the Supervisor wrapper returns.
                $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x7010, 0x4EAE, 0xFEC2, 0x2038, 0x0500, 0x4E75)), 'schedule.peer', priority: 1);
                $exec->run();
                self::assertSame(TaskState::Waiting, $peer->state);
            }
            // Schedule must see supervisor mode and the pending attention bit.
            // The caller sees the original A5 and the completed wrapper marker.
            $code = pack(
                'H*',
                '2c78000449fa00cc28aeffe4296effd8000441fa008c2d48ffe441fa00'
                . '942d48ffd82a7c112233447c001c3a00bc673e0c06000166084eaeff7c'
                . '4eaeff7c43fa009a4eaefeda4a806752224070104eaefebc0c06000166'
                . '284ab80500663e4eaeff764ab8050066344eaeff766012203c12345678'
                . '4eaeffd00c8012345600661cbbfc1122334466140cb801010100050066'
                . '0a4a6e01246b04702a4e7570ff4e7552380500207a002c4e9052380502'
                . '4e7548e700404e690ca9112233440008660a4a6e01246a045238050122'
                . '5f2f3a00084e7500000000000000007363686564756c652e70656572',
            ) . "\0" . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'patched scheduling path');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            if ($peer !== null) {
                self::assertSame(0x01010000, $machine->exitCode($peer));
            }
        } finally {
            $exec->shutdown();
        }
    }

    public function testSupervisorSchedulingLeavesAttentionPendingAndNestedForbidFlagsVisible(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // In supervisor mode, Reschedule and the final Permit visit the
            // Supervisor patch and leave the attention bit pending. The nested
            // calls also expose the flags from updating the task nesting byte.
            $code = pack(
                'H*',
                '2c7800044eaeff6a28006700008a49fa00a628aeffe4296effd8000441'
                . 'fa00842d48ffe441fa00862d48ffd82a7c112233444eaeffd00c780100'
                . '050066584a6e01246a524eaeff7c4eaefdf00c0000154e7166424eaeff'
                . '7c4eaefdf04a0066364eaeff764eaefdf00c0000044e7166260c780100'
                . '0500661e4eaeff760c780200050066124a6e01246a0cbbfc1122334466'
                . '047a2a60027aff20044eaeff6420054e75523805002f3a000e4e755238'
                . '05012f3a00084e75',
            ) . str_repeat("\0", 8);
            $guest = $machine->startHunk(self::codeHunk($code), 'scheduling from supervisor mode');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPermitHonoursALiveWriteToTheTaskDisableCounter(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The higher-priority peer waits, then stores a marker as soon as it runs.
            $wait = pack('H*', '2c78000421ee01140500203c000010004eaefec231fc00010504702a4e75');
            $peer = $machine->startHunk(self::codeHunk($wait), 'peer waiting for Permit', priority: 1);
            // Wake it under two Forbids, clear the public counter, then Permit once.
            $code = pack(
                'H*',
                '2c7800044eaeff7c4eaeff7c22780500203c000010004eaefebc422e'
                . '01274eaeff760c2e00ff012766087000303805044e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest clears TDNestCnt');
            $exec->run();

            self::assertSame(1, $machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0], 'honour the live interrupt mask with scheduling attention pending')]
    #[TestWith([1], 'call Supervisor and Schedule from the repaired base')]
    #[TestWith([2], 'check scheduling attention after signed decrement overflow')]
    public function testGuestPermitResumesTheNestingAccessAndUsesLiveSchedulingVectors(int $mode): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Repair the first counter access to a separate ExecBase. The hooks
            // check the saved A5, live base, and the attention word.
            $code = pack(
                'H*',
                '2c780004244e266eff7849fa012c41fa00c6397c4ef9ffe22948ffe441fa'
                . '00cc397c4ef9ffd62948ffd87c001c3a00de7e00197c00000127197c0000'
                . '0126397c800001244a066718197c00ff01260c060002660c197c00800127'
                . '397c0000012441fa009821c800082c7c004000002a7c123456784e934eaa'
                . 'fdf00240001fbdcc6650bbfc1234567866480c2a00ff012766404a06670e'
                . '0c060002671e0c0700036630600c0c40001466280c07000166220c2e00ff'
                . '0127661a60140c40000466120c2e007f0127660a0c0700016604702a4e75'
                . '70ff4e750caf1234567800046606bdcc660252874eeaffe2bdcc660a0c6e'
                . '80000124660252874e730caf004001270002660252872c4c508f4e73',
            ) . chr($mode) . str_repeat("\0", 1 + 42 + 0x128);
            $guest = $machine->startHunk(self::codeHunk($code), 'Permit with a repaired ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPermitResumesAFaultingA5SaveWithoutDecrementingTwice(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The JSR return address fits in RAM, but the next push faults.
            // Repair the user stack and check that Permit already released Forbid.
            $code = pack(
                'H*',
                '2c78000441fa005821c8000841fa00722d48ffd84eaeff7c08ee00070124'
                . '7e00284f47ecfffc41fa001226882a7c102030403e7c00044eaeff76bfcc'
                . '661abbfc1020304066120c070002660c0c2e00ff01276604702a4e752e4c'
                . '70ff4e750caffffffffc000266120c6f2f0d0006660a0c2e00ff01276602'
                . '7e014e63508f4e7352874e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Permit retries a stack write');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestForbidAndPermitUseTheSignedNestingByte(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Check the nesting byte and flags from Permit at $FF and Forbid at $7F.
            $code = pack(
                'H*',
                '2c7800044eaeff764eaefdf00240001f0c400004662c0c2e00fe0127'
                . '66241d7c007f01274eaeff7c4eaefdf00240001f0c40000a660c0c2e'
                . '008001276604702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'signed TDNestCnt');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestForbidResumesTheNestingWriteThroughLiveA6(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair the invalid base to a separate counter. Forbid should
            // update it while preserving the system counter.
            $code = pack(
                'H*',
                '2c780004244e266eff7e49fa0058197c00ff012741fa003c21c800087e00'
                . '2c7c004000004e934eaafdf00240001f0c400015661abdcc66164a2e0127'
                . '66100c2a00ff012766084a076704702a4e7570ff4e750caf004001270002'
                . '66027e012c4c508f4e73',
            ) . str_repeat("\0", 0x128);
            $guest = $machine->startHunk(self::codeHunk($code), 'Forbid with a repaired ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDispatchRestoresAnEditedSavedTaskDisableCounter(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Wait consumes one level after reading the restored nesting. Two more
            // Permit calls must walk the levels written by the signaler.
            $wait = pack(
                'H*',
                '2c78000421ee01140500203c000010004eaefec20c2e00010127661a'
                . '4eaeff764a2e012766104eaeff760c2e00ff01276604702a4e7570ff4e75',
            );
            $edit = pack('H*', '2c78000422780500137c00020011203c000010004eaefebc702b4e75');
            $waiter = $machine->startHunk(self::codeHunk($wait), 'waiter with edited nesting', priority: 1);
            $signaler = $machine->startHunk(self::codeHunk($edit), 'signaler edits tc_TDNestCnt');
            $exec->run();

            self::assertSame(42, $machine->exitCode($waiter));
            self::assertSame(43, $machine->exitCode($signaler));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRescheduleRepairsTheAttentionWriteAndUsesLiveSchedulingVectors(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair the ExecBase during the attention update. Only its first
            // deferred request posts an interrupt, then it supplies both vectors.
            $code = pack(
                'H*',
                '2878000447fa011e41fa00b021c8000841fa00c0377c4ef9ffe22748'
                . 'ffe441fa00c6377c4ef9ffd62748ffd8177c00ff012733fc400000df'
                . 'f09a2c7c001ffedc203c123456784eacffd0bdcb66680c8012345600'
                . '66600839000200dff01f675633fc000400dff09c4eacffd00c801234'
                . '56ff66420839000200dff01f6638177c00ff012633fcc00000dff09a'
                . '2a7c112233444eacffd00c87000000036618bbfc1122334466104a6b'
                . '0124660a4a6c01246604702a4e7570ff4e75bdfc001ffedc66360c80'
                . '12345678662e52872c4b508f4e73bdcb66220caf1122334400046618'
                . '52874eecffe2bdcb660e0817000566085287426e01244e734afc',
            ) . str_repeat("\0", 338);
            $guest = $machine->startHunk(self::codeHunk($code), 'Reschedule live attention and vectors');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRescheduleLatchesAttentionAndPostsOnlyOneSoftInterruptWhileDisabled(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Read SysFlags, INTREQR and the nesting byte after Reschedule, Enable and Permit.
            $code = pack(
                'H*',
                '2c7800040c2e00ff0127660000c84eaeff88203c112233ff4eaeffd00c80'
                . '11223300660000b0082e00070124670000a6323900dff01e080100026700'
                . '009833fc000400dff09c4eaeffd00c80112233ff66000082323900dff01e'
                . '08010002667433fc800400dff09c4eaeff82082e0007012466604eaeff7c'
                . '4a2e012766564eaeff7c0c2e00010127664a4eaeff884eaeffd0082e0007'
                . '0124673a323900dff01e08010002662e4eaeff824eaeff764a2e01276620'
                . '082e0007012467184eaeff760c2e00ff0127660c082e0007012466047000'
                . '4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'rescheduling attention');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0x03, 0x01, 0x01, 0], '68020 cache flags')]
    #[TestWith([0x07, 0x01, 0x1101, 0x1100], '68030 cache flags')]
    #[TestWith([0x0F, 0x11, 0x1111, 0x1100], '68040 cache flags')]
    public function testGuestCacheControlReturnsTheOldFlagsAndUpdatesTheInstructionCache(
        int $attention,
        int $initial,
        int $enabled,
        int $disabled,
    ): void {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: true);
            // Read the normalized old flags and inspect the CPU's actual
            // instruction cache register after disabling and re-enabling it.
            $code = pack(
                'H*',
                '2c78000441fa00763d500128203c00001101223c000011014eaefd7841'
                . 'fa005eb0a80002664c700072004eaefd7841fa004cb0a80006663a7000'
                . '72014eaefd784bfa00344eaeffe2080000006624700172014eaefd7841'
                . 'fa0024b0a8000a66124bfa00144eaeffe2080000006704702a4e7570ff'
                . '4e754e7a00024e73',
            ) . pack('nNNN', $attention, $initial, $enabled, $disabled);
            $guest = $machine->startHunk(self::codeHunk($code), 'CacheControl changes the live instruction cache');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testCacheControlResumesTheAttentionFlagsReadWithTheLiveGuestFrame(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair A6 and edit saved D3 after checking the frame and live D3.
            $code = pack(
                'H*',
                '2078000443fa004021c900082c7c00400000740b760c780d3a7c000e'
                . '7e00244f44fc00104ea8fd7866180c870000000166100c8300000063'
                . '6608bfca6604702a4e7520074e754e6b0cab0000000b000066260cab0000'
                . '000c0004661c0cab0000000d000866120cab0000000e000c66084a83'
                . '6604528760027ef6277c0000006300042c48508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover CacheControl attention flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'register save')]
    #[TestWith([true], 'register restore')]
    public function testCacheControlResumesAfterAStackFault(bool $restore): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Enter with an unmapped USP, or redirect USP after the attention
            // word faults. The handler repairs USP before the save or restore retries.
            $code = pack(
                'H*',
                '2c78000441fa007021c80008243c11223344263c55667788283c1234'
                . '56783a7c12347e001c3a00726610487a001a264f2e7c004000004eee'
                . 'fd78284e2c7c004000004eacfd78662a7a01da06be0566220c821122'
                . '3344661a0c835566778866120c8412345678660abafc12346604702a'
                . '4e7570ff4e7552874a0667160c8700000001660e4e6b207c00400000'
                . '4e602c4c60024e63508f4e73',
            ) . chr((int) $restore);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover CacheControl stack access');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, 0x40C0, 0x1234041B], 'status word')]
    #[TestWith([true, 0x42C0, 0x1234001B], 'condition word')]
    public function testGetCCExecutesTheInlineVectorForItsCpuProfile(bool $quickInterrupts, int $opcode, int $result): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: $quickInterrupts);
            // Leave the user-mode interrupt mask at four so a status-word
            // result can be distinguished from the condition word.
            $code = pack(
                'H*',
                '2c780004243a003cb4aefdf06630203c00000400223c000007004eaeff70'
                . '203c1234567844fc001b4eaefdf06410680e6a0c670ab0ba00106604702a'
                . '4e7570ff4e75',
            ) . pack('nnN', $opcode, 0x4E75, $result);
            $guest = $machine->startHunk(self::codeHunk($code), 'GetCC inline vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGetCCPreservesTheUpperWordAndProcessorFlags(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // GetCC replaces only the low word. Check N, Z, V, C and X
            // before comparing the full returned register.
            $code = pack(
                'H*',
                '2c780004203c1234567844fc001b4eaefdf0641c681a6a1867167200d301'
                . '0c010001660c0c801234001b6604702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'GetCC condition word');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testWaitEnablesInterruptsBeforeReturningToTheCaller(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Wait consumes the received bit, then exposes its return slot and
            // result to the pending IRQ before returning to the caller.
            $code = pack(
                'H*',
                '2c780004266e011441fa004621c8006833fc400000dff09a33fc800800df'
                . 'f09a33fc800800dff09c277c01000000001a203c010000004eaefec20c80'
                . '42000000660a4aab001a6604702a4e7570ff4e754e6843faffe6b3d06614'
                . '0c8001000000660c4aab001a6606203c4200000033fc000800dff09c4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Wait interrupt before return');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitResumesTheTaskLookupAndConsumesTheLivePendingMask(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler points A6 at a separate ExecBase. The selected
            // task already has one matching bit and one unrelated bit.
            $code = pack(
                'H*',
                '2a780004206d0114217c00000001001a41fa006021c8000849fa006047fa0184294b0114197c00ff'
                . '0126277c00000005001a2c7c004000007e0070034eadfec26a2c0c80'
                . '000000016624b3cb66200cab00000003001666160cab00000004001a'
                . '660c0c87000000016604702a4e7570ff4e7552872c4c508f4e73',
            ) . str_repeat("\0", 330);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover a guest Wait task lookup');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitRecordsTheMaskWhenSignalsAreAlreadyAvailable(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Wait consumes only the matching bit, records the full mask and keeps
            // the unrelated received bit.
            $code = pack(
                'H*',
                '2c780004266e01147050484022004eaefece703048404eaefec20c800010'
                . '000066180cab003000000016660e0cab00400000001a660470004e7570ff'
                . '4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'wait with signals ready');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0, 0x18], 'interrupts enabled')]
    #[TestWith([1, 0x14], 'one Disable')]
    #[TestWith([2, 0x10], 'two Disables')]
    public function testImmediateWaitReturnsTheTaskAndInterruptConditionCodes(int $depth, int $flags): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A pending signal returns without the Switch registers. GetCC
            // observes the caller's X flag and the IDNest-dependent result.
            $code = pack(
                'H*',
                '2c780004266e0114701072104eaefece7800183a007467084eaeff88'
                . '530466f8207c11223344227c556677882a7c667788997010223c1234'
                . '567844fc00104eaefec228404eaefdf0b03a003f6626b8fc00106620'
                . 'b7c9661cb1fc112233446614bbfc66778899660c0c81123456786604'
                . '7c2a60027cff183a001067084eaeff82530466f820064e75',
            ) . pack('CC', $depth, $flags);
            $guest = $machine->startHunk(self::codeHunk($code), 'Wait already has a signal');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitConsumesPendingSignalsBeforeHostTimeslicePreemption(): void
    {
        $clock = new class implements Clock {
            /** @var (\Closure(): bool)|null */
            public ?\Closure $expire = null;
            private int $now = 0;

            public function nanoseconds(): int
            {
                if ($this->expire !== null && ($this->expire)()) {
                    $this->now = 1;
                }

                return $this->now;
            }
        };
        $exec = new Exec($clock, quantum: 1);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            self::assertInstanceOf(InterpreterBus::class, $memory);
            // Mark entry, then wait with a signal already pending.
            $code = pack('H*', '2c78000411fc0001050070014eaefec24e75');
            $waiter = $machine->startHunk(self::codeHunk($code), 'Wait with an expiring host quantum');
            $exec->signal($waiter, 1);
            $clock->expire = static fn(): bool => $memory->readByte(0x500) === 1
                && ($exec->interruptsDisabled() || $waiter->sigRecvd === 0);
            $observed = null;
            $exec->addTask(new Task('peer'), static function () use ($waiter, &$observed): void {
                $observed = [$waiter->state, $waiter->sigRecvd];
            });

            $exec->run();

            self::assertSame([TaskState::Ready, 0], $observed);
            self::assertSame(1, $machine->exitCode($waiter));
        } finally {
            $clock->expire = null;
            $exec->shutdown();
        }
    }

    public function testBlockingWaitPassesSwitchRegistersForEachSleepAndRestoresInterruptNesting(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched Switch checks the registers and enabled interrupts
            // on both sleeps. It increments the A0 value that Wait puts back in A5.
            // The Task keeps the interrupt counter saved by the last switch.
            $code = pack(
                'H*',
                '2c780004266e011441fa008c2748002a7020484022004eaefec841fa'
                . '007e2d48ffcc4eaeff884eaeff8833fc400000dff09a2a7c12345678'
                . '223c11223344701048404eaefec27eff0c8000100000663ab3cb6636'
                . 'b1fc1234567a662ebbc8662a0c811122330166220c2e00010126661a'
                . '0c2b00ff0010661245fa00820c12000266084a2a000166027e2a4eae'
                . 'ff824eaeff8220074e7570004e7545fa0060b3ee011466500c290004'
                . '000f66480c2900ff001066400c2e00ff01266638343900dff01c0802'
                . '000e672c0c8111223301662449ee01a8b9c0661c49eeffcab9cd6614'
                . '74001412068212345678b1c26606528852124e73157c000100014e73'
                . '0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Wait resumes after an exception');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            $exec->signal($guest, 1 << 21);
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            $exec->signal($guest, 1 << 20);
            $exec->run();
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitUsesTheWaitMaskEditedWhileTheTaskWasAsleep(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The peer changes the wait mask from bit zero to bit one.
            // Post both bits so the waiter can check which one was consumed.
            $wait = pack(
                'H*',
                '2c780004266e011421cb050070014eaefec20c800000000266180cab0000'
                . '0001001a660e0cab0000000200166604702a4e7570ff4e75',
            );
            $signal = pack('H*', '2c78000422780500237c00000002001670034eaefebc702b4e75');
            $waiter = $machine->startHunk(self::codeHunk($wait), 'Wait for a live mask', priority: 1);
            $peer = $machine->startHunk(self::codeHunk($signal), 'Change the wait mask');
            $exec->run();

            self::assertSame(42, $machine->exitCode($waiter));
            self::assertSame(43, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitResumesAFaultingWaitListInsertion(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The final link write faults. The handler checks that the task is
            // marked Waiting and that the tail and node links are already visible.
            $wait = pack(
                'H*',
                '2c78000441fa002821c800082d7c0040000001ac70014eaefec20c800000'
                . '000166084a876704702a4e7570ff4e750caf00400000000266f20c290004'
                . '000f66eab3ee01ac66e441ee01a8b1d166dc0ca900400000000466d241ee'
                . '01a4234800047e01508f4e73',
            );
            $wake = pack(
                'H*',
                '2c780004226e01a4b3ee01ac66240c290004000f661c41ee01a4b1e90004'
                . '661241ee01a8b1d1660a70014eaefebc702b4e7570ff4e75',
            );
            $waiter = $machine->startHunk(self::codeHunk($wait), 'Wait repairs a broken tail link', priority: 1);
            $peer = $machine->startHunk(self::codeHunk($wake), 'Wake the repaired waiter');
            $exec->run();

            self::assertSame(42, $machine->exitCode($waiter));
            self::assertSame(43, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitRestoresTheInterruptNestingReturnedInD1BySwitch(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched Switch returns with a shallower interrupt nesting byte in D1.
            $wait = pack(
                'H*',
                '2c78000421ee0114050041fa003a2d48ffcc4eaeff884eaeff88203c'
                . '000010004eaefec20c800000100066164a2e012666104eaeff820c2e'
                . '00ff01266604702a4e7570ff4e7572004e73',
            );
            $signal = pack('H*', '2c78000422780500203c000010004eaefebc702b4e75');
            $waiter = $machine->startHunk(self::codeHunk($wait), 'Wait restores live D1', priority: 1);
            $peer = $machine->startHunk(self::codeHunk($signal), 'wake the waiter');
            $exec->run();

            self::assertSame(42, $machine->exitCode($waiter));
            self::assertSame(43, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitResumesAFaultingInterruptNestRestoreBeforeConsumingSignals(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Switch supplies a different nesting byte and returns an unmapped A6.
            // Switch checks the saved flags. The fault handler repairs A6 while
            // the wake signal is still pending.
            $code = pack(
                'H*',
                '2c78000441fa004e21c8000841fa002c2d48ffcc7e0070014eaefec20c80'
                . '0000000166124a07670e4a2e012666084eaeff82702a4e7570ff4e757c00'
                . '34170242000f0c42000866027c0172002c7c004000004e734a06671e0caf'
                . '00400126000266140c6f1d410006660c0ca900000001001a66027e012c78'
                . '0004508f4e73',
            );
            $waiter = $machine->startHunk(self::codeHunk($code), 'Wait restores nesting through live A6');
            $exec->run();
            self::assertSame(TaskState::Waiting, $waiter->state);

            $exec->signal($waiter, 1);
            $exec->run();

            self::assertSame(42, $machine->exitCode($waiter));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDispatchRestoresTheSavedInterruptCounterBeforeTheLaunchHook(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The launch hook samples the edited interrupt counter and master bit.
            // Wait then restores the caller's original interrupt nesting.
            $wait = pack(
                'H*',
                '2c780004266e011421cb050041fa00362748004608eb0007000e203c'
                . '000010004eaefec20c38000105046614083800060506660c0c2e00ff'
                . '01266604702a4e7570ff4e7511ee0126050431f900dff01c05064e75',
            );
            $signal = pack('H*', '2c78000422780500137c00010010203c000010004eaefebc702b4e75');
            $waiter = $machine->startHunk(self::codeHunk($wait), 'launch observes edited tc_IDNestCnt', priority: 1);
            $peer = $machine->startHunk(self::codeHunk($signal), 'edit the saved interrupt nesting');
            $exec->run();

            self::assertSame(42, $machine->exitCode($waiter));
            self::assertSame(43, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitSavesItsAdditionalForbidLevelAndRestoresTheCallersNesting(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The first task calls Wait under two Forbids. The peer checks the sleeping
            // task's saved count and its own ExecBase count, then signals the sleeper.
            $wait = pack(
                'H*',
                '2c78000493c94eaefeda21c005004eaeff7c4eaeff7c701048404eaefec2'
                . '0c8000100000661c0c2e0001012766144eaeff764eaeff760c2e00ff0127'
                . '660470004e7570ff4e75',
            );
            $wake = pack(
                'H*',
                '2c7800042278050074000c2e00ff012766080c2900020011670274ff7010'
                . '48404eaefebc20024e75',
            );
            $sleeper = $machine->startHunk(self::codeHunk($wait), 'sleeping with Forbid', priority: 1);
            $signaler = $machine->startHunk(self::codeHunk($wake), 'inspecting the sleeper');

            $exec->run();

            self::assertSame(0, $machine->exitCode($signaler));
            self::assertSame(0, $machine->exitCode($sleeper));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, false, false], 'tail call to Supervisor with stock Switch')]
    #[TestWith([true, false, false], 'wrapper around Supervisor with stock Switch')]
    #[TestWith([false, true, false], 'tail call to Supervisor with patched Switch')]
    #[TestWith([true, true, false], 'wrapper around Supervisor with patched Switch')]
    #[TestWith([false, true, true], 'tail call to Supervisor with a Switch patch ending in RTE')]
    #[TestWith([true, true, true], 'wrapper around Supervisor with a Switch patch ending in RTE')]
    public function testBlockingWaitInvokesThePatchedSupervisorVector(bool $wrapped, bool $patchSwitch, bool $manualReturn): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Supervisor sees the scheduled Switch entry and changes A0.
            // Wait restores A5 from the result and leaves the caller's stack intact.
            $code = pack(
                'H*',
                '2c78000441fa00d420aeffe441fa006e2d48ffe47c001c3a00cb6710'
                . '41fa00c020aeffcc41fa00902d48ffcc41fa00b821c80500264f2a7c'
                . '1122334470014eaefec20c8000000001662eb7cf662a203c11223345'
                . 'd086bbc0661e103a00890c0000016614103a007cb03a007c660abc3a'
                . '00776604702a4e7570ff4e7549eeffcab9cd6616b1fc11223344660e'
                . '0c290004000f660649fa004f5214207c11223345287a0038143a003c'
                . '66024ed44e9449fa003652144e75081700056610b1fc112233456608'
                . '49fa002152145288143a00166606287a000a4ed44e730000000000000000',
            ) . pack('CCC', (int) $wrapped, (int) $patchSwitch, (int) $manualReturn) . str_repeat("\0", 3);
            $guest = $machine->startHunk(self::codeHunk($code), 'Wait through patched Supervisor');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            // A second guest reads the wrapper's post-call marker while the waiter sleeps.
            $probeCode = pack('H*', '20780500700010104e75');
            $probe = $machine->startHunk(self::codeHunk($probeCode), 'probe sleeping Supervisor wrapper');
            $exec->run();
            self::assertSame(0, $machine->exitCode($probe));

            $exec->signal($guest, 1);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'call Supervisor and Switch from the supplied ExecBase')]
    #[TestWith([true], 'repair instruction fetch while following the supplied Supervisor vector')]
    public function testBlockingWaitInvokesTheVectorsInTheLiveExecBase(bool $fault): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Both hooks check the alternate base and the Wait registers. The
            // caller checks that the original stack and restored nesting survived.
            $code = pack(
                'H*',
                '2c780004244e266efec449fa0112296e01140114397cfdff012641ec01a8'
                . '294801a441ec01a4294801ac41fa0080397c4ef9ffca2948ffcc41fa0058'
                . '103a00a8670e41fa008c21c80008207c00400000397c4ef9ffe22948ffe4'
                . '7c007e002a4f2c4c70014e930c80000000016620bbcf661cbdcc66180c06'
                . '000166120c070001660c0c6e00ff01266604702a4e7570ff4e7547eeffca'
                . 'bbcb660ebdcc660a0c2e00ff012666027c014eeaffe2bdcc661e0c0100fd'
                . '66180c290004000f6610b3ee01a4660ab3ee01ac66047e0172004e730caf'
                . '004000000002660847faffb62f4b000a508f4e73',
            ) . chr((int) $fault) . str_repeat("\0", 1 + 54 + 0x1B2);
            $guest = $machine->startHunk(self::codeHunk($code), 'Wait through the live ExecBase');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            $exec->signal($guest, 1);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testBlockingWaitInvokesBothVectorsOnTheCallersSupervisorStack(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Enter supervisor mode before calling Wait. The two hooks mark
            // their calls, and Switch checks the supervisor bit in its frame.
            $code = pack(
                'H*',
                '2c78000441fa007e20aeffe44bfa00084eaeffe24e75284f41fa00482d48'
                . 'ffe441fa00502d48ffcc7c007e002f3c1020304070014eaefec20c800000'
                . '0001661c0c06000166160c07000166100c9f102030406608bfcc6604702a'
                . '4e732e4c70ff4e7347eeffcabbcb66027c012f3a00164e7508170005670a'
                . '0c290004000f66027e014e7300000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Wait from supervisor mode');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            $exec->signal($guest, 1);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testBlockingWaitUsesTheReservedSupervisorStackWithLittleGuestRam(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, memorySize: 0x40B0);
            $code = pack('n*', 0x2C78, 4, 0x7001, 0x4EAE, 0xFEC2, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'Wait');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            $exec->signal($guest, 1);
            $exec->run();

            self::assertSame(1, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSwitchPatchRunsOnceForWaitAndDirectSwitch(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The patch checks that Wait has marked the task as waiting, then updates
            // D6 and chains to the original Switch. It also runs once for a direct call.
            $code = pack(
                'H*',
                '2c780004224e307cffca45fa0054200a4eaefe5c45fa006824807c287010'
                . '48404eaefec20c800010000066300c8600000029662843fa004c0c110001'
                . '661e4beeffca4eaeffe20c860000002a660e43fa00320c11000266047000'
                . '4e7570ff4e7541fa00204a10660c226e01140c290004000f660452105286'
                . '2f3a00044e75000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'patched switch');
            $exec->addTask(new Task('signaler'), static function () use ($exec, $guest): void {
                $exec->signal($guest, 0x100000);
            });
            $exec->addTask(new Task('ready peer', -1), static function (): void {});

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestScheduleRepairsTheTaskFlagsReadAndUsesTheLiveReadyQueue(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Only the alternate ExecBase is scheduled. Its empty ready
            // queue prevents rotation even though a PHP peer is ready.
            $code = pack(
                'H*',
                '2c780004244e49fa009047ec019641eb00042688274b0008297c001f'
                . 'fff20114397cc00001243d7cc000012441fa003a21c800084bfa002c'
                . '4eaeffe2bdcc661e0c6c4000012466160c6ac0000124660e4a87670a'
                . '4a3805006604702a4e7570ff4e752c4c4eeaffd6bdcc661ab3fc001f'
                . 'fff266120c6c40000124660a43fa000a7e01508f4e734afc00000000',
            ) . str_repeat("\0", 430);
            $guest = $machine->startHunk(self::codeHunk($code), 'Schedule live task and ready list');
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x11FC, 1, 0x500, 0x702A, 0x4E75)), 'Schedule live-list peer');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestScheduleQueuesTheTaskBeforeTransferringThroughTheLiveSwitchTarget(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The alternate vector only supplies an address field. Its
            // handler observes the live queue before invoking stock Switch.
            $code = pack(
                'H*',
                '2c780004244e266e011449fa00dc294b0114397cc000012441fa0052'
                . '397c4afcffca2948ffcc41ec019643fa007620892149000823480004'
                . '58882288203c112233444bfa00224eaeffe20c86000000016610bdcc'
                . '660c0c38000105006604702a4e7570ff4e752c4c4eeaffd60c801122'
                . '3344662cbdcc66280c2b0003000f662041fa0020b7d06618b1eb0004'
                . '6612b7ec019e660c4a38050066067c014eeaffca4afc00000000',
            ) . str_repeat("\0", 484);
            $guest = $machine->startHunk(self::codeHunk($code), 'Schedule live Switch target');
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x11FC, 1, 0x500, 0x702A, 0x4E75)), 'Schedule switch peer');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestScheduleKeepsItsFifoPositionWhenAnInterruptWakesAnEqualPeer(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            $late = $machine->startHunk(self::codeHunk(pack(
                'n*', 0x2C78, 4, 0x7001, 0x4EAE, 0xFEC2, 0x11FC, 1, 0x501, 0x702A, 0x4E75,
            )), 'schedule late peer');
            $exec->run();
            self::assertSame(TaskState::Waiting, $late->state);

            // The Switch patch triggers an interrupt after Schedule has
            // requeued the current task. The handler wakes an equal peer.
            $code = pack(
                'H*',
                '2c780004286e011443fa00a04eaefeda4a80675a2640224e307cffca'
                . '45fa0058200a4eaefe5c41fa007e208043fa009041fa006223480012'
                . '70014eaeff5e33fc800200dff09a3d7cc00001244bfa00244eaeffe2'
                . '0c380001050066124a380501660c0c86000000016604702a4e7570ff'
                . '4e754eeeffd648e7c0c033fc800200dff09cb9eb000466027c014cdf'
                . '03032f3a00164e7533fc000200dff09c224b70014eaefebc4e750000'
                . '00007363686564756c65206c61746520706565720000000000000000'
                . '00000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Schedule preserves its ready position');
            $early = $machine->startHunk(self::codeHunk(pack('n*', 0x11FC, 1, 0x500, 0x702A, 0x4E75)), 'schedule early peer');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($early));
            self::assertSame(42, $machine->exitCode($late));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestScheduleRunsTheSwitchPatchBeforeTheReadyPeer(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The higher-priority observer waits until the caller wakes it under Forbid.
            $observerCode = pack('H*', '2c780004701048404eaefec27000103805024e75');
            $observer = $machine->startHunk(self::codeHunk($observerCode), 'schedule observer', priority: 1);
            // Schedule switches while leaving the caller ready. The patch checks that state
            // and the continuation on the user stack, then leaves a marker for the next task to read.
            $code = pack(
                'H*',
                '2c780004224e307cffca45fa0048200a4eaefe5c45fa006024804eaeff7c'
                . '43fa005a4eaefeda4a80671e2240701048404eaefebc4bfa00164eaeffe2'
                . '0c3800010502660470004e7570ff4e754eaeff764eeeffd6226e01140c29'
                . '0003000f661041faffda4e69b1d1660611fc000105022f3a00044e750000'
                . '00007363686564756c65206f6273657276657200',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'scheduled with a patch');

            $exec->run();

            self::assertSame(1, $machine->exitCode($observer));
            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestScheduleCanDispatchFromAnExplicitSupervisorCallWithNesting(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Schedule explicitly from Supervisor under Disable and Forbid. On
            // resume both counters and the disabled interrupt master are restored.
            $code = pack(
                'H*',
                '2c7800044eaeff884eaeff7c3d7c400001244beeffd64eaeffe24a6e'
                . '012666120839000600dff01c66087000303805004e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'explicit Schedule under nesting');
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x31FC, 1, 0x500, 0x702A, 0x4E75)), 'explicit Schedule peer');
            $exec->run();

            self::assertSame(1, $machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSwitchServicesAPendingInterruptBeforeSavingTheTask(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Post an interrupt at IPL 7. Switch opens it on the outgoing
            // supervisor frame before the equal-priority peer runs.
            $code = pack(
                'H*',
                '2c780004266e011443fa007641fa004e2348001241fa00682348000e'
                . '70014eaeff5e33fc800200dff09a4bfa00204eaeffe241fa004a0c10'
                . '0001660c0c38000105006604702a4e7570ff4e75007c070033fc8002'
                . '00dff09c4eeeffca33fc000200dff09c082f00050020670cb7ee0114'
                . '660612bc00014e7512bc00ff4e750000000000000000000000000000'
                . '00000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Switch pending interrupt');
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x11FC, 1, 0x500, 0x702A, 0x4E75)), 'Switch interrupt peer');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSwitchPublishesTheFrameAndNestingThroughTheLiveExecBase(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Replace the ExecBase cell on the supervisor stack. The switch
            // hook sees that base's old nesting in the task and its reset counters.
            $code = pack(
                'H*',
                '24780004266a011449fa0078294b0114397cfffe0126296a02300230'
                . '41fa00362748004208eb0006000e4bfa00202c4a4eaeffe20c380001'
                . '0502660c0c38000105006604702a4e7570ff4e7521cc00044eeaffca'
                . '41fa002cbdc866200c6effff012666180c6bfffe00106610206b0036'
                . 'b0fc0000670611fc0001050221ca00044e75',
            ) . str_repeat("\0", 0x234);
            $guest = $machine->startHunk(self::codeHunk($code), 'Switch publishes through live ExecBase');
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x11FC, 1, 0x500, 0x702A, 0x4E75)), 'Switch live-base peer');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSwitchRecoversTheLaunchPointReadAfterResettingNesting(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Recover through a replacement ExecBase after observing that
            // Switch reset the original base and kept its previous nesting.
            $code = pack(
                'H*',
                '24780004266a011449fa00a6294b0114397c01020126296a02300230'
                . '41fa004a21c8000841fa00662748004208eb0006000e4bfa00202c4a'
                . '4eaeffe20c3800020502660c0c38000105006604702a4e7570ff4e75'
                . '207c001ffdd0317cfffe012621c800044eeaffcabdfc001ffdd0661a'
                . '0c6effff012666120c40fffe660c11fc000105022c4c508f4e734afc'
                . '41fa0022bdc866160c6e01020126660e0c6bfffe0010660611fc0002'
                . '050221ca00044e75',
            ) . str_repeat("\0", 0x234);
            $guest = $machine->startHunk(self::codeHunk($code), 'Switch recovers the launch entry read');
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x11FC, 1, 0x500, 0x702A, 0x4E75)), 'Switch recovery peer');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSwitchOpensInterruptsBeforeCopyingTheSavedReturnPc(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Posting while the master is masked defers delivery until
            // Switch resets nesting, before its final user-stack stores.
            $code = pack(
                'H*',
                '2c78000443fa006841fa00422348001270014eaeff5e33fc800200df'
                . 'f09a4eaeff884bfa00124eaeffe24eaeff827000103805024e754e6c'
                . '297c11223344ffbe33fc800200dff09c4eeeffca33fc000200dff09c'
                . '0cac11223344ffbe660811fc000105024e7511fc000205024e750000'
                . '0000000000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Switch final frame store order');
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x702A, 0x4E75)), 'Switch order peer');
            $exec->run();

            self::assertSame(1, $machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSwitchKeepsItsOwnDisableAndForbidAcrossTheHandoff(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            $code = pack(
                'H*',
                '2c7800044eaeff884eaeff7c4bfa00364eaeffe24a6e0126661e0839'
                . '000600dff01c66140c3800010500660c4eaeff824eaeff76702a4e75'
                . '4eaeff824eaeff7670ff4e754eeeffca',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Switch under Disable and Forbid');
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x11FC, 1, 0x500, 0x702A, 0x4E75)), 'Switch nested peer');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSwitchYieldsToAnEqualPeerWithTimeLeft(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Reschedule and Schedule keep running within the quantum. A supervisor
            // frame passed to Switch is preserved when the guest voluntarily yields.
            $code = pack('H*', '2c78000470414eaefdfc4eaeffd04beeffd64eaeffe270424eaefdfc4beeffca4eaeffe270434eaefdfc70004e75');
            $guest = $machine->startHunk(self::codeHunk($code), 'guest switch');
            $exec->addTask(new Task('peer'), static function () use ($machine, $guest): void {
                self::assertSame(TaskState::Ready, $guest->state);
                self::assertSame('AB', $machine->serial->drain());
            });
            $exec->run();

            self::assertSame('C', $machine->serial->drain());
            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0xFFCA], 'Switch')]
    #[TestWith([0xFFD6], 'Schedule with quantum expired')]
    public function testGuestDispatchCountsLaunchesAndReloadsTheLiveExecBaseQuantum(int $vector): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Change Quantum, set its expired flag, then call Switch or Schedule.
            // Both launches reload Elapsed and clear just the quantum-expired flag.
            $firstCode = pack(
                'H*',
                '2c7800040cae00000001011c66440cae000400040120663e3d7c0009'
                . '01203d7c000101223d7c410001244bee' . sprintf('%04x', $vector) . '4eaeffe20cae00000003'
                . '011c66160cae00090009012066140c6e010001246610702a4e7570ff'
                . '4e7570fe4e7570fd4e7570fc4e75',
            );
            $peerCode = pack(
                'H*',
                '2c7800040cae00000002011c66220cae000900090120661c0c6e0100'
                . '012466183d7c000201223d7c41000124702b4e7570ff4e7570fd4e75'
                . '70fc4e75',
            );
            $first = $machine->startHunk(self::codeHunk($firstCode), 'quantum before and after switch');
            $peer = $machine->startHunk(self::codeHunk($peerCode), 'quantum at peer launch');
            $exec->run();

            self::assertSame(42, $machine->exitCode($first));
            self::assertSame(43, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDispatchRepairsTheLaunchPointReadAndCarriesTheCallerExecBase(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Repair the live LaunchPoint read. The incoming hook sees the
            // selected base, task, elapsed quantum and dispatch count.
            $code = pack(
                'H*',
                '2478000421ea02300508267c001ffc00277c000003000230426b0126'
                . '377c00090120377c00030122377c41040124277c00000007011c41fa'
                . '004243f80300702332d851c8fffc41fa001c21c800084bfa000a2c4a'
                . '4eaeffe24afc2c7c001ffdd04eeaffc4bdfc001ffdd0660c11fc0001'
                . '05002c4b508f4e734afcbdfc001ffc0066360c6effff0126662e0c6e'
                . '0009012266260c6e01040124661e0cae00000008011c6614b7ee0114'
                . '660e0c3800010500660611fc002a05012c780004207805084ed0',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Dispatch live launch recovery');
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x7000, 0x1038, 0x0501, 0x4E75)), 'Dispatch live launch peer');
            $exec->run();

            self::assertSame(TaskState::Removed, $guest->state);
            self::assertNull($machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'recover the ready read')]
    #[TestWith([true], 'recover the predecessor store after publishing the head')]
    #[TestWith([true, true], 'pass the repaired unlink registers to LaunchPoint')]
    public function testGuestDispatchSelectsTheTaskRecoveredFromTheReadyHead(bool $faultUnlink, bool $checkLaunchRegisters = false): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Fault while reading the ready head's successor. The handler
            // repairs A3 to the second runnable guest and updates the list head.
            $code = pack('H*', match (true) {
                $checkLaunchRegisters => '2c78000441fa003021c800084bfa00084eaeffe24afc21ee0230050841fa'
                    . '00622d48023041ee01962450245220bc004000004eeeffc4b7fc00400000'
                    . '6640264a208b2a5326bc004000002f0c49fa000c21cc0008285f508f4e73'
                    . 'b3fc00400000661c0c90004000006614b7ca6610224d20892689203c1234'
                    . '5678508f4e734afc45ee0196b1ca6614588ab3ca660e0c80123456006606'
                    . '11fc00010500207805084ed0',
                $faultUnlink => '2c78000441fa002221c800084bfa00084eaeffe24afc41ee019624502452'
                        . '20bc004000004eeeffc4b7fc004000006640264a208b2a5326bc00400000'
                        . '2f0c49fa000c21cc0008285f508f4e73b3fc00400000661c0c9000400000'
                        . '6614b7ca6610224d2089268911fc00010500508f4e734afc',
                default => '2c78000441fa002221c800084bfa00084eaeffe24afc41ee019624502452'
                        . '20bc004000004eeeffc4b7fc00400000660e264a208b11fc00010500508f'
                        . '4e734afc',
            });
            $guest = $machine->startHunk(self::codeHunk($code), 'Dispatch repairs the ready head');
            $first = $machine->startHunk(self::codeHunk(pack('H*', '7000103805004e75')), 'original ready head');
            $second = $machine->startHunk(self::codeHunk(pack('H*', '0c3800010500660a11fc002a0500702b4e7570ff4e75')), 'repaired ready head');
            $tasks = new \ReflectionProperty(Machine::class, 'tasks')->getValue($machine);
            self::assertInstanceOf(GuestTasks::class, $tasks);
            $tasks->refreshQueues(includeUnmapped: true);
            $exec->run();

            self::assertNull($machine->exitCode($guest));
            self::assertSame(43, $machine->exitCode($second));
            self::assertSame(42, $machine->exitCode($first));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDispatchDiscardsTheUnsavedContext(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Enter Dispatch through Supervisor. Its caller's context is never resumed.
            $code = pack('H*', '2c7800044beeffc44eaeffe270ff4e75');
            $guest = $machine->startHunk(self::codeHunk($code), 'guest dispatch');
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x702A, 0x4E75)), 'peer');
            $exec->run();

            self::assertSame(TaskState::Removed, $guest->state);
            self::assertNull($machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'null task')]
    #[TestWith([true], 'current task address')]
    public function testGuestSelfRemovalFreesItsMemoryListBeforePatchedDispatch(bool $explicitTask): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Dispatch checks supervisor mode, the removed state, and that AllocAbs can
            // reclaim the exact block previously attached to the outgoing task.
            $code = pack(
                'H*',
                '2c780004224e307cffc445fa003c200a4eaefe5c45fa0062248041fa0064'
                . '4eaeff224a806b1e224045fa005224a90010206e011441e8004a4eaeff10'
                . ($explicitTask ? '226e0114' : '93c94e71')
                . '4eaefee070ff4e754eaeff6a4a806622226e01140c290006000f'
                . '6616227a001e70404eaeff34b0ba0014660611fc000105002f3a00044e75'
                . '000000000000000000000000000000000000000000000001000000000000'
                . '0040',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'removing itself', priority: 1);
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x7000, 0x1038, 0x0500, 0x4E75)), 'dispatch observer');

            $exec->run();

            self::assertSame(TaskState::Removed, $guest->state);
            self::assertNull($machine->exitCode($guest));
            self::assertSame(1, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'default supervisor stack')]
    #[TestWith([1], 'extended frame supplied by the Supervisor patch')]
    #[TestWith([2], 'caller-supplied supervisor stack')]
    #[TestWith([4], 'caller already in supervisor mode')]
    #[TestWith([5], 'extended frame on the active supervisor stack')]
    public function testGuestSelfRemovalCallsSupervisorAndDiscardsItsFrameBeforeDispatch(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Supervisor records the handoff and can extend the frame. Dispatch
            // verifies that its stack pointer no longer includes that frame.
            $code = pack(
                'H*',
                '2c78000421ee003605101e3a00b6080700016722203c000001007201'
                . '4eaeff3a06800000010021c005104eaeff6a203805104eaeff640807'
                . '000267104eaeff6a200f04800000001021c0051021eeffe4050021ee'
                . 'ffc6050441fa00182d48ffe441fa00462d48ffc693c94eaefee070ff'
                . '4e75661a31fc0001050808070000670e3d7c8000012821cd050c4bfa'
                . '00082f3805004e753f172f6f000400023f7c002000062a78050c4ed5'
                . 'bff80510660e0c7800010508660631fc002a05082f3805044e75',
            ) . pack('n', $mode << 8);
            $guest = $machine->startHunk(self::codeHunk($code), 'guest self-removal supervisor handoff', priority: 1);
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x7000, 0x3038, 0x0508, 0x4E75)), 'supervisor handoff observer');
            $exec->run();

            self::assertSame(TaskState::Removed, $guest->state);
            self::assertNull($machine->exitCode($guest));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, false], 'empty list sentinel')]
    #[TestWith([true, false], 'null list head')]
    #[TestWith([false, true], 'nested Forbid')]
    public function testGuestSelfRemovalExposesTheEmptyMemoryListToSupervisor(bool $nullHead, bool $alreadyForbidden): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Supervisor records the live list address, the actual head, and the
            // condition codes left by task nesting and the self-removal decision.
            $code = pack(
                'H*',
                '2c780004266e011449eb004a' . ($nullHead ? '4294' : '4e71')
                . '21eeffe4050441fa001c2d48ffe4' . ($alreadyForbidden ? '4eaeff7c' : '4e714e71')
                . '93c9243c1357246844fc00004eaefee04afc4eaefdf00c40' . ($alreadyForbidden ? '0004' : '0014')
                . '660611fc002a0500b1cc660611fc002a0501b494660611fc002a05022f3805044e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'self-removal with an empty memory list', priority: 1);
            $probeCode = pack('n*', 0x2038, 0x0500, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($probeCode), 'read the empty memory-list handoff');

            $exec->run();

            self::assertSame(TaskState::Removed, $guest->state);
            self::assertSame(0x2A2A2A00, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testDefaultTaskFinaliserReloadsExecBaseForTheCleanupVector(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The child returns with unrelated values in A6 and A1. Its FreeVec
            // hook checks ExecBase and the exit value. A RemTask hook records
            // any call through that vector during the default finaliser.
            $code = pack(
                'H*',
                '2c78000421eefd50050441fa00582d48fd5021eefee2050841fa006a2d'
                . '48fee243fa006e137c00010009137c0008000e41fa00ba2348003a41fa'
                . '02b2234800362348003e45fa000e97cb4eaefee6203805004e752c7c00'
                . '123456227c01234567702a4e7511fc002a0501bdf80004660e0c800000'
                . '002a660611fc002a05002f3805044e7511fc002a05022f3805084e75',
            ) . str_repeat("\0", 604);
            $guest = $machine->startHunk(self::codeHunk($code), 'default finaliser cleanup registers');

            $exec->run();

            self::assertSame(0x2A2A0000, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testDefaultAddTaskFinaliserHandsOffThroughPatchedDispatch(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The higher-priority child returns from its entry point. Dispatch checks
            // that D0 still contains the child's result and its Task is marked removed.
            $code = pack(
                'H*',
                '2c780004224e307cffc445fa004e200a4eaefe5c45fa0064248043fa0062'
                . '137c0001000941fa00b42348003a41fa01ac2348003e2348003645fa001c'
                . '97cb4eaefee64a80670c0c3800010500660470004e7570ff4e75702a4e75'
                . '0c800000002a6612226e01140c290006000f660611fc000105002f3a0004'
                . '4e7500000000',
            ) . str_repeat("\0", 348);
            $guest = $machine->startHunk(self::codeHunk($code), 'creator with Dispatch patch');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAddTaskCapturesTheExecBaseDefaultFinaliserWhenItIsQueued(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AddTask queues a child under Forbid. The creator restores TaskExitCode
            // before the child starts, so the child must use the finaliser it saved.
            $code = pack(
                'H*',
                '2c780004202e0138675641fa0072208041fa00562d4801384eaeff7c43fa'
                . '0066137c0001000941fa00b82348003a41fa01b02348003e2348003645fa'
                . '002897cb4eaefee64a8067182d7a003401384eaeff7641fa002e0c100001'
                . '660470004e7570ff4e75702a4e750c800000002a660841fa001010bc0001'
                . '2f3a00044e75000000000000',
            ) . str_repeat("\0", 348);
            $parent = $machine->startHunk(self::codeHunk($code), 'default finaliser override');

            $exec->run();

            self::assertSame(0, $machine->exitCode($parent));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddTaskAcceptsAnEntryFinaliserAndNameInRom(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, romImages: [
                0xF80000 => pack('H*', '702a4e750c800000002a660611fc000105002c78000493c94eeefee0'),
                0xF80100 => "ROM task\0",
            ]);
            // The child returns 42 from ROM. Its ROM finaliser verifies the result,
            // writes the marker, and removes the child through Exec.
            $code = pack(
                'H*',
                '2c78000443fa0048137c00010009237c00f80100000a41fa00922348003a'
                . '41fa018a2348003e23480036247c00f80000267c00f800044eaefee64a80'
                . '670c0c3800010500660470004e7570ff4e75',
            ) . str_repeat("\0", 348);
            $parent = $machine->startHunk(self::codeHunk($code), 'ROM task creator');

            $exec->run();

            self::assertSame(0, $machine->exitCode($parent));
            self::assertNull($exec->findTask('ROM task'));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddTaskInheritsSignalAndTrapMasksWithClearPendingState(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Replace the ExecBase masks. The child checks the fresh Task record and
            // allocates from both masks. The creator keeps its original allocation.
            $code = pack(
                'H*',
                '2c7800040cae0000ffff013c66682d7c80000000013c3d7cc000014043fa'
                . '00c2137c0001000970ff234000162340001a2340001e3340002441fa0102'
                . '2348003a41fa01fa2348003e2348003645fa002c97cb4eaefee64a80671c'
                . '41fa00820c100001661270ff4eaefeb60c800000001f660470004e7570ff'
                . '4e752c780004206e01140ca880000000001266ea4aa8001666e44aa8001a'
                . '66de4aa8001e66d80c68c000002266d04a68002466ca70ff4eaefeb60c80'
                . '0000001e66bc70004eaefeb64a8066b270ff4eaefeaa0c800000000d66a4'
                . '41fa000a10bc000170004e750000',
            ) . str_repeat("\0", 348);
            $parent = $machine->startHunk(self::codeHunk($code), 'task mask defaults');

            $exec->run();

            self::assertSame(0, $machine->exitCode($parent));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, 1], 'inherited handler')]
    #[TestWith([true, 2], 'explicit handler')]
    public function testGuestAddTaskOnlyInheritsAnExceptionHandlerWhenNoneIsSupplied(bool $explicit, int $expected): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The higher-priority child posts an exception to itself. Each handler
            // checks its signal mask and exception data before leaving its marker.
            $code = pack(
                'H*',
                '2c78000441fa00682d48013443fa0080137c00010009'
                . ($explicit ? '41fa005a2348002a' : '4e714e714e714e71')
                . '237c12345678002641fa00c22348003a41fa01ba2348003e2348003645fa'
                . '001a97cb4eaefee64a80670a41fa0042700010104e7570ff4e752c780004'
                . '702072204eaefec8702072204eaefece70004e75740160027402b3fc1234'
                . '5678660e0c8000000020660641fa000610824e750000',
            ) . str_repeat("\0", 348);
            $parent = $machine->startHunk(self::codeHunk($code), 'task exception defaults');

            $exec->run();

            self::assertSame($expected, $machine->exitCode($parent));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'self-removal')]
    #[TestWith([1], 'removal before first dispatch')]
    public function testGuestRemTaskUsesPatchedFreeVecAndFreeEntryInOrder(int $removeOther): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The patched FreeVec sees the removed ETask before either of the
            // FreeEntry calls. Each hook forwards to the original vector.
            $code = pack('n*', 0x2C78, 4, 0x7C00 | $removeOther) . pack(
                'H*',
                '49fa0162294600044bfa017241fa01ca2b48003a43e80100'
                . '2b4900362b49003e1b7c000a00094a8667061b7c00f600091b7c0008000e'
                . '41ed004e2b48004a41ed004a2b48005241fa01044eaeff224a806b6e2940'
                . '0008224041ed004a4eaeff0a41fa00ea4eaeff224a806b542940000c2240'
                . '41ed004a4eaeff0a296efd500010296eff1e001441fa003c2d48fd5041fa'
                . '00622d48ff1e224d45fa009c97cb4eaefee6b08d661a4a86670a224d4eae'
                . 'fee04a80660c0c94000000036604702a4e7570ff4e7541fa009e220943fa'
                . '00b04a90665c0c290006000f66540c2e00ff0127664cb2a9002266462241'
                . '52902f2800104e7543fa007020110c800000000167100c80000000026622'
                . 'b1e9000c661c6006b1e900086614102900074400b02e0127660852912f29'
                . '00144e7541fa003820bcfffffffe4e7541fa002c4aa8000466ee2c780004'
                . '93c94eaefee060e200000000000000000000000000000001000000010000'
                . '0010',
            ) . str_repeat("\0", 372);
            $guest = $machine->startHunk(self::codeHunk($code), 'patched task memory cleanup');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'another task removes the child')]
    #[TestWith([true], 'the child removes itself')]
    public function testGuestRemTaskFreesMemoryAddedToTheLiveListByFreeVec(bool $selfRemoval): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FreeVec checks the live list head and inserts a second node before it.
            // The patched FreeEntry records whether teardown visits the new node.
            $code = pack(
                'H*',
                '2c7800044eaeff7c7010223c000100014eaeff3a2a407010223c0001'
                . '00014eaeff3a21c0050849fa00e221cc051021cd051441fa01322948'
                . '003a41fa032a294800362948003e197c0008000e197c00ff00091e3a'
                . '00b46706197c0001000941ec004a208d42a80004214d00082b480004'
                . '58882a88224c45fa008697cb4eaefee621eefd50050041fa00382d48'
                . 'fd5021eeff1e050c41fa00562d48ff1e1e3a006a6606224c4eaefee0'
                . '4eaeff762d780500fd502d78050cff1e7000303805044e7524780510'
                . '45ea004a20780514b1d26616207805082488214a000420b805142478'
                . '051425480004207805004ed0b1f80508660631fc002a05042f38050c'
                . '4e752c78000493c94eeefee0',
            ) . chr($selfRemoval ? 2 : 0) . str_repeat("\0", 605);
            $guest = $machine->startHunk(self::codeHunk($code), 'RemTask reads its live list after FreeVec');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testRemTaskUsesTheLiveCleanupVectorsAndGuestReturnAddresses(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $victim = $exec->addTask(new Task('ready victim', -1), static function (): void {
                self::fail('The removed task ran');
            });
            // Unlink from the supplied ready list and call its cleanup vectors.
            // Both callbacks return to the guest routine that called them.
            $code = pack(
                'H*',
                '2a7800042c4d43fa011a4eaefeda4a80670000d8284047fa056c7010223c000100014eaeff3a4a806700'
                . '00c0244041ec004a43e80004208a214a0008248925480004294b0022197c0008000e4dfa03942d6d0114'
                . '011441ed019643e8000420892148000841ee019643e80004208c214c00082889294800041d7c00ff0126'
                . '3d7c4ef9fd4e41fa006a2d48fd503d7c4ef9ff1c41fa00722d48ff1e7c002e2dfd502f2dff1e41fa0076'
                . '2b48fd502b48ff1e224c4eb816e02b47fd502b5fff1e41ee019643e80004b3d06620b1e80008661a0c2e'
                . '00ff012666122c4d4a80660c0c86000000026604702a4e752c4d70ff4e750c97000008006726b3cb6622'
                . 'b9ef0004661c7c014e750c97000008006710b1ca660c0c860000000166047c024e757cff4e7572656164'
                . '792076696374696d',
            ) . str_repeat("\0", 1196);
            $guest = $machine->startHunk(self::codeHunk($code), 'RemTask with a live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(TaskState::Removed, $victim->state);
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRemTaskOfAnotherTaskReturnsZeroAndTheEmptyMemoryListAddress(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack(
                'H*',
                '2c78000443fa00264eaefeda4a80671822402440702a4eaefee04a8066'
                . '0a45ea004ab1ca66024e7570ff4e75'
                . '72656164792076696374696d00',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'remover');
            $victim = $exec->addTask(new Task('ready victim', -1), static function (): void {
                self::fail('The removed task ran');
            });

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertSame(TaskState::Removed, $victim->state);
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'ready target')]
    #[TestWith([true], 'waiting target')]
    public function testRemTaskOfAnotherTaskDeliversPendingInterruptBeforeMarkingItRemoved(bool $waiting): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The pending handler checks the unlink results, the old task state,
            // and the saved caller register and return address on the user stack.
            $queue = $waiting ? '01a4' : '0196';
            $code = pack(
                'H*',
                '2c78000441fa007821c8006843fa00e421c90504137c' . ($waiting ? '0005' : '00ff') . '000941fa01'
                . '322348003a41fa032a234800362348003e45fa00ae97cb4eaefee62278'
                . '050433fc800800dff09a33fc400000dff09a33fc800800dff09c263c13'
                . '572468203c998877664eaefee04a806612227805040c290006000f6606'
                . '203805004e7570014e752f0a11fc002a050124780504b68a66440c8099'
                . '887766663cb5ee' . $queue . '67360c2a' . ($waiting ? '0004' : '0003')
                . '000f662e45ee' . $queue . 'b3ca6626588a'
                . 'b1ca66204e6a0caa13572468000466142f0841faffa2b1ea000c205f66'
                . '0611fc002a050033fc000800dff09c245f4e732c780004700148404eae'
                . 'fec211fc002a05024e75',
            ) . str_repeat("\0", 604);
            $guest = $machine->startHunk(self::codeHunk($code), 'RemTask interrupt after unlink');

            $exec->run();

            self::assertSame(0x2A2A0000, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testChildVectorsOperateOnTheGuestExtendedTaskList(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Populate the private child list and check the queries and orphan calls.
            // After ChildFree reclaims both allocations, use only the allocator.
            $code = pack(
                'H*',
                '2c7800042a6e01142e0d7056223c000100014eaefd542b40002208ed0003'
                . '000e284049ec001c41ec00042888294c000870074eaefd120c8000000002'
                . '660000be7056223c000100014eaefd54264027470014277c000000070018'
                . '204c224b4eaeff0a70074eaefd120c80000000046600008c700772134eae'
                . 'fd0c0c8000000007667ab280667670074eaefd1870074eaefd120c800000'
                . '00026662204c224b4eaeff0a70004eaefd184aab0014664e204c224b4eae'
                . 'ff0a7020223c000100014eaefd542740003072004eaeff282c0070074eae'
                . 'fd1e' . str_repeat('4e71', 10) . '72004eaeff2890860c80'
                . '00000088660470004e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'child vectors');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testChildFreeAndOrphanExposeTheCallbackFrameAndGuestLinks(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FreeVec checks the saved A2 slot, changes it, and leaves both allocations live.
            // The orphan calls then inspect the list links and the fields in each detached child.
            $code = pack(
                'H*',
                '2c780004246e011447fa019849fa01c84bfa01f8254b002208ea0003000e41eb001c43e8'
                . '0004208c214d0008288d294800042a892b4c0004297c1122334400142b7c556677880014'
                . '297c0000000700182b7c000000080018297c12345678003043fa00d22d49fd5041fa0136'
                . '247c1020304070074eaefd1eb5fc10203041660000b00c100002660000a80c8000000063'
                . '6600009e0cac12345678003066000092003c001f70074eaefd1824404eaefdf00c800000'
                . '00106678b5cc6674b1cd667045eb001cb3ca66680c81000000076660bbd4665cb5ec0004'
                . '6656bbd266520cac1122334400146648003c001f70004eaefd1824404eaefdf00c800000'
                . '00106630b4fc0000662a4a816626b1cd662245eb001cb3ca661ab5ed00046614588ab5d5'
                . '660eb5d1660a4aad00146604702a4e7570ff4e7543faff42b3ef0008665cb5cc66584a10'
                . '662a0caf102030400004664a0c801234567866420c8100000007663a10bc00012f7c1020'
                . '30410004704d4e750c800000004d66220caf1020304100046618b9eb001c66120cac1234'
                . '56780030660810bc000270634e7510bc00ff4e75',
            ) . str_repeat("\0", 158);
            $guest = $machine->startHunk(self::codeHunk($code), 'child cleanup stack and links');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testChildFreeCarriesTheRegistersReturnedByBothFreeVecCalls(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The first FreeVec changes A2 and D6. The second receives those
            // values and changes D6, A4 and the saved caller A2.
            $code = pack(
                'H*',
                '2c780004206e011476001628000e2828002247fa00cc49fa00fc4bfa'
                . '012c08e80003000e214b002241eb001c43e80004208c214c00082889'
                . '29480004297c000000070018297c1234567800302a2efd5041fa0040'
                . '2d48fd50247c102030407c0070074eaefd1e2d45fd50206e01141143'
                . '000e214400220c8687654321665eb9fc214365876656b5fc30405060'
                . '664e702a4e754a86661cb5cc663eb3fc1234567866360caf10203040'
                . '0004662c244d7c164e75b3cd6622b5cd661e0c860000001666162f7c'
                . '304050600004287c214365872c3c876543214e757cff4e7570ff4e75',
            ) . str_repeat("\0", 156);
            $guest = $machine->startHunk(self::codeHunk($code), 'live FreeVec registers during ChildFree');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testChildStatusAndWaitExposeTheSearchCursorAndFlags(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Check the child and tail cursors on a hit and miss, then check the
            // condition flags from copying the ID in the immediate ChildWait path.
            $code = pack(
                'H*',
                '2c780004246e011447fa00ae4bfa00de254b002208ea0003000e41eb001c49e80004208d'
                . '214d00082a8c2b4800042b7c765432100018203c76543210003c001f4eaefd1220404eae'
                . 'fdf0b0fc000466640c8176543210665cb3cd66580c4000104e7166507000003c001f4eae'
                . 'fd1220404eaefdf0b0fc0002663a4a816636b3cc66320c4000104e71662a70ff003c001f'
                . '4eaefd0c20404eaefdf0b0fcffff66140c81ffffffff660c0c4000184e716604702a4e75'
                . '70ff4e75',
            ) . str_repeat("\0", 104);
            $guest = $machine->startHunk(self::codeHunk($code), 'child search cursors and flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testChildVectorsUseTheLiveExecBaseAndFreeVec(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Invoke the public vectors with an alternate current task and FreeVec.
            // Check status, a missing child, a child with no argument, and orphan-all.
            $code = pack(
                'H*',
                '2a7800044dfa036a49fa047e47fa04a645fa04ce2d4c0114294b0022197c0008000e49eb001c41ec0004'
                . '288a294a00082488254c0004257c000001bc0018254b00147c003d7c4ef9fd4e41fa00662d48fd50203c'
                . '000001bc4eb815120c80000000046648b3ca664470094eb8151e4a80663a4a866636203c000001bc4eb8'
                . '151e0c8600000001662470004eb815184aaa00146618b3cc661441ec0004b1d4660cb9ec000866062c4d'
                . '702a4e752c4d70ff4e75b3ca660452864e757cff4e75',
            ) . str_repeat("\0", 1118);
            $guest = $machine->startHunk(self::codeHunk($code), 'child vectors with a live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExecLibraryStartsWithItsSystemOpenAndVectorChecksum(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Check the library header and sum the live negative vector area.
            $code = pack(
                'H*',
                '2c7800040c2e009c0009662c0c2e0004000e66240c6e00010020661c20'
                . '4e7000322e0010e2496002d06051c9fffcb06e001c6604702a4e7570ff'
                . '4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'initial exec.library header');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestOldOpenLibraryTailCallsTheLiveOpenLibraryVector(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The alternate OpenLibrary checks the zero version, the flags,
            // the unchanged arguments and the original caller's return slot.
            $code = pack(
                'H*',
                '2a7800042c7c0014000041fa00303d7c4ef9fdd82d48fdda43fa006647fa'
                . '001c207c12345678203cdeadbeef243cabcdef1244fc001b4eadfe684e75'
                . '663e653c693a6b387200d3810c8100000001662c4a806628b7d76624bdfc'
                . '00140000661cb1fc1234567866140c82abcdef12660c45fa000eb3ca6604'
                . '702a4e7570ff4e756f6c646f70656e2e636f6d7061742e6c696272617279'
                . '0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'OldOpenLibrary live tail vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testExecLibraryOpenCloseAndVectorPatchingFromGuestCode(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Open and close exec.library V40, replace the reserved vector
            // with a function returning 42, then restore its original target.
            $code = pack(
                'H*',
                '2c78000443fa006670284eaefdd8b08e66520c6e00020020664a22404e'
                . 'aefe620c6e00010020663c224e307cffe845fa0038200a4eaefe5c2800'
                . '4eaeffe80c800000002a661e224e307cffe820044eaefe5cb08a660e72'
                . '004eaeffe80280000000044e7570ff4e75702a4e75657865632e6c6962'
                . '7261727900',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'patch Exec');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([6, 0x0000, 0x0001, 0x00], 'open from zero')]
    #[TestWith([6, 0x7FFF, 0x8000, 0x0A], 'open with signed overflow')]
    #[TestWith([6, 0x8000, 0x8001, 0x08], 'open with negative count')]
    #[TestWith([6, 0xFFFF, 0x0000, 0x15], 'open with carry')]
    #[TestWith([12, 0x0001, 0x0000, 0x04], 'close to zero')]
    #[TestWith([12, 0x8000, 0x7FFF, 0x04], 'close with signed overflow')]
    #[TestWith([12, 0x0000, 0xFFFF, 0x14], 'close with borrow')]
    public function testExecLibraryManagementVectorsUseA6AndSetConditionCodes(
        int $offset,
        int $initialCount,
        int $expectedCount,
        int $expectedCcr,
    ): void {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Invoke the live vector with a library record on the guest stack.
            // The system base's own open count must stay intact.
            $code = pack(
                'H*',
                '2a7800043a2d0020284f4fefffde2c4f3d7a004e0020343a004641f5'
                . '200044fc001f4e9024404eadfdf03600200a2e4cb67a00326624362e'
                . '0020b67a0026661aba6d002066140c42fffa6606bdc0670660084a80'
                . '6604702a4e7570ff4e75',
            ) . pack('n*', -$offset, $initialCount, $expectedCount, $expectedCcr);
            $guest = $machine->startHunk(self::codeHunk($code), 'exec.library management vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestLibOpenResumesTheCountIncrementAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Dispatch through ExecBase with an unmapped A6. The handler repairs
            // A6 and checks the saved flags from loading the original base into D0.
            $code = pack(
                'H*',
                '2078000443fa002e21c900082c7c8040000044fc00174ea8fffa0c808040'
                . '0000660e322800200c4100026604702a4e7570ff4e750c2f001800096702'
                . '70ff2c48508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'LibOpen count recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestLibCloseResumesTheCountDecrementAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Dispatch through ExecBase with an unmapped A6. The handler repairs
            // A6 before the decrement, and LibClose then clears D0.
            $code = pack(
                'H*',
                '2078000443fa002621c900082c7c0040000070634ea8fff44a80660c3228'
                . '00204a416604702a4e7570ff4e752c48508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'LibClose count recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([18, 0, 0, 0x14], 'LibExpunge')]
    #[TestWith([24, 0, 0, 0x14], 'LibReserved')]
    #[TestWith([792, 0, 0, 0x14], 'ExecReserved04')]
    #[TestWith([798, 0, 0, 0x14], 'ExecReserved05')]
    #[TestWith([804, 0, 0, 0x14], 'ExecReserved06')]
    #[TestWith([822, 0, 0, 0x14], 'ExecReserved08')]
    #[TestWith([636, 0, 0x11223344, 0x1B], 'CacheClearU')]
    #[TestWith([642, 0, 0x11223344, 0x1B], 'CacheClearE')]
    #[TestWith([648, 0, 0, 0x14], 'CacheControl')]
    #[TestWith([762, 0, 0, 0x14], 'CachePreDMA with a zero address')]
    #[TestWith([762, 0x00010203, 0x00010203, 0x10], 'CachePreDMA with a low address')]
    #[TestWith([762, 0xA0010203, 0xA0010203, 0x18], 'CachePreDMA with a high address')]
    #[TestWith([768, 0, 0x11223344, 0x1B], 'CachePostDMA')]
    public function testExecReservedAndCacheVectorResults(int $offset, int $address, int $expectedD0, int $expectedCcr): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Check D0 and CCR together with the untouched address and length.
            $code = pack(
                'H*',
                '2c780004343a005a45f62000207a004a43fa0042203c1122334444fc'
                . '001b4e9226404eaefdf03600200bb67a00366620b0ba002a661ab1fa'
                . '0020661447fa0016b3cb660c0c91123456786604702a4e7570ff4e75'
                . '12345678',
            ) . pack('NNnn', $address, $expectedD0, -$offset, $expectedCcr);
            $guest = $machine->startHunk(self::codeHunk($code), 'exec.library reserved or cache vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0x17A, 396, 1], 'library')]
    #[TestWith([0x15E, 432, 1], 'device')]
    #[TestWith([0x150, 486, 0], 'resource')]
    public function testGuestModuleAddUsesTheLiveListAndRetriesItsFinalLinkWrite(int $list, int $vector, int $checksum): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // A fault on the predecessor write exposes the links already
            // published in the alternate list. The hooks check caller stack and nesting.
            $code = pack(
                'H*',
                '2c78000441fa00c238183a18361047f65000266b000249fa02604bfa03e4'
                . '45f4400041ea00042488257c004000000008197c00ff0127197c00ff0126'
                . '41fa0042397c4ef9fe562948fe5841fa005021c800082c4c224d7c007e00'
                . '4e93bbd2661cbbea000866160c0600016610be43660c0c2e00ff01276604'
                . '702a4e7570ff4e75bdcc6616b3cd66120c2e00ff0127660a41faffcab1d7'
                . '66027e014e750caf0040000000026618bbea000866120cad004000000004'
                . '66084a2e012766027c012b4a0004204a508f4e73',
            ) . pack('n*', $list, -$vector, $checksum) . str_repeat("\0", 426 + 0x188 + 36);
            $guest = $machine->startHunk(self::codeHunk($code), 'Add module to the live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0x17A, 396], 'library')]
    #[TestWith([0x15E, 432], 'device')]
    public function testGuestModuleIsLinkedBeforePermitSchedulesAndSumLibraryRuns(int $list, int $addVector): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Schedule sees the published module. SumLibrary then sees the
            // register results from inserting its node at the head of the list.
            $code = pack(
                'H*',
                '2c78000449fa00944bfa00c8341547f6200045fa008e157c00010009'
                . '296effd8000441fa00342d48ffd841fa004a2d48fe58342d0002223c'
                . '87654321224a3d7c800001244eb620000c1400026604702a4e757000'
                . '10144e754a146614b5d366100c2e00ff0127660852142f2c00044e75'
                . '18bc000360f40c1400016618b3ca6614b1cb6610b08b660c0c818765'
                . '4301660452144e7518bc00044e75',
            ) . str_repeat("\0", 56) . pack('n*', $list, -$addVector);
            $guest = $machine->startHunk(self::codeHunk($code), 'publish before SumLibrary');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2|3|4|5 $mode */
    #[TestWith([0], 'OpenDevice lookup fails')]
    #[TestWith([1], 'SetFunction schedules before SumLibrary')]
    #[TestWith([2], 'PutMsg signals a guest port')]
    #[TestWith([3], 'OpenLibrary keeps lookup and driver open under one Forbid')]
    #[TestWith([4], 'ReleaseSemaphore returns from the recoverable alert')]
    #[TestWith([5], 'CloseDevice has no open driver')]
    public function testInternalPermitRunsThePatchedScheduleBeforeContinuing(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Protected callbacks request scheduling. Schedule must run once the
            // protection ends, with the result and any following callback intact.
            $code = pack(
                'H*',
                '2c78000449fa0194296effd8000441fa01782d48ffd84bfa01903b7c00'
                . '0600103b7c002800143b7c4ef9fffa41fa01282b48fffc7c001c3a01f0'
                . '670000a60c06000167320c06000267640c060004670000b40c06000567'
                . '0000c641fa00e62d48feee43fa01b470274eaefdd8bbc0660000ce6000'
                . '00c041fa00f82d48fd8641fa00fa2d48fe58224d307cfffa45fa00e020'
                . '0a4eaefe5c41fa00beb1c0660000a00c2c000100026600009660000088'
                . '4eaefd664a8067000088264041fa00b42d48febe43fa0106337c002000'
                . '12204b4eaefe92204b4eaefe8c41fa00f0b1c0665e605241fa005e2d48'
                . 'feee41fa012c43fa00da700072004eaefe440c80ffffffff663c603041'
                . 'fa00e44eaefdd241fa00622d48ff9641fa00d44eaefdc6601618bc0001'
                . '43fa00a608ee000701244eaefe3e4a80660a0c5401016604702a4e7570'
                . 'fe4e754eaeffd04a066704200d4e7518bc000170004e754a2c000166e2'
                . '207800044a2801276bd818bc0001200e4e754e754eaeffd018bc00014e'
                . '750c54010166be197c000100024e750c1400016606197c000100012f2c'
                . '00044e75',
            ) . str_repeat("\0", 126) . "missing.device\0\0" . chr($mode) . "\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'scheduling from internal Permit');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'call both hooks through the live ExecBase')]
    #[TestWith([true], 'repair the CacheClearU entry after its instruction fetch faults')]
    public function testGuestSetFunctionUsesTheLiveExecBaseForNestingAndBothCallbacks(bool $fault): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The cache hook sees the new vector and both saved values. The
            // checksum hook sees the released task nesting and live registers.
            $code = pack(
                'H*',
                '2c780004266efe5e49fa03664bfa0490197c00ff0127197c00ff01263b7c'
                . '4ef9fffa2b7c10203040fffc41fa006e1e3a00c2670e41fa00a621c80008'
                . '207c00400000397c4ef9fd842948fd8641fa0074397c4ef9fe562948fe58'
                . '2c4c224d207c1337fffa203c506070807c004e930c801020304066200c06'
                . '0002661abdcc66160c2e00ff0127660e0cad50607080fffc6604702a4e75'
                . '70ff4e75bdcc66224a2e0127661cbbef000466160caf102030400008660c'
                . '0cad50607080fffc66027c014e75bdcc66fab3cd66f60c2e00ff012766ee'
                . '0c06000166e87c024e750caf004000000002660841faffb22f48000a508f'
                . '4e73',
            ) . chr((int) $fault) . str_repeat("\0", 1 + 636 + 0x128 + 6 + 36);
            $guest = $machine->startHunk(self::codeHunk($code), 'SetFunction with live ExecBase and vectors');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSetFunctionCallsCacheAndChecksumHooksInOrder(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // CacheClearU sees the new vector and CHANGED flag under Forbid.
            // SumLibrary sees the original A1 after Permit. SetFunction returns the old vector.
            $code = pack(
                'H*',
                '2c7800047030223c000100014eaeff3a4a8067422440508a47fa0092357c'
                . '4ef9fffa254bfffc357c0008001041fa00302d48fd8641fa00522d48fe58'
                . '224a307cfffa49fa0066200c4eaefe5cb08b660a202a00224e7570ff4e75'
                . '70fe4e757001b3ca661c5280b9eafffc66145280082a0001000e670a5280'
                . '4a2e0127660270112540002293c94e757005b3ca661852800c2e00ff0127'
                . '660e52800caa0000001100226602702a254000224e754e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SetFunction hook order');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSetFunctionCarriesLiveRegistersBetweenHooks(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // CacheClearU supplies D7 to SumLibrary, which returns D6.
            // SetFunction returns the original vector address in D0.
            $code = pack(
                'H*',
                '2c78000441fa00482d48fd8641fa00442d48fe58282efeee41fa00442008307cfeec224e'
                . '7e017c024eaefe5cb08466300c870000002a66280c860000002b662041fa001cb1eefeee'
                . '6616702a4e757e2a4e750c870000002a66027c2b4e754e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SetFunction live cache and checksum registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSetFunctionReadsSavedValuesAfterTheHooksReturn(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // CacheClearU redirects the checksum through the saved A1 slot.
            // Both hooks edit the old address on the stack before SetFunction returns it.
            $code = pack(
                'H*',
                '2c78000449fa00d447fa00f24bfa0036397c4ef9fffa297c11112222fffc397c00060010'
                . '41fa00402d48fd8641fa006a2d48fe58307cfffa224c203c123456784eaefe5c0c805566'
                . '778866160c2c00020020660e0cac12345678fffc6604702a4e7570ff4e75b9ef00046660'
                . '0caf1111222200086656bbef000c66504a2e0127664a2f4b00042f7c334455660008197c'
                . '0001002093c94e75b3cb66300caf3344556600046626bbef000866200c2e00ff01276618'
                . '0c2c0001002066102f7c556677880004197c000200204e75197c00ff00204e75',
            ) . str_repeat("\0", 74);
            $guest = $machine->startHunk(self::codeHunk($code), 'SetFunction saved library base and old vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSetFunctionResumesAFlagWriteAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first library pointer is unmapped. Its bus-error handler
            // redirects A1 to a writable library before SetFunction resumes.
            $code = pack(
                'H*',
                '2c78000441fa004021c8000845fa0046227c001ffff8307cfffa47fa0030'
                . '200b4eaefe5c0c80123456786616323a00200c414ef9660c223a0018b28b'
                . '6604702a4e7570ff4e75224a508f4e734e754ef912345678000000000000'
                . '00000000000000000000000600000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SetFunction flag write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSetFunctionResumesRestoringTheOldVectorAfterAStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The replacement SumLibrary vector leaves an unmapped user stack.
            // The handler restores its saved old-vector slot for the final pop.
            $code = pack(
                'H*',
                '2c78000441fa004621c8000841fa00322d48fe5843fa0046307cfffa47fa'
                . '0036200b7c004eaefe5c0c8012345678660c0c86000000016604702a4e75'
                . '70ff4e75205f224f2e7c004000004ed04e617c01508f4e734e754ef91234'
                . '567800000000000000000000000000000000000600000000000000000000'
                . '000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SetFunction old vector recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'call Alert through the live ExecBase')]
    #[TestWith([true], 'repair ExecBase after Forbid faults')]
    public function testGuestSumLibraryUsesTheLiveExecBaseForNestingAndAlert(bool $fault): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched Alert sees the computed sum and changes both that
            // sum and the saved D7. Permit must release the same live counter.
            $code = pack(
                'H*',
                '2c780004266efe5849fa012a4bfa025441fa00a22d48ff9641fa0070397c'
                . '4ef9ff942948ff96197c00ff0127197c00ff01263b7c0001001c3b7c0006'
                . '00101b7c0004000e2c4c41fa006e21c800087c001c3a007467062c7c0040'
                . '00002e3c12345678224d4e930c871234567966180c6d7777001c6610bdcc'
                . '660c0c2e00ff01276604702a4e7570ff4e75bdcc66264a2e012766200c87'
                . '0100000366180caf123456780004660e0c416666660852af0004323c7777'
                . '4e750caf00400127000266022c4c508f4e73',
            ) . chr((int) $fault) . str_repeat("\0", 1 + 108 + 0x128)
                . pack('n*', 0x1111, 0x2222, 0x3333) . str_repeat("\0", 36);
            $guest = $machine->startHunk(self::codeHunk($code), 'SumLibrary with live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSumLibraryCallsTheAlertVectorOnMismatchAndUpdatesTheChecksum(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Checksum an initial table, corrupt it, and verify that the patched Alert
            // sees the error and old sum under Forbid before SumLibrary stores the new sum.
            $code = pack(
                'H*',
                '2c7800047030223c000100014eaeff3a4a8067602440508a357c1234fffe'
                . '157c0006000e357c00080010224a4eaefe560c6a1234001c66400c2a0004'
                . '000e663841fa003a2d48ff96357caafffffe7e63224a4eaefe560c870000'
                . '0063661a0c6aaaff001c66120c2e00ff0127660a202a00224e7570ff4e75'
                . '70fe4e7570010c8701000003661452804a2e0127660c52800c6a1234001c'
                . '6602702a254000224e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SumLibrary checksum alert');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSumLibraryResumesTheInitialFlagReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first library pointer is unmapped. The handler redirects A1
            // before the checksum scan, which must then use the repaired base.
            $code = pack(
                'H*',
                '2c78000441fa004421c8000845fa0048227c00400000203caaaa55554eae'
                . 'fe560c80aaaa0000661e0c8100006666661647fa001eb1cb660e342a001c'
                . '0c4266666604702a4e7570ff4e75224a508f4e7311112222333300000000'
                . '000000000000000000000400000600000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SumLibrary flag read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSumLibraryResumesAReverseScanAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The declared negative size runs the scan beyond RAM. The
            // handler redirects A0 and D0 for the final word of the sum.
            $code = pack(
                'H*',
                '2c78000441fa003c21c80008327c2000137c0004000e337c200200104269'
                . '001c47fa002c4eaefe560c8100001234660e3429001c0c4212346604702a'
                . '4e7570ff4e75204b70007200508f4e731234',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SumLibrary reverse scan recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSumLibraryResumesTheChecksumWriteAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Alert redirects A1 to unmapped RAM. The handler restores the
            // library pointer before the mismatched sum is stored.
            $code = pack(
                'H*',
                '2c78000441fa003c21c8000841fa002c2d48ff9645fa003a224a7c004eae'
                . 'fe560c8600000001660e342a001c0c4266666604702a4e7570ff4e75227c'
                . '004000004e75224a7c01508f4e7311112222333300000000000000000000'
                . '000000000400000600000000000000000000000100000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SumLibrary checksum write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSumLibraryPublishesItsScanAndStoresTheAlertResult(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Alert checks the scan registers and the saved D7, then updates both
            // D1 and the saved D7. A second call verifies the disabled checksum path.
            $code = pack(
                'H*',
                '2c78000449fa00fc4bfa0046397ce000fffe397c1200fffc397c0100fffa397c2000fff8'
                . '397c00080010397c4567001c197c0004000e41fa00602d48ff96224c203cabcd98762e3c'
                . '102030404eaefe560c8710203041663c0c6c7777001c66340c2e00ff0127662c422c000e'
                . '224c7211702a44fc001b4eaefe5624404eaefdf00c800000001f660c0c81000000116604'
                . '200a4e7570ff4e75675c655a6b5869567c00dd860c8600000001664a0c87010000036642'
                . '0c80abcd4567663a0c8100001300663245ecfff8b1ca662ab3cc66260caf102030400004'
                . '661cbbef000866164a2e012766102f7c102030410004223c000077774e7572004e75',
            ) . str_repeat("\0", 42);
            $guest = $machine->startHunk(self::codeHunk($code), 'SumLibrary checksum scan and Alert result');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSumLibraryCarriesAlertRegistersAfterRecovery(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Alert changes D6, A4 and the new checksum in D1.
            // SumLibrary reloads the caller's saved D7 before returning.
            $code = pack(
                'H*',
                '2c78000441fa004e2d48ff9643fa0064137c0004000e337c00060010337c0001001c337c'
                . '1234fffe7c047e054eaefe560c860000002a66300c8700000005662841fa0030b9c86620'
                . '0c684567001c6618702a4e750c8701000003660a7c2a2849223c000045674e7570ff4e75',
            ) . str_repeat("\0", 42);
            $guest = $machine->startHunk(self::codeHunk($code), 'SumLibrary live Alert registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([492], 'RemResource')]
    #[TestWith([360], 'RemPort')]
    #[TestWith([606], 'RemSemaphore')]
    public function testGuestResourceLookupAndPublicRemovalResumeAFaultingWrite(int $removeOffset): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Look up a resource in a separate ExecBase. Its removal faults
            // after updating the predecessor. Repair the successor and look it up again.
            $code = pack('n*', 0x2C78, 4, 0x266E, -484, 0x286E, 2 - $removeOffset) . pack(
                'H*',
                '2a6efe1041fa00c8117c00ff0127117c00ff'
                . '01262c4845ee015041ea00042488254a000843fa020641fa00922348000a'
                . '4e9343fa00884e9547fa01f2b08b665041fa005221c8000826bc00400000'
                . '224b203c112233447e004e940c8011223344662eb3ca662a47ea0004b1cb'
                . '6622b5ea0008661c0c070001661643fa00404e954a80660c0c2e00ff0127'
                . '6604702a4e7570ff4e750caf00400004000266140c9200400000660cb3ca'
                . '66084a2e012766027e0141ea00042488508f4e73',
            ) . "fixture.resource\0\0" . str_repeat("\0", 0x15E + 14);
            $guest = $machine->startHunk(self::codeHunk($code), 'Live resource lookup and removal');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestLibraryAndResourceListsPublishRecordsAndCallGuestVectors(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Register a library, check its version and checksum, patch a vector, and let its
            // expunge routine unlink it. A caller-owned resource uses the same guest list ABI.
            $program = pack(
                'H*',
                '000003f30000000000000002000000000000000100000067000000'
                . '04000003e9000000672c78000441fa015c93c995ca70244eaeffac'
                . '4a8067000116284041fa015e2948000a197c0006000e197c000500'
                . '09397c00070014224c4eaefe74b9ee017a660000ec0c2c0004000e'
                . '660000e24a6c001c670000da43fa012470084eaefdd84a80660000'
                . 'ca43fa0114700774374eaefdd8b08c660000b80c82000000376600'
                . '00ae43fa00f84eaefe68b08c660000a00c6c000200206600009622'
                . '4c207cabcdffe245fa00bc200a4eaefe5c41fa00aeb088667a4eac'
                . 'ffe20c800000002d666e224c4eaefe56224c4eaefe62224c4eaefe'
                . '624a6c00206656224c4eaefe6e0c8000000051664843fa00944eae'
                . 'fe684a80663c47f90000000043fa00922749000a224b4eaefe1a43'
                . 'fa00844eaefe0eb08b661cb7ee01506616224b4eaefe1443fa006c'
                . '4eaefe0e4a80660470004e7570ff4e750c820000000767044a8266'
                . 'f0526e0020200e4e75536e002070004e75224e2c7800044eaeff04'
                . '70514e7570054e75702d4e7500000130000001440000014c000001'
                . '2c0000015affffffff666978747572652e6c696272617279006669'
                . '78747572652e7265736f757263650000000003f700050000016201'
                . '66016a016e01720001000100f200000000000003f2000003eb0000'
                . '0004000003f2',
            );
            $guest = $machine->startHunk($program, 'publish library and resource');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestOpenLibraryUsesTheLiveListAndRecoversTheVersionRead(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The alternate ExecBase supplies the list and lookup hook.
            // Repair the returned candidate's invalid version-word address.
            $code = pack(
                'H*',
                '2a7800042c7c001400001d7c00ff012741fa00703d7c4ef9feec2d48feee'
                . '41fa008c21c8000847fa00d041fa00a6377c4ef9fffa2748fffc377c0040'
                . '001443fa00a07023243c123456784eadfdd8b7c0662c0c860000002a6624'
                . '0c8212345678661cbdfc0014000066140c2e00ff0127660c0c2d00ff0127'
                . '6604702a4e7570ff4e7545ee017ab5c8661e45fa0054b5c966164a2e0127'
                . '66100c2d00ff01276608203c001fffec4e7570004e75b1fc001fffec661c'
                . '0c820000002366144a2e0127660e0c2d00ff01276606204b508f4e734afc'
                . 'bdcb66d2b1cb66ce7c2a200b4e75616c7465726e6174652e6c6962726172'
                . '7900000000000000',
            ) . str_repeat("\0", 34);
            $guest = $machine->startHunk(self::codeHunk($code), 'OpenLibrary alternate list and version recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestOpenLibraryUsesAPatchedFindNameAndStillChecksVersion(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $program = pack(
                'H*',
                '000003f30000000000000001000000000000000000000023000003e9'
                . '000000232c78000443fa007670284eaefdd84a806650224e307cfeec'
                . '45fa004c200a4eaefe5c280043fa005670294eaefdd84a80663043fa'
                . '004870284eaefdd8b08e662222404eaefe62224e307cfeec20044eae'
                . 'fe5c43fa00284eaefe684a80660470004e7570ff4e7545ee017ab5c8'
                . '660a0c1100456604200e4e7570004e75455845432e4c494252415259'
                . '00000000000003f2',
            );
            $guest = $machine->startHunk($program, 'patch FindName before opening');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testOpenLibraryPreservesEditableGuestSlotsAcrossLookupAndOpen(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FindName substitutes the saved name before returning an old library.
            // The retry and the open callback use that name under the same Forbid.
            $code = pack(
                'H*',
                '2c78000441fa00622d48feee47fa013249fa01564bfa002e377c00010014397c00090014'
                . '397c00060010397c4ef9fffa41fa00b62948fffc43fa00f8742270074eaefdd8b08c661c'
                . '0c820000002366140c2e00ff0127660c0c2c000300206604702a4e7570ff4e75bbef000c'
                . '660000c00c8200000007660000b64a2e0127660000ae4a2c0020663a45fa00a8b5c96600'
                . '009eb5ef0004660000960caf0000002200086600008a45fa00932f4a000493c92f7c0000'
                . '00230008197c00010020200b4e75b1cb666845fa0073b5c96660b5ef0004665a0caf0000'
                . '002300086650197c00020020200c4e75bdcc6642bbef000c663c0caf0000002300086632'
                . '24780004b5ef000466284a2a0127662245fa002db5c9661a0c820000000766120c2c0002'
                . '0020660a197c00030020200c4e7570004e756f726967696e616c006e65770000',
            ) . str_repeat("\0", 74);
            $guest = $machine->startHunk(self::codeHunk($code), 'OpenLibrary retry stack');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testOpenLibraryCarriesLiveRegistersAcrossLookupOpenAndClose(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // FindName supplies D7 to the library. Open and Close return
            // their live register values, with the caller's D2 restored by Open.
            $code = pack(
                'H*',
                '2c78000441fa00c4317c000c0010317c00250014317c4ef9fffa317c4ef9fff443fa006a'
                . '2149fffc43fa007c2149fff641fa00502d48feee43fa007470247e037c0474054eaefdd8'
                . '41fa0080b088665a0c870000002a66520c860000002b664a0c8200000005664222404eae'
                . 'fe620c870000002c663420780004bdc8662c702a4e757e2a41fa004420084e750c870000'
                . '002a660e0c820000002466067c2b200e4e7570004e757e2c4e7570ff4e75666978747572'
                . '652e6c69627261727900',
            ) . str_repeat("\0", 48);
            $guest = $machine->startHunk(self::codeHunk($code), 'OpenLibrary live lookup and module registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testOpenLibraryPassesTheMinimumToFindNameAndComparesItAsASignedWord(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // FindName sees the minimum in D2 and the same nesting across both lookups.
            // Minimum 41 skips Exec V40, while minimum -1 accepts it and preserves caller D2.
            $code = pack(
                'H*',
                '2c78000447fa00a249fa00a241fa00502d48feee743f7029224c4eaefdd8'
                . '4a8066380c820000003f66300c9300000002662870ff224c4eaefdd8b08e'
                . '661c0c820000003f66140c9300000003660c0c2e00ff01276604702a4e75'
                . '70ff4e754a2e0127663ab3cc663622130c810000000267160c8200000029'
                . '66244a816712b1ce661c529370004e750c82ffffffff660e43ee017ab1c9'
                . '66065293200e4e7526bcffffffff70004e7500000000657865632e6c6962'
                . '7261727900',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'OpenLibrary minimum version');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testOpenLibraryUsesTheVersionReturnedByPatchedFindName(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FindName lowers the live minimum from 90 to 40 for a v42
            // library and edits OpenLibrary's saved caller D2 separately.
            $code = pack(
                'H*',
                '2c78000441fa00362d48feee47fa006c41fa004e2748fffc43fa008224'
                . '3c11223344705a4eaefdd8b08b660c0c82556677886604702a4e7570ff'
                . '4e750c820000005a662cb1cb67280caf112233440008661e2f7c556677'
                . '8800087428200b4e750c82000000286608b7ce6604200e4e7570004e75'
                . '4ef9000000000000000000000000000000000000000000060022002a00'
                . '00000000000000000000006c6976652e6c69627261727900',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'OpenLibrary live version');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testOpenLibraryRetriesWhenFindNameReturnsTheSameCandidate(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // FindName returns the same node on each retry and upgrades its
            // version on the third lookup.
            $code = pack(
                'H*',
                '2c78000441fa008a317c00060010317c00220014317c4ef9fffa43fa00562149fffc41fa'
                . '00262d48feee43fa004e70257e004eaefdd841fa0058b08866380c87000000036630702a'
                . '4e75528743fa00420c87000000016712b1c966120c87000000036606337c002500142009'
                . '4e7570004e75200e4e7570ff4e75666978747572652e6c69627261727900',
            ) . str_repeat("\0", 42);
            $guest = $machine->startHunk(self::codeHunk($code), 'OpenLibrary retry of a live candidate');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestTaggedOpenLibraryRetriesThroughTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first open edits the stack name. InitResident switches A6,
            // and the retry sees both changes and returns its own flags.
            $code = pack(
                'H*',
                '2a7800044dfa031c49fa058041fa00603d7c4ef9fdd82d48fdda41fa00'
                . '703d7c4ef9ffa02d48ffa241fa007a3d7c4ef9ff9a2d48ff9c41fa0086'
                . '397c4ef9fdd82948fdda264f7c0070074eadfcd6641a0c800000002a66'
                . '12b7cf660ebdcc660a0c860000000366024e7570ff4e754a80666641ef'
                . '0004b3c8665e0c917574696c665612bc00587c0170004e750c86000000'
                . '0166440c110058663e41fa003e20087c024e750c8600000002662c41fa'
                . '002cb3c866244a8166202c4c7c034e754a8066160c11005866100c8600'
                . '0000036608702a003c00014e754afc',
            ) . str_repeat("\0", 1264);
            $guest = $machine->startHunk(self::codeHunk($code), 'TaggedOpenLibrary live lookup and retry');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestTaggedOpenLibraryRecoversTheStackNameCopy(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The caller's return fits on the temporary stack, but the
            // name buffer does not. Repair USP and the two live cursors.
            $code = pack(
                'H*',
                '2c78000441fa003621c8000841fa004e2d48fdda2a4f7c0070073e7c0018'
                . '4eaefcd60c800000002a660ebbcf660a0c860000000166024e7570ff4e75'
                . '0caffffffffc0002664843edffe44e6123780014001841fa003c5286508f'
                . '4e7341ef0004b3c8662a0c917574696c66220ca96974792e000466180ca9'
                . '6c6962720008660e0ca961727900000c6604702a4e754afc7574696c69747900',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'TaggedOpenLibrary recover the name copy');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testTaggedOpenLibraryCarriesLiveRegistersThroughResidentInitialisation(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Each patched vector advances D7. The retry also reads D6
            // from InitResident and exposes a final D5 to the caller.
            $code = pack(
                'H*',
                '2c78000441fa00442d48fdda41fa005e2d48ffa241fa00682d48ff9c7e007c007a007007'
                . '4eaefcd60c800000002a666a0c870000000466620c8600000012665a0c85000000096652'
                . '4e754a8767180c870000000366120c8600000012660a7e047a09702a4e757e0170004e75'
                . '0c870000000166f47e0241fa002620084e750c870000000266e241fa0016b3c866da4a81'
                . '66d67e037c1270004e7570ff4e7500000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'TaggedOpenLibrary live resident registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'opens immediately')]
    #[TestWith([1], 'no resident')]
    #[TestWith([2], 'initialises resident and retries')]
    public function testTaggedOpenLibraryUsesGuestHooksAndAStackLocalName(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The patched OpenLibrary, FindResident and InitResident inspect their arguments
            // and call order. Each attempt shares one writable name, and a fresh call rebuilds it.
            $code = pack('n*', 0x2C78, 4, 0x7C00 | $mode) . pack(
                'H*',
                '47fa013049fa013441fa00722d48fdda41fa00662d48fe6a'
                . '41fa00cc2d48ffa241fa00f02d48ff9c2a4f70074eaefcd6bbcf66442213'
                . '4a8667120c8600000001671c0c8100000004662e60080c81000000016624'
                . '0c800000002a661c600c0c810000000266124a80660e4a86670642937c00'
                . '60b6702a4e7570ff4e754a8066f841ef0004b3c866f00c2e00ff012766e8'
                . '221366380c917574696c66dc0ca96974792e000466d20ca96c6962720008'
                . '66c80ca961727900000c66be2749000452934a86671e12bc005570004e75'
                . '0c81000000036654b3eb0004664e0c11005566485293702a4e750c930000'
                . '0001663a41ef0004b3c86632b3eb0004662c0c1100556626529370000c86'
                . '000000016702200c4e750c9300000002660e4a81660ab3cc660652937000'
                . '4e7526bcffffffff70004e7500000000000000004afc',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'TaggedOpenLibrary hooks');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testTaggedOpenLibraryUsesTheEmptyPrefixForTagZero(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The OpenLibrary hook receives ".library" on the guest stack.
            // A0 ends after the source suffix and D1 retains its upper bytes.
            $code = pack(
                'H*',
                '2c780004266e000a47eb000d41fa00142d48fdda223c1122334470004e'
                . 'aefcd64e756628b1cb66240c8111223300661c0c912e6c696266140ca9'
                . '726172790004660a4a2900086604702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'TaggedOpenLibrary empty prefix');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testTaggedOpenLibraryReturnsTheSuffixAndExecIdentification(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both tags return their address in D0 and A0. The suffix lookup
            // clears the low byte of D1, and the Exec ID is also in lib_IdString.
            $code = pack(
                'H*',
                '2c780004223c1122334470fa4eaefcd6673eb088663a0c811122330066'
                . '320c902e6c6962662a0ca872617279000466204a280008661a70f94eae'
                . 'fcd66712b088660eb0ae001866084a106704702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'TaggedOpenLibrary identification');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAnotherGuestCanCallAndExpungeALibraryAfterItsPublisherExits(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $probe = self::codeHunk(pack('n*', 0x2C78, 4, 0x7200, 0x4EAE, 0xFF28, 0x4E75));
            $before = $machine->startHunk($probe, 'memory before publishing');
            $exec->run();
            $available = $machine->exitCode($before);
            self::assertIsInt($available);
            $publisher = $machine->startHunk(pack(
                'H*',
                '000003f30000000000000001000000000000000000000025000003'
                . 'e9000000252c78000441fa006293c995ca70244eaeffac4a806718'
                . '224041fa00662348000a137c000900084eaefe7470004e7570ff4e'
                . '75200e4e7570004e75224e2c7800042051246900042488214a0004'
                . '70007200302900123229001093c1d0814eaeff2e70174e7570614e'
                . '7500000032000000360000003a0000002e00000064ffffffff7375'
                . '727669766f722e6c69627261727900000000000003f70005000000'
                . '68006c0070007400780000000003f2',
            ), 'library publisher');
            $exec->run();
            self::assertSame(0, $machine->exitCode($publisher));
            $client = $machine->startHunk(pack(
                'H*',
                '000003f30000000000000001000000000000000000000013000003e9'
                . '000000132c78000443fa00344eaefe684a80672628404eacffe20c80'
                . '000000616618224c4eaefe62224c4eaefe6e0c800000001766047000'
                . '4e7570ff4e757375727669766f722e6c6962726172790000000003f2',
            ), 'library client and expunger');

            $exec->run();

            self::assertSame(0, $machine->exitCode($client));
            $after = $machine->startHunk($probe, 'memory after expunging');
            $exec->run();
            self::assertSame($available, $machine->exitCode($after));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'published base')]
    #[TestWith([1], 'alternate base')]
    public function testTwoLibraryOpensRetainThePublisherUntilTheLastClose(int $alternateBase): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The first guest publishes the library. It can return its registered
            // base or allocate another base in the guest that opens it.
            $library = pack('n*', 0x2C78, 4, 0x7C00 | $alternateBase) . pack(
                'H*',
                '21c6050c41fa00b021c8050861244a80671c21c005002240'
                . '41fa00ae2348000a137c000900084eaefe7470004e7570ff4e7541fa0086'
                . '93c995ca703072004eeeffac200e4ab8050c671c20380504661648e70022'
                . '2c78000461d8245f2c5f4a80670a21c005042040526800204e75b08e66bc'
                . '536e002066182f0e2c780004225761124ab8050c67062278050061062c5f'
                . '70004e7570003029001093c00680000000304eeeff2e2f0e224e2c780004'
                . '4eaeff042c5f60da702a4e75ffffff88ffb4ffecffd6fffcffff6c656173'
                . '652e6c69627261727900',
            );
            $publisher = $machine->startHunk(self::codeHunk($library), 'library publisher');
            $exec->run();
            self::assertSame(0, $machine->exitCode($publisher));

            $opens = pack(
                'H*',
                '2c78000443fa002870004eaefdd84a806718280043fa001870004eaefdd8'
                . 'b084660821c0051070004e7570ff4e756c656173652e6c69627261727900',
            );
            $opener = $machine->startHunk(self::codeHunk($opens), 'open twice and pass the base');
            $exec->run();
            self::assertSame(0, $machine->exitCode($opener));

            // The third guest unlinks the library. The old entry works through
            // both opens, then AllocAbs can reclaim the code and returned base.
            $closes = pack(
                'H*',
                '2c7800042278050028780510200cb0b80504670a4ab8050c665ab9c96656'
                . '4eaefe6e4a80664e43fa007270004eaefdd84a80664061424a806638224c'
                . '4eaefe624a80663061324a806628224c4eaefe624a806620227805087002'
                . '4eaeff344a80671243ecffe070304eaeff344a806704702a4e7570ff4e75'
                . '2278050870024eaeff344a8066104eacffe20c800000002a66e270004e75'
                . '70fe4e756c656173652e6c69627261727900',
            );
            $closer = $machine->startHunk(self::codeHunk($closes), 'unlink and close twice');
            $exec->run();
            self::assertSame(42, $machine->exitCode($closer));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([414], 'CloseLibrary')]
    #[TestWith([402], 'RemLibrary')]
    #[TestWith([438], 'RemDevice')]
    public function testGuestModuleCloseAndExpungeRestoreTheLiveExecBase(int $vector): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The callback sees Forbid on the calling base only. It
            // redirects the saved A6 so Permit updates a second base.
            $code = pack(
                'H*',
                '2a7800044dfa00e849fa022447fa00bc41fa0064377c00120010377c4ef9'
                . 'fff42748fff6377c4ef9ffee2748fff03d7cffff0126397cff000126224b4ead'
                . sprintf('%04x', -$vector & 0xFFFF)
                . 'bdcc662e0c800000002a66260c8100000011661e41fa00980c68ff000126'
                . '66120c6cffff0126660a0c6dffff012666024e7570ff4e75653c693a67386b36'
                . '7400d5020c020001662c41fa0064b1ef00046622bdc9661ebdc0661a0c68ff000126'
                . '66120c6dffff0126660a2f4c0004702a72114e7570ff4e75',
            ) . str_repeat("\0", 694);
            $guest = $machine->startHunk(self::codeHunk($code), 'guest module close or expunge via alternate ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([414], 'CloseLibrary')]
    #[TestWith([402], 'RemLibrary')]
    #[TestWith([438], 'RemDevice')]
    public function testGuestModuleCloseAndExpungeResumeTheForbidAccess(int $vector): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs A6 after Forbid faults. The module
            // receives the repaired base in the saved caller slot.
            $code = pack(
                'H*',
                '2a78000441fa006421c8000847fa009e41fa0072377c4ef9fff42748fff6'
                . '377c4ef9ffee2748fff049fa00a6397cffff01262c7c00400000224b7c004ead'
                . sprintf('%04x', -$vector & 0xFFFF)
                . '0c800000002a661e0c86000000016616bdcc66120c6cffff0126660a'
                . '0c6dffff012666024e7570ff4e75bdfc004000006610b7c0660cb7c96608'
                . '2c4c5286508f4e734afcbdcb66deb9ef000466d80c6cff00012666d0702a4e75',
            ) . str_repeat("\0", 374);
            $guest = $machine->startHunk(self::codeHunk($code), 'guest module close or expunge with a repaired ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testCloseLibraryAndAbortIOExposeTheSavedExecBaseOnTheGuestStack(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both callbacks see the saved ExecBase before the caller's return.
            // The abort callback edits that slot and the caller receives the new A6.
            $code = pack(
                'H*',
                '2c780004264e49fa00c845fa00e6254c0014397c00240010397c4ef9fff4397c4ef9ffdc'
                . '41fa004c2948fff641fa005e2948ffde224c4bfa00064eaefe620c80000000116628bdcb'
                . '66240c2e00ff0127661c224a4bfa00064eaefe200c800000002a660abdfc123456786602'
                . '4e7570ff4e75b7ef000466f6bbef000866f0bdcc66ec4a2b012766e670114e75b7ef0004'
                . '66dcbbef000866d6bdcc66d2b3ca66ce2f7c123456780004702a4e75',
            ) . str_repeat("\0", 118);
            $guest = $machine->startHunk(self::codeHunk($code), 'linked vector saved ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCloseDeviceRecoversTheDriverReadUnderTheCallersForbid(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs A1 after the driver read faults under
            // Forbid. The driver edits the saved A6 and keeps IO_DEVICE.
            $code = pack(
                'H*',
                '2a7800044dfa011249fa024e41fa007421c8000847fa00ac45fa00da41fa'
                . '0086357c4ef9fff42548fff6274a00143d7cffff0126397cff000126227c'
                . '004000007c004eadfe3e0c800000002a6630bdcc662c0c86000000016624'
                . 'b5eb0014661e41fa00b60c68ff00012666120c6cffff0126660a0c6dffff'
                . '012666024e7570ff4e7541fa0094bdc866180c6eff00012666100c6dffff'
                . '01266608224b5286508f4e734afcbdca66d6b3cb66d2bdc066ce41fa0066'
                . 'b1ef000466c42f4c0004702a4e75',
            ) . str_repeat("\0", 726);
            $guest = $machine->startHunk(self::codeHunk($code), 'CloseDevice recover driver read');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDeviceRunsQuickIOAndRepliesToAnAbortedRequest(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The driver provides all six device vectors. Quick I/O completes inline, and an
            // asynchronous request stays pending until the abort vector replies to its message.
            $program = pack(
                'H*',
                '000003f30000000000000001000000000000000000000072000003e9'
                . '000000722c78000441fa018693c995ca70244eaeffac4a8067000112'
                . '2a4041fa018c2b48000a1b7c00030008224d4eaefe504eaefd664a80'
                . '670000f22840204c70304eaefd724a80670000e226400c6b00300012'
                . '660000d6224b4eaefe2cb08b660000ca224b41fa01534eaefe440c80'
                . 'ffffffff660000b64aab0014660000ae224b41fa0128700372174eae'
                . 'fe444a806600009abbeb0014660000920cab00000015001866000086'
                . '224b4eaefe380c80fffffffd6676224b4eaefe32224b4eaefe2c4a80'
                . '6666224b4eaefe200c80000000116658224b4eaefe2cb08b664eb7ec'
                . '00146648224b4eaefe260c80fffffffe663a204c4eaefe8c4a806630'
                . '224b4eaefe3ebbeb001466244aab0018661e204b4eaefd6c204c4eae'
                . 'fd60224d4eaefe4a0c800000001f660470004e7570ff4e750c800000'
                . '000366120c8100000017660a237c0000001500184e75137c00fc001f'
                . '4e7542a900184e7508290000001e6708137c00fd001f4e75137c0005'
                . '00084e75137c00fe001f2c7800044eaefe8670114e75224e2c780004'
                . '4eaeff04701f4e750000012c0000014e0000017e0000012800000154'
                . '0000016cffffffff666978747572652e64657669636500616273656e'
                . '742e64657669636500000000000003f700060000018c019001940198'
                . '019c01a000000000000003f2',
            );
            $guest = $machine->startHunk($program, 'guest device');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAbortIOResumesTheDriverReadAndRestoresLiveA6(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs A1. The abort vector edits saved A6 and
            // returns its own D0 and flags without changing IO_FLAGS.
            $code = pack(
                'H*',
                '2c7800042a4e41fa006821c8000847fa009845fa00d841fa0076357c4ef9'
                . 'ffdc2548ffde274a0014177c0040001e49fa00e0227c00400000203c1234'
                . '56787c004eadfe2064260c800000002a661e0c86000000016616bdcc6612'
                . '0c2b0040001e660a0c6dffff012666024e7570ff4e75bdcd66180c801234'
                . '567866100c6dffff01266608224b5286508f4e734afcbdca66dab3cb66d6'
                . 'bbef000466d02f4c0004702a003c00014e75',
            ) . str_repeat("\0", 108);
            $guest = $machine->startHunk(self::codeHunk($code), 'AbortIO recover driver read');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSendIOResumesTheFlagsClearAndRestoresLiveA6(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs A1 before SendIO clears the flags.
            // BeginIO checks the cleared byte and redirects the saved A6.
            $code = pack(
                'H*',
                '2c7800042a4e41fa006c21c8000847fa00a245fa00dc41fa007a357c4ef9'
                . 'ffe22548ffe4274a0014377c00200012177c0041001e49fa00de227c0040'
                . '0000203c123456787c004eadfe3264240c800000002a661c0c8600000001'
                . '6614bdcc66104a2b001e660a0c6dffff012666024e7570ff4e75bdcd6618'
                . '0c801234567866100c6dffff01266608224b5286508f4e734afcbdca66da'
                . 'b3cb66d6bbef000466d04a29001e66ca2f4c0004702a003c00014e75',
            ) . str_repeat("\0", 102);
            $guest = $machine->startHunk(self::codeHunk($code), 'SendIO recover flags clear');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDoIOResumesTheQuickFlagWriteAndWaitsForTheRestoredRequest(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // After a fault on the quick flag write, BeginIO sees the
            // repaired A1 and replaces the original request on the stack.
            $code = pack(
                'H*',
                '2c7800042a4e41fa006e21c8000847fa00c445fa00fe41fa0074357c4ef9'
                . 'ffe22548ffe4274a0014377c00200012177c0040001e49fa007e197c0001'
                . '001e197c00f9001f227c00400000203c123456787c004eadfe380c80ffff'
                . 'fff966140c8600000001660cb3cc6608bdcd6604702a4e7570ff4e75bdcd'
                . '66100c80123456786608224b5286508f4e734afcbdca66e2b3cb66debbef'
                . '000466d80caf00400000000866ce0c290001001e66c62f4c000870134e75',
            ) . str_repeat("\0", 130);
            $guest = $machine->startHunk(self::codeHunk($code), 'DoIO recover quick flag and restore request');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSendDoAndAbortIOUseTheDeviceCallRegistersAndFlags(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // BeginIO and AbortIO check the device base, IORequest and flags
            // on entry. The caller checks A6 and the result on return.
            $code = pack(
                'H*',
                '2c78000449fa011c4bfa013a47fa00ee397c00240010397c4ef9ffe241'
                . 'fa00782948ffe4397c4ef9ffdc41fa00962948ffde2b4c00141b7c00ff'
                . '001e224d44fc001b4eaefe32bdf8000466461b7c0040001e224d44fc00'
                . '1b4eaefe200c8000000017662ebdf800046628224d44fc001b4eaefe38'
                . '0c80fffffffa6616bdf8000466100c130002660a4a2b00016604702a4e'
                . '7570ff4e75613e4a1366084a29001e671060080c290001001e6706177c'
                . '000100015213137c00070008137c00fa001f4e7561120c290040001e67'
                . '06177c0001000170174e7548e700022c7800044eaefdf02c5f0c800000'
                . '00106608bdcc6604b3cd6706177c000100014e75',
            ) . str_repeat("\0", 104);
            $guest = $machine->startHunk(self::codeHunk($code), 'device I/O call registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestOpenDeviceUsesLiveLookupAndRecoversTheDriverPointerWrite(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FindName at the alternate ExecBase supplies the driver and
            // a faulting A2. The handler repairs A2 at the pointer store,
            // and the driver reports an error through that request.
            $code = pack(
                'H*',
                '2a7800044dfa02d449fa043647fa014e45fa019041fa00ac3d7c4ef9fe'
                . 'ec2d48feee41fa00ee357c4ef9fffa2548fffc41fa00bc21c800083d7c'
                . 'ffff0126397cff00012641fa010c224b700472067c004eadfe440c80ff'
                . 'fffff966000062bdcc6600005c0c86000000016600005241fa0132b5c8'
                . '6600004841fa01024aa800146600003c0c2800f9001f660000320c2b00'
                . 'ff001f660000280c6cffff01266600001e41fa02360c68ff0001266600'
                . '00100c6dffff012666000006702a4e7570ff4e7543ee015eb3c8660000'
                . '860c6eff0001266600007c0c6dffff01266600007241fa00c02008247c'
                . '004000004e75b5fc004000006600005ab1c06600005443fa00a2b3c866'
                . '00004a45fa00725286508f4e73b5c96600003abdea0014660000324aaa'
                . '00186600002a4a2a001f660000220c8000000004660000180c81000000'
                . '066600000e2f4c0004137c00f9001f4e754afc6d792e646576696365',
            ) . str_repeat("\0", 1061);
            $guest = $machine->startHunk(self::codeHunk($code), 'OpenDevice live lookup and repaired publication');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testOpenDeviceRestoresGuestStackEditsBeforeOpeningTheDriver(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FindName edits the saved unit, flags and caller A2. The driver
            // receives the edited arguments while A2 still addresses the request.
            $code = pack(
                'H*',
                '2c780004264e49fa01344bfa003c397c00060010397c4ef9fffa41fa00b82948fffc41fa'
                . '00482d48feee247c1020304043fa012c237cffffffff001841fa00ec700372044eaefe44'
                . '4a80661cb5fc1020304166140c2c002a0020660c0c2e00ff01276604702a4e7570ff4e75'
                . 'bbef0014665e0caf00000003000866540caf00000004000c664a0caf1020304000106640'
                . '41fa0098b1ef00046636b3c8663241fa00beb5c8662a0c2a00ff001f66224a2b0127661c'
                . '2f7c0000000500082f7c00000006000c2f7c102030410010200c4e7570004e75bdcc664a'
                . 'b3ca6646b7ef000466400caf1020304100086636bbef000c66300c800000000566280c81'
                . '000000066620b9ea0014661a4aaa001866144a2a001f660e4a2b01276608197c002a0020'
                . '4e75157c00ff001f4e75746573742e64657669636500',
            ) . str_repeat("\0", 88);
            $guest = $machine->startHunk(self::codeHunk($code), 'OpenDevice lookup stack');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testOpenDeviceUsesTheLiveRequestAfterFindNameAndDriverOpen(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FindName redirects A2 to the request the driver opens. The
            // driver then redirects A2 again to the request reporting failure.
            $code = pack(
                'H*',
                '2c78000441fa00ca317c00060010317c4ef9fffa43fa00962149fffc'
                . '41fa00842d48feee47fa00ce49fa00ea4bfa0106277c112233440014'
                . '297c5060708000182b7c5566778800141b7c00f9001f247c10203040'
                . '41fa0062224b700372044eaefe440c80fffffff96634b5fc10203040'
                . '662c0cab11223344001466220c2b00ff001f661a41fa004ab1ec0014'
                . '66104aac0018660a4aad00146604702a4e7570ff4e75244c41fa002a'
                . '20084e75b3cc6606b5cc6602244d4e75',
            ) . "fixture.device\0\0" . str_repeat("\0", 140);
            $guest = $machine->startHunk(self::codeHunk($code), 'OpenDevice live request');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testOpenDeviceCarriesLiveRegistersAcrossLookupAndOpen(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // FindName supplies D7 to the driver, which returns D6.
            // OpenDevice restores the caller's A2 after the driver returns.
            $code = pack(
                'H*',
                '2c78000441fa0090317c00060010317c4ef9fffa43fa00522149fffc41fa00402d48feee'
                . '41fa005a43fa0090247c10203040700072007e037c044eaefe444a80663a0c870000002a'
                . '66320c860000002b662ab5fc102030406622702a4e757e2a41fa003420084e750c870000'
                . '002a66047c2b4e75137c00f9001f4e7570ff4e75666978747572652e6465766963650000',
            ) . str_repeat("\0", 74);
            $guest = $machine->startHunk(self::codeHunk($code), 'OpenDevice live lookup and driver registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testOpenDevicePreservesAnErrorFromThePatchedNameLookup(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FindName sees the protected IORequest and supplies its own signed error.
            $code = pack(
                'H*',
                '2c780004224e307cfeec45fa004e200a4eaefe5c47fa006e277c13572468'
                . '0018277cffffffff001441fa004c224b4eaefe440c80ffffffef661c4aab'
                . '001466160cab135724680018660c0c2b00ef001f660470004e7570ff4e75'
                . 'b5cb66144a2e0127660e0c2a00ff001f6606157c00ef001f70004e756162'
                . '73656e742e64657669636500',
            ) . str_repeat("\0", 32);
            $guest = $machine->startHunk(self::codeHunk($code), 'patched OpenDevice lookup');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0], 'timer alias')]
    #[TestWith([1], 'input alias')]
    #[TestWith([2], 'explicit name')]
    public function testOpenDeviceExposesTheNameLookupRegisters(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched FindName checks the lookup arguments and supplies a
            // custom error. OpenDevice restores the name when no device opens.
            $code = pack(
                'H*',
                '2c78000441fa00662d48feee49fa00da41fa00c07c001c3a00f00c0600'
                . '02670220462a4845fa00bc224c203c11223344223c5566778844fc000b'
                . '4eaefe440c80ffffffef66220c8155667788661a41fa0092b5c8661241'
                . 'fa008cb3d0660a4aac00146604702a4e7570ff4e7548e780104eaefdf0'
                . '0c4000104e71265f664e200d5380b7c066460c8155667788663eb5cc66'
                . '3a47ee015eb1cb66324a06670c0c0600016710b3cd662460120c917469'
                . '6d65661a60080c91696e7075661041fa00262089157c00ef001f224c72'
                . 'ff7000265f4e756d697373696e672e646576696365',
            ) . str_repeat("\0", 40) . chr($mode) . "\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'OpenDevice lookup registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testOpenedDeviceRetainsUnpublishedDriverCodeUntilClose(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Open, Close and Expunge check the registers and task-disable byte.
            // Expunge unlinks the device and leaves its code for the open request.
            $driver = pack(
                'H*',
                '2c78000441fa009893c995ca70224eaeffac4a806718224041fa00942348'
                . '000a137c000300084eaefe5070004e7570ff4e750c800000000366260c81'
                . '00000011661eb5c9661a4aa900186614207800044a280127660a237c1357'
                . '246800184e75137c00fc001f4e75bdc06626207800044a280127661c702a'
                . '4e75bdc06614224e2c7800044a2e012766084eaeff0470154e7570ff4e75'
                . '137c00f9001f4e75ffffff94ffcaffdcfff4fff8fff4ffff70696e6e6564'
                . '2e64657669636500',
            );
            $publisher = $machine->startHunk(self::codeHunk($driver), 'device publisher');
            $exec->run();
            self::assertSame(0, $machine->exitCode($publisher));

            // After unlinking, the driver code must remain allocated and callable.
            // The identical AllocAbs succeeds once the request closes the device.
            $client = pack(
                'H*',
                '2c78000441fa00b047fa00ba224b237cffffffff001845fa009c70037211'
                . '4eaefe444a80667841fa008cb5c866720cab13572468001866680c2e00ff'
                . '01276660286b00142a6cffe4224c70ff4eaefe4a0c8000000015664c224d'
                . '70024eaeff344a806644224b4eaefe380c80fffffff96636224b70ff4eae'
                . 'fe3e0c800000002a662ab9eb001466240c2e00ff0127661c224d70024eae'
                . 'ff344a80671470004e7570f04e7570ef4e7570ee4e7570ed4e7570ec4e75'
                . '000070696e6e65642e646576696365000000000000000000000000000000'
                . '000000000020000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($client), 'open device client');
            $exec->run();
            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testDoIOReloadsTheRequestFromTheGuestStackAfterBeginIO(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // BeginIO checks the saved A1 below its return PC and saved A6.
            // It replaces A1 there with a second request whose quick result is 42.
            $code = pack(
                'H*',
                '2c78000441fa005e317c00200010317c4ef9ffe245fa0020214affe443fa'
                . '006a2348001447fa00824eaefe38b3cb66024e7570ff4e75b3ef00086604'
                . '2f4b00084e754e71',
            ) . str_repeat("\0", 68)
                . str_repeat("\0", 18) . pack('n', 32) . str_repeat("\0", 11) . "\x07"
                . str_repeat("\0", 30) . "\x01\x2A";
            $guest = $machine->startHunk(self::codeHunk($code), 'DoIO saved request');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDoIOSleepsUntilANativeWorkerRepliesToTheDriverRequest(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $port = new MsgPort('php.io', action: PortAction::Ignore);
            $exec->ports->addPort($port);
            $program = pack(
                'H*',
                '000003f30000000000000001000000000000000000000032000003e9'
                . '000000322c78000441fa009293c995ca70244eaeffac4a80675a2a40'
                . '41fa009a2b48000a224d4eaefe504eaefd662840204c70304eaefd72'
                . '4a8067382640224b41fa0076700072004eaefe444a806624224b4eae'
                . 'fe380c80fffffff96616204b4eaefd6c204c4eaefd60224d4eaeff04'
                . '70004e7570ff4e7570004e7524494229001e2c78000443fa003c4eae'
                . 'fe7a4a8067e22040224a4eaefe924e75000000740000007400000074'
                . '000000740000007800000074ffffffff776169742e64657669636500'
                . '7068702e696f0000000003f7000600000098009c00a000a400a800ac'
                . '00000000000003f2',
            );
            $guest = $machine->startHunk($program, 'guest waiting on I/O', priority: 5);
            $worker = $exec->addTask(new Task('driver worker'), static function () use ($exec, $port): void {
                $request = $exec->ports->getMsg($port);
                self::assertInstanceOf(GuestMessage::class, $request);
                self::assertSame("\0", $request->payload[10]); // IOF_QUICK was cleared by the driver.
                $exec->wait(1 << 20);
                $payload = $request->payload;
                $payload[11] = "\xF9"; // io_Error = -7
                $request->payload = $payload;
                $exec->ports->replyMsg($request);
            });

            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertSame(TaskState::Waiting, $worker->state);

            $exec->signal($worker, 1 << 20);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'SendIO and WaitIO')]
    #[TestWith([true], 'DoIO')]
    public function testPendingDeviceIOUsesThePatchedWaitVectorWithInterruptsDisabled(bool $doIO): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $port = new MsgPort('native.io', action: PortAction::Ignore);
            $exec->ports->addPort($port);
            // The patch checks the reply port in A0, the request in A2, the signal and IDNestCnt.
            // The caller checks that completion unlinks the reply and restores nesting.
            $code = pack(
                'H*',
                '2c780004224e307cfec245fa0088200a4eaefe5c45fa00bc24804bfa00e4'
                . '3b7c001e00103b7c4ef9ffe241fa008a2b48ffe44eaefd664a8067562640'
                . '204b70204eaefd724a8067482840294d0014224c'
                . ($doIO ? '4e714e714eaefe38' : '4eaefe324eaefe26')
                . '0c80fffffff96630b3cc662c0c2e00ff0126662441fa00680c100001661a41eb'
                . '0018b1eb00146610204c4eaefd6c204b4eaefd6070004e7570ff4e750c80'
                . '8000000066144a2e0126660eb1cb660ab5cc660641fa002a52102f3a0020'
                . '4e7524494229001e2c78000443fa00164eaefe7a2040224a4eaefe924e75'
                . '0000000000006e61746976652e696f00',
            ) . str_repeat("\0", 64);
            $guest = $machine->startHunk(self::codeHunk($code), 'patched WaitIO');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            $request = $exec->ports->getMsg($port);
            self::assertInstanceOf(GuestMessage::class, $request);
            $payload = $request->payload;
            $payload[11] = "\xF9";
            $request->payload = $payload;
            $exec->ports->replyMsg($request);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'queued reply and a repeated wait with stale links')]
    #[TestWith([true], 'quick request')]
    public function testWaitIOUsesGuestReplyLinksAndPreservesQuickIO(bool $quick): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Link the reply between two nodes without calling ReplyMsg. A
            // second WaitIO follows its stale links and bypasses a new node.
            $code = pack(
                'H*',
                '2c78000449fa00f24bfa011047ec001441eb00042688274b0008197c'
                . '000b000f2b4c000e1b7c000700081b7c00f9001f1b7a00c4001e204b'
                . '43fa01004eaeff0a204b224d4eaeff0a204b43fa00fc4eaeff0a307c'
                . '1234347c5678224d223c123456784eaefe260c80fffffff966000084'
                . 'b3cd667eb4fc56786678103a007a664eb1d5666e0c811234560b6666'
                . '45fa00ac43fa00b6b3d2665ab5e900046654204b43fa00b44eaeff16'
                . '224d4eaefe260c80fffffff9663c41fa009e45fa007e43fa0088b3d2'
                . '662cb5e9000466266020b0fc1234661e0c8112345678661645fa005c'
                . '43fa0066bbd2660abbe900046604702a4e7570ff4e75',
            ) . chr((int) $quick) . str_repeat("\0", 109);
            $guest = $machine->startHunk(self::codeHunk($code), 'WaitIO on a directly linked reply');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testWaitIOEnablesInterruptsBeforeRestoringA2AndReadingTheError(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Deliver an IRQ after unlinking a reply. The handler checks the
            // unlink cursors, then edits the saved A2 and the request's error.
            $code = pack(
                'H*',
                '2c78000447fa00b649fa00d2294b0014294b001c41ec0018268841ec'
                . '001427480004274c000e177c00070008177c00f9001f41fa004a21c8'
                . '006833fc400000dff09a33fc800800dff09a33fc800800dff09c247c'
                . '10203040224b4eaefe260c800000002a6614b5fc50607080660c41ec'
                . '0018b1ec001466024e7570ff4e754bec0018b1cd662c4bec0014b3cd'
                . '66244e6843faffccb3e8000466180c90102030406610b5cb660c20bc'
                . '50607080177c002a001f33fc000800dff09c4e73',
            ) . str_repeat("\0", 66);
            $guest = $machine->startHunk(self::codeHunk($code), 'WaitIO interrupt before completion');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testWaitIORestoresTheInterruptFlagsAndExposesTheRetryRegisters(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first Wait leaves new values in A1 and CCR. The retry sees A1
            // unchanged and the flags from comparing the pending message type.
            $code = pack(
                'H*',
                '2c78000449fa00de4bfa00fc45ec001441ea0004248842aa0004254a00'
                . '08197c0002000e197c000b000f2b4c000e1b7c000500081b7c00f9001f'
                . '204a224d4eaeff0a41fa004e2d48fec447fa0096224d44fc00004eaefe'
                . '2624404eaefdf00c4000184e716628b4fcfff96622b3cd661e45ec0018'
                . 'b1ca6616b5ec001466100c130002660a4a2b00016604702a4e7570ff4e'
                . '7548e780004eaefdf04a1366220c4000194e716606b3cd66026006177c'
                . '00010001521343fa002c201f44fc00044e750c4000094e716604b3cb67'
                . '06177c0001000152131b7c00070008201f44fc001f4e75',
            ) . str_repeat("\0", 68);
            $guest = $machine->startHunk(self::codeHunk($code), 'WaitIO retry registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitIOUsesTheCallersWaitVectorAcrossASpuriousWake(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The alternate Wait vector checks nesting and the saved A2.
            // It returns a different mask for the retry and posts the reply.
            $code = pack(
                'H*',
                '2a7800044dfa028241fa00963d7c4ef9fec22d48fec43d7cffff012649fa'
                . '00ea47fa010841ec00182948001441ec00142948001c197c0002000e197c'
                . '0003000f274c000e177c00050008247c102030407c00224b4eadfe260c80'
                . 'fffffff7663c0c86000000026634b3cb6630b5fc10203040662843ec0018'
                . 'b3ec0014661e41ec0014b1ec001c66140c6effff0126660c0c6dffff0126'
                . '6604702a4e7570ff4e75676441fa01e4bdc8665cb5cb66580caf10203040'
                . '0004664e0c6e00ff012666460c6dffff0126663e4a86660e0c8000000008'
                . '66327c0170404e750c800000004066247c0241ec0018268841ec00142748'
                . '0004208b294b001c177c00070008177c00f7001f4e754afc',
            ) . str_repeat("\0", 704);
            $guest = $machine->startHunk(self::codeHunk($code), 'WaitIO alternate Wait vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitIOResumesTheQuickRequestErrorRead(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Only the quick flag fits at the end of RAM. The fault
            // handler repairs A1 before WaitIO rereads the signed error.
            $code = pack(
                'H*',
                '2c78000441fa004621c8000847fa0050177c00f7001f13fc0001001fffff'
                . '227c001fffe1203c123456787c004eaefe260c80fffffff76610b3cb660c'
                . '0c86000000016604702a4e7570ff4e750c80123456786608224b5286508f4e734afc',
            ) . str_repeat("\0", 32);
            $guest = $machine->startHunk(self::codeHunk($code), 'WaitIO recover quick request error');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestWaitIOResumesTheSecondUnlinkWriteUnderDisable(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first link write is visible when the handler repairs the
            // successor. The caller receives the original request's error.
            $code = pack(
                'H*',
                '2c78000441fa006c21c8000847fa00ac49fa008645ec0014248b254b0008'
                . '274a000426bc00400000274c000e177c00070008177c00f7001f7c00224b'
                . '4eaefe260c80fffffff766260c8600000001661eb3cb661a0c6effff0126'
                . '661241ea0004b1d2660ab5ea00086604702a4e7570ff4e754a2e0126661e'
                . '0cac0040000000146614b7ec001c660e41ec0018294800145286508f4e734afc',
            ) . str_repeat("\0", 66);
            $guest = $machine->startHunk(self::codeHunk($code), 'WaitIO recover final reply link');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testWaitIORestoresSavedA2AndChecksTheRequestReturnedByWait(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched Wait redirects the live A2 to the second reply and
            // edits the saved A2. The caller checks both, D6 and the remaining node.
            $code = pack(
                'H*',
                '2c78000449fa008a41ec00182948001441ec00142948001c4bfa00982b4c000e47fa00b0'
                . '274c000e224d4eaeff0a41ec0014224b4eaeff0a41fa00342d48fec4247c10203040224d'
                . '7c044eaefe260c860000005d6614b3cb6610b5fc506070806608bbec001c66024e7570ff'
                . '4e751b7c00070008b5cd66160caf102030400004660c2f7c506070800004244b7c5d4e75',
            ) . str_repeat("\0", 14) . "\x02\x0B" . str_repeat("\0", 18)
                . str_repeat("\0", 8) . "\x05" . str_repeat("\0", 22) . "\x07"
                . str_repeat("\0", 8) . "\x07" . str_repeat("\0", 22) . "\x2A";
            $guest = $machine->startHunk(self::codeHunk($code), 'WaitIO saved A2');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testPendingWaitIODoesNotNeedToRegisterARawReplyPort(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Start with a raw reply port containing an unrelated node. The
            // patched Wait links the completed request using the guest list.
            $code = pack(
                'H*',
                '2c78000449fa008c4bfa00aa47ec001441eb00042688274b0008197c'
                . '000b000f2b4c000e1b7c000500081b7c00f9001f204b43fa00a04eae'
                . 'ff0a41fa002a2d48fec4224d4eaefe260c80fffffff9661241fa0082'
                . 'b1d3660ab1eb00086604702a4e7570ff4e75b5cd661cb1cc66180c80'
                . '000008006610224d204b4eaeff0a1b7c000700084e751b7c00070008'
                . '422d001f4e75',
            ) . str_repeat("\0", 80);
            $guest = $machine->startHunk(self::codeHunk($code), 'WaitIO with a raw nonempty reply port');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testOtherGuestCanReplyWhileWaitIOUsesAPopulatedPrivatePort(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The driver publishes its request in guest RAM, then waits for
            // permission to reply. Its reply must wake the port's owner.
            $senderCode = pack('H*', '2c7800044bfa001821cd0600701048404eaefec2224d4eaefe8670004e75')
                . str_repeat("\0", 8) . chr(5) . str_repeat("\0", 9) . pack('n', 32) . str_repeat("\0", 11) . chr(0xF9);
            $sender = $machine->startHunk(self::codeHunk($senderCode), 'guest I/O driver');
            $exec->run();
            self::assertSame(TaskState::Waiting, $sender->state);

            $receiverCode = pack(
                'H*',
                '2c7800044bfa005849ed001441ec00042888294c000870ff4eaefeb6'
                . '4a006b3a1b40000f2b6e01140010204c43fa00524eaeff0a22780600'
                . '234d000e4eaefe260c80fffffff9661247fa0036b7d4660ab7ec0008'
                . '6604702a4e7570ff4e75',
            ) . str_repeat("\0", 54);
            $receiver = $machine->startHunk(self::codeHunk($receiverCode), 'private I/O reply port owner', priority: 5);
            $exec->run();
            self::assertSame(TaskState::Waiting, $receiver->state);

            $exec->signal($sender, 1 << 20);
            $exec->run();

            self::assertSame(42, $machine->exitCode($receiver));
            self::assertSame(0, $machine->exitCode($sender));
        } finally {
            $exec->shutdown();
        }
    }

    public function testQuickWaitIODoesNotDequeueAnAlreadyPostedReply(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Post a reply through Exec with IOF_QUICK set. WaitIO reads the
            // result directly, leaving GetMsg to receive the queued reply.
            $code = pack(
                'H*',
                '2c7800044eaefd664a80674428404bfa00442b4c000e3b7c00200012'
                . '1b7c0001001e1b7c00f9001f224d4eaefe86224d4eaefe260c80ffff'
                . 'fff96614204c4eaefe8cbbc0660a204c4eaefd60702a4e7570ff4e75',
            ) . str_repeat("\0", 32);
            $guest = $machine->startHunk(self::codeHunk($code), 'quick WaitIO leaves the reply queued');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([5, 0, 0x14], 'pending')]
    #[TestWith([5, 1, 0x10], 'quick')]
    #[TestWith([7, 0, 0x10], 'replied')]
    public function testCheckIOReportsCompletionInD0AndConditionCodes(int $nodeType, int $flags, int $expectedCcr): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack(
                'H*',
                '2c78000443fa0048137a00400008137a003b001e44fc001b4eaefe2c'
                . '24404eaefdf0b03a0028661e103a002208000002660a41fa001ab5c8'
                . '660c6006b4fc00006604702a4e7570ff4e75',
            ) . pack('C*', $nodeType, $flags, $expectedCcr) . str_repeat("\0", 33);
            $guest = $machine->startHunk(self::codeHunk($code), 'CheckIO return flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCheckIOResumesTheQuickFlagRead(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // D0 is still the caller's value when the quick flag read faults.
            $code = pack(
                'H*',
                '2c78000441fa003a21c8000847fa0044177c0001001e227c00400000203c'
                . '765432107c004eaefe2cb7c06610b7c9660c0c86000000016604702a4e75'
                . '70ff4e750c80765432106608224b5286508f4e734afc',
            ) . str_repeat("\0", 32);
            $guest = $machine->startHunk(self::codeHunk($code), 'CheckIO recover quick flag');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testResidentTagsDriveDirectAndAutomaticInitialisationAndTaggedOpen(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Chain resident tables, initialise the direct tag with a segment list, then start
            // only the newer autoinit module. TaggedOpenLibrary initialises it again after expunge.
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000005200000012'
                . '000003e9000000522c78000449f90000000041f900000004200808c0'
                . '001f28802d4c012c43fa010c4eaeffa049f900000010b08c6600008a'
                . '224c72634eaeff9a0c80000000646678700172044eaeffb80c390001'
                . '0000004466660c39000100000045665c70074eaefcd64a8067522a40'
                . '0c6d000900146648224d4eaefe62224d4eaefe6e70074eaefcd64a80'
                . '67320c39000200000045662822404eaefe62707f4eaefcd64a806618'
                . '70ff4eaefcd64a80670e20404a10670842ae012c70004e7570ff4e75'
                . '4a8066f8523900000044200852804e7520400c280009000866e20c68'
                . '0009001466da2268000a0c11007566d05239000000454e75200e4e75'
                . '70004e75224e2c7800044eaeff0470004e75000000f0000000f40000'
                . '00f8000000b8ffffffff000000240000010600000000000000cc6669'
                . '78747572652e7374617274007574696c6974792e6c69627261727900'
                . '000003f7000600000106010a010e0112011e0126000800010006000c'
                . '0026004c0056008a00c200ea00000000000003f2000003ea00000012'
                . '00000000000000100000002a000000004afc00000010000000000103'
                . '00050000012a00000000000000bc4afc0000002a0000000081090900'
                . '00000138000000000000011a00000000000003f700040000001e0026'
                . '0038004000040001000400080012002c00000000000003f2',
            );
            $guest = $machine->startHunk($program, 'guest residents');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAutoInitResidentUsesThePatchedAddVectorAndReturnsTheLibraryBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The initializer writes 17. The AddLibrary hook replaces it with 42,
            // clobbers D0 and tail-chains to the stock vector.
            $code = pack(
                'H*',
                '2c78000447fa007041fa00862748001643fa008e2149000443fa003a2149'
                . '000c41fa00822748000e286efe7641fa00322d48fe76224b72004eaeff9a'
                . '4a80671022400c29000900086606202900224e7570ff4e752040217c0000'
                . '001100224e750ca90000001100226608237c0000002a002270004ed44afc'
                . '000000000000000080280900000000000000000000000000000000300000'
                . '00000000000000000000ffffffff636865636b73756d2e6c69627261727900',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'patched auto-init publication');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testStackSwapReturnsOnTheNewStackAndCanSwapBack(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $binary = pack(
                'H*',
                '000003f30000000000000003000000000000000200000011000000030000'
                . '0020000003e9000000112c780004280f45f90000000047f90000000049f9'
                . '00000080248b254c0004254c0008204a4eaefd24bfcc670470014e75204a'
                . '4eaefd24bfc4660470004e7570024e754e71000003f70001000100080002'
                . '0002000e00140000000003f2000003ea0000000300000000000000000000'
                . '0000000003f2000003eb00000020000003f2',
            );
            $guest = $machine->startHunk($binary, 'swap stacks');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testStackSwapPublishesTheNewStackBeforeAnInterruptCanRun(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The raw interrupt sees the migrated return slot and the task's saved stack pointer.
            // A second swap under Disable checks nesting and the cookie on the outgoing stack.
            $code = pack(
                'H*',
                '2c780004246e0114286a003a47fa012a4bfa01a641fa0116208b214d0004214d000826bc'
                . '1122334428bc0102030443fa00b821c9006433fc400000dff09a33fc800400dff09c223c'
                . '123456782a0f4eaefd246a0000906500008c690000887c00dd860c8600000001667a4dfa'
                . 'ffe6b08e66722c780004bbcf666a4dedfffcb3ce66622c780004baa800086658b9d06654'
                . 'b7ea003a664ebbea003e6648bbea003666420c94bad1bad3663a0c9311223344663243fa'
                . '00764a11672a4eaeff884eaefd246620ba8f661cb9ea003a6616bfea003666100c93bad1'
                . 'bad366084eaeff82702a4e7570ff4e752f0c4e6cb3cc662eb094662a588cbbcc6624bbea'
                . '0036661e0c81123456786616382f00040244001f0c440018660849fa001218bc0001285f'
                . '33fc000400dff09c4e73',
            ) . str_repeat("\0", 142);
            $guest = $machine->startHunk(self::codeHunk($code), 'StackSwap interrupt boundary');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testStackSwapResumesTheDescriptorReadWhileInterruptsAreDisabled(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler checks the live task, upper bound and interrupt
            // nesting before redirecting the first descriptor read.
            $code = pack(
                'H*',
                '2c780004246e011441fa006621c8000847fa007449fa007c4bfa00f8'
                . '268c274d0004274d0008262a003e240f7e00207c004000004eaefd24'
                . '0c8700000001661cbbcf6618b9ea003a6612bbea003e660c28530c94bad1'
                . 'bad366027e2a204b4eaefd24200fb082660420074e7570ff4e75b5c9'
                . '660c4a2e01266606b08366025287204b508f4e73',
            ) . str_repeat("\0", 140);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover a StackSwap descriptor read');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSupervisorCallbackCanRelocateVbrAndRestoreTheUserStack(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // Install a privilege wrapper in the relocated table before calling
            // Supervisor again. Verify both the wrapper and the live VBR value.
            $code = pack(
                'H*',
                '2c780004284f45fa00522678002041fa0046254800204bfa002c4eaeffe2b9cf661e4bfa00267e004eae'
                . 'ffe2b9cf66100c87000000016608b08a6604702a4e7570ff4e754e7ba8014e734e7a080172004e7b1801'
                . '4e7352874ed3',
            ) . str_repeat("\0", 36);
            $guest = $machine->startHunk(self::codeHunk($code), 'relocate VBR');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSupervisorStateTransitionsPreserveTheUserStackAndMaskedStatus(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack(
                'H*',
                '2c780004280f4eaeff6a4a8067342a004eaeff6a4a80662a20054eae'
                . 'ff64bfc46620203c00000300223c000007004eaeff70700072004eaeff70'
                . '0280000027004e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'switch status');

            $exec->run();

            self::assertSame(0x0300, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $patchMode */
    #[TestWith([0], 'stock Supervisor')]
    #[TestWith([1], 'tail call to original Supervisor')]
    #[TestWith([2], 'wrapper around original Supervisor')]
    public function testStatusVectorsUseSupervisorAndExposeTheV40Registers(int $patchMode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Check SetSR's previous status and mask, then enter and leave
            // supervisor mode. The patches record both the call and its return.
            $code = pack(
                'H*',
                '2c780004264f2a7c112233447c001c3a015c671a41fa014620aeffe4'
                . '41fa010a0c060002660441fa01082d48ffe4203c00000404223cbeef'
                . '071f44fc00114eaeff7024404eaefdf00c8000000404660000d4b4fc'
                . '0011660000ccb0fc0011660000c40c81beeff8e0660000babbfc1122'
                . '3344660000b0b7cf660000aa4eaeff6a24404eaefdf04a006600009a'
                . '2a0a67000094b7cf6600008eb1cd6600008844fc00134eaeff6a2440'
                . '4eaefdf00c800000241366000070b4fc000066000068200544fc0019'
                . '4eaeff644eaefdf00c8000000419665043fafff2b1c96648b7cf6644'
                . '700072004eaeff70024027000c40040066324a06672a203a00680c80'
                . '000000046622bbfa0064661c203a005a0c06000267064a80660e6008'
                . '0c80000000046604702a4e7570ff4e75611c287a00304ed46114287a'
                . '00284e9449fa002a2454528a48d404004e7549fa00182454528a48d4'
                . '040049fa001448d401004e75',
            ) . str_repeat("\0", 16) . chr($patchMode);
            $guest = $machine->startHunk(self::codeHunk($code), 'status calls through Supervisor');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'baseline')]
    #[TestWith([true], '68010-compatible')]
    public function testGuestUserStateRetriesTheReturnAddressReadOnTheSupervisorStack(bool $quickInterrupts): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: $quickInterrupts);
            // The bad stack admits an exception frame below it. A trampoline
            // restores the valid stack before retrying the faulting read.
            $code = pack(
                'H*',
                '2c78000441fa005221c80008240f4eaeff6a2800487a0012264f2e7c0020'
                . '000044fc001b4eeeff64642a68286a26672443fafff6b1c9661cbfc26618'
                . 'b08466144eaefdf002402000660a4bfa002a4eaeffe24e7570ff4e750c6f'
                . '205f00066610226f000a41fa000c2f48000a508f4e734afc2e4b4ed143ef'
                . ($quickInterrupts ? '0008' : '0006')
                . 'b3c46604702a4e7370fe4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'UserState return-address recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([144], 'SetSR')]
    #[TestWith([150], 'SuperState')]
    public function testGuestStatusCallsUseTheSupervisorVectorAtTheLiveExecBase(int $offset): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Only the alternate ExecBase is patched. Its Supervisor
            // verifies the caller's saved A5 and returns directly.
            $code = pack(
                'H*',
                '287800042c7c0014000041fa00203d7c4ef9ffe22d48ffe42a7c87654321'
                . '343a0024700072004eb420004e75b1fc87654321660cbdfc001400006604'
                . '702a4e7570ff4e75',
            ) . pack('n', -$offset);
            $guest = $machine->startHunk(self::codeHunk($code), 'status call through live Supervisor');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, 6], 'baseline frame')]
    #[TestWith([true, 8], '68010-compatible frame')]
    public function testGuestSupervisorExposesTheProfileFrameAndRestoresItsStack(bool $quickInterrupts, int $frameSize): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: $quickInterrupts);
            // Use the physical stack returned by SuperState for two
            // Supervisor calls. Each RTE must restore the same stack top.
            $code = pack(
                'H*',
                '2c7800044eaeff6a28004eaeff644bfa00184eaeffe20c800000002a6606'
                . '4eaeffe24e7570ff4e75343a002043f72000b3c466120c42000866080c6f'
                . '002000066604702a4e7370fe4e73',
            ) . pack('n', $frameSize);
            $guest = $machine->startHunk(self::codeHunk($code), 'Supervisor profile frame');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, false], 'baseline user')]
    #[TestWith([false, true], 'baseline supervisor')]
    #[TestWith([true, false], '68010-compatible user')]
    #[TestWith([true, true], '68010-compatible supervisor')]
    public function testGuestSupervisorReturnsThroughTheLiveCallerSlot(bool $quickInterrupts, bool $supervisorCaller): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: $quickInterrupts);
            // The callback edits the caller's return slot through USP or the
            // supervisor stack. The frame itself must point to an Exec return.
            $code = pack(
                'H*',
                '2c7800043e3a004c67064eaeff6a28004bfa001e47fa00064eaeffe27cff'
                . '60027c2a4a47670620044eaeff6420064e75b7ef0002671a4a47670a343a'
                . '001843f7200060024e69b7d1660641faffd422884e73',
            ) . pack('nn', (int) $supervisorCaller, $quickInterrupts ? 8 : 6);
            $guest = $machine->startHunk(self::codeHunk($code), 'Supervisor caller return slot');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, 0x1F], 'baseline frame stores preserve CCR')]
    #[TestWith([true, 0x10], 'extended frame stores set CCR')]
    public function testSupervisorCallbackSeesTheFlagsFromBuildingItsFrame(bool $quickInterrupts, int $expected): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: $quickInterrupts);
            // Record the live callback flags and check that RTE restores
            // the caller's original condition codes in both profiles.
            $code = pack(
                'H*',
                '2c7800044eaeff6a28404bfa003244fc001f4eaeffe2c14240c0c1420c800000002a660e0242001f0c42'
                . '001f66047e2a60027eff200c4eaeff6420074e7540c00240001fb07a0012660a0c57201f6604702a4e7370ff4e73',
            ) . pack('n', $expected);
            $guest = $machine->startHunk(self::codeHunk($code), 'Supervisor frame flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'baseline frame')]
    #[TestWith([true], '68010-compatible frame')]
    public function testSupervisorEntersThroughTheLivePrivilegeVector(bool $quickInterrupts): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: $quickInterrupts);
            // The privilege wrapper sees the faulting instruction and chains
            // to Exec, which replaces the saved PC before calling the callback.
            $code = pack(
                'H*',
                '2c7800042878002041fa002e21c800204bfa003e7e0044fc001f4eaeffe266106a0e680c640a0c800000'
                . '002a6602600270ff21cc00204e75206f00020c50007c660a0c57001f66047e014ed47eff4ed40c870000'
                . '0001661c0caf0000082000026612323a001467080c6f002000066604702a4e7370ff4e73',
            ) . pack('n', (int) $quickInterrupts);
            $guest = $machine->startHunk(self::codeHunk($code), 'Supervisor privilege vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSupervisorResumesWritingTheExtendedFrameAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: true);
            // The status store fits at the end of RAM. The return-PC store
            // faults and resumes on a repaired stack with the saved status.
            $code = pack(
                'H*',
                '2c7800044eaeff6a2840224f41fa004821c8000845fa009441fa001a254800084bfa004e7e0044fc001f'
                . '2e7c002000064eeeffe22e490c8700000001660c0c800000002a66047e2a60027eff200c4eaeff642007'
                . '4e755287266f000a34af000e41fa000a2f48000a508f4e732e4a4ed3bfca66120c57201f660c0c6f0020'
                . '00066604702a4e7370ff4e73',
            ) . str_repeat("\0", 44);
            $guest = $machine->startHunk(self::codeHunk($code), 'Supervisor extended-frame recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSuperStateRetriesSettingTheSupervisorBitOnTheSavedFrame(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Supervisor redirects the frame read outside RAM. The guest
            // bus handler checks D0 and repairs the frame pointer. The
            // supervisor frame's return address must remain unused.
            $code = pack(
                'H*',
                '2c78000441fa006021c80008246effe441fa00422d48ffe42a7c12345678'
                . '240f203c8765432144fc00114eaeff6abfc2661ebbfc1234567866160c53'
                . '2011661043eb0006b3c066084eaeff64702a4e7570ff4e75284d4bfa0004'
                . '4ed2264f2e7c002000004ed4bbfc1234567866244a8066200c2f00140009'
                . '66180c6f08d700066610226f000a49fa000c2f4c000a508f4e734afc2e4b'
                . '41fa00082f4800024ed170fd4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SuperState supervisor-bit recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'baseline frame')]
    #[TestWith([true], '68010-compatible frame')]
    public function testGuestSuperStateReadsTheLiveAttentionByteAfterPromotingTheStack(bool $quickInterrupts): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: $quickInterrupts);
            // A patched Supervisor supplies an unmapped A6 after entering
            // supervisor mode. The exception must be on the promoted stack.
            $code = pack(
                'H*',
                '2c78000441fa004221c80008246effe441fa00262d48ffe4240f4eaeff6a'
                . 'bfc266124a80670ebdf8000466084eaeff64702a4e7570ff4e75284d4bfa'
                . '00044ed22c7c004000004ed40c6f082e0006661043ef0012b3c266082c78'
                . '0004508f4e734afc',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SuperState live attention byte');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSetSRRecoversTheStatusReadInItsSupervisorFrame(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A patched Supervisor puts the status word outside RAM.
            // The bus handler checks A5 and retries on the original frame.
            $code = pack(
                'H*',
                '2c78000441fa007221c80008246effe441fa00542d48ffe42a7c12345678'
                . '203c00000404223cabcd071f44fc00114eaeff700c800000001166280c81'
                . 'abcdf8e06620b0fc0011661abbfc1234567866124eaefdf0024027000c40'
                . '04006604702a4e7570ff4e75284d4bfa00044ed2264f2e7c002000004ed4'
                . 'bbfc1234567866180c6f305700066610226f000a41fa000c2f48000a508f'
                . '4e734afc2e4b4ed1',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SetSR status read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSetSRSwitchesStackBanksWhenChangingSupervisorMode(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // SetSR switches stack banks when setting S, then restores the user
            // stack when clearing it. Both calls return the previous status.
            $code = pack(
                'H*',
                '2c780004264f203c0000200022004eaeff700800000d661eb7cf671a'
                . '7000223c000020004eaeff700800000d6708b7cf6604702a4e7570ff'
                . '4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SetSR stack banks');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructReturnsCursorsCountersAndFlagsToGuestCode(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repeat $1234 twice and check the cursor registers, D0, D1 and CCR.
            $code = pack(
                'H*',
                '2c78000443fa005445fa0056203c78900002223cabcd98764eaeffb226404eaefdf00c40'
                . '00044e71662cb7fc7890000066240c8100001234661c49ea0004b1cc661449fa001bb3cc'
                . '660c0c92123412346604702a4e7570ff4e7551001234000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct register results');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1 $mode */
    #[TestWith([0], 'MakeFunctions')]
    #[TestWith([1], 'MakeLibrary')]
    public function testLibraryConstructionCallsHooksAtTheLiveExecBase(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Only the alternate ExecBase supplies the allocation, cache and
            // structure hooks. The direct initializer sees the same base.
            $code = pack(
                'H*',
                '2a7800044dfa041641fa00a43d7c4ef9ff3a2d48ff3c41fa00bc3d7c4ef9'
                . 'fd842d48fd8641fa00de3d7c4ef9ffb22d48ffb441fa013243fa012c2089'
                . '43fa013045fa00f4702872167c007e007400760078001a3a0508662e41fa'
                . '011e43fa010895ca267c102030404eadffa60c800000000666360c820000'
                . '0001662eb7fc10203040662660184eadffac0c800000002a66184a826614'
                . '4a8366104a84660c41fa037cbdc86604702a4e7570ff4e7541fa036cbdc8'
                . '660000aa0c8000000030660000a00c81000100016600009641fa00a22008'
                . '4e7543fa0346bdc966000084b6fc00066600007cb7c0660000760c504ef9'
                . '6600006e43fa006eb3e800026600006252824e7541fa0316bdc866000054'
                . '4a806600004e41fa0058b3c86600004441fa0058b5c86600003a0c820000'
                . '00296600003076074e7545fa02e4bdca6600002245fa0036b5c066000018'
                . 'b0fc0016660000100c830000000766000006702a4e7570fe4e754e750000'
                . '0000ffffffff',
            ) . str_repeat("\0", 1006) . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'library construction through the live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeFunctionsCallsThePatchedCacheVectorAfterWritingTheTable(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The cache hook sees the emitted jump and the advanced input and output
            // pointers. It clobbers D0, but MakeFunctions returns six bytes written.
            $code = pack(
                'H*',
                '2c78000449fa006c43fa0066288943fa00322d49fd864feffff447ef000c'
                . '204b224c95ca4eaeffa64fef000c0c8000000006660ab7cf6606202c0008'
                . '4e7570ff4e750c800000000666220c504ef9661c20280002b09466142009'
                . '908c0c80000000086608297c0000002a000870004e754e7500000000ffff'
                . 'ffff00000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeFunctions cache hook');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeFunctionsExposesSavedA3AndTerminatorFlagsToTheCacheHook(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched cache vector checks the caller's stack and edits both copies of A3.
            $code = pack(
                'H*',
                '2c78000441fa00462d48fd864bfa001a41fa008243fa007095ca267c12345678003c0010'
                . '4eaeffa628404eaefdf00c80000000106612b8fc0081660cb7fc234567896604702a4e75'
                . '70ff4e756634653269306b2e7200d38166280caf123456780004661ebbef00086618b6fc'
                . '000666122f7c234567890004367c0081003c00104e7597cb4e7512340000ffffffff0000'
                . '000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeFunctions cache hook stack and flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeFunctionsResumesATableReadWithTheRepairedCursor(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first table read faults. The handler repairs A1, after which
            // MakeFunctions writes the jump and returns the emitted byte count.
            $code = pack(
                'H*',
                '2c78000441fa004421c8000849fa00464bfa004a41fa0058227c0040000095ca4eaeffa60c8000000006661a0c1500016614'
                . '0c504ef9660e0ca81234567800026604702a4e7570ff4e75224c1abc0001508f4e7312345678ffffffff0000000000000000'
                . '00000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeFunctions table read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeFunctionsResumesAnOutputWriteWithTheRepairedDestination(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first jump target write faults. The handler repairs A0, and
            // the retried target and following opcode land in the same vector.
            $code = pack(
                'H*',
                '2c78000441fa004621c8000843fa004849fa005e4bfa0048207c0040000495ca4eaeffa60c8000000006661c0c1500016616'
                . '0c6c4ef9fffa660e0cac12345678fffc6604702a4e7570ff4e75204c1abc0001508f4e7312345678ffffffff000000000000'
                . '000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeFunctions output write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructResumesAWordClearAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first word is at the end of RAM; the second clear faults.
            // The handler redirects A0, and both writes must remain visible.
            $code = pack(
                'H*',
                '2c78000441fa003a21c800084bfa003a33fc1234001ffffe3abc567843fa'
                . '0028247c001ffffe70044eaeffb24a79001ffffe66084a556604702a4e75'
                . '70ff4e75204d508f4e7300005678',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct clear recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructResumesTheCommandReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first table pointer is outside RAM. The handler redirects A1
            // to a terminator, which must be consumed exactly once.
            $code = pack(
                'H*',
                '2c78000441fa003221c800084bfa0030227c0020000045fa002870004eae'
                . 'ffb249ed0001b3cc660cb1ca66084a806604702a4e7570ff4e75224d508f'
                . '4e7300000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct command recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructResumesTheNextCommandReadAfterACompletedTransfer(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first command and its data occupy the last two RAM bytes.
            // The handler supplies the next command after the repeat completes.
            $code = pack(
                'H*',
                '2c78000441fa003821c800084bfa003633fc60aa001ffffe227c001ffffe'
                . '45fa002570004eaeffb20c1200aa660c49ed0001b3cc6604702a4e7570ff'
                . '4e75224d508f4e730000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct next command recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructResumesReadingRepeatDataAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The command is the last RAM byte. The handler supplies its data
            // and terminator, and the repaired A1 cursor remains visible.
            $code = pack(
                'H*',
                '2c78000441fa003821c800084bfa003613fc0060001fffff227c001fffff'
                . '45fa002670004eaeffb20c1200aa660c49ed0002b3cc6604702a4e7570ff'
                . '4e75224d508f4e73aa000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct repeat data recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructResumesWritingRepeatDataAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The repeat destination is unmapped. The handler repairs A0 so
            // the write and the following cursor update use the new address.
            $code = pack(
                'H*',
                '2c78000441fa003021c800084bfa003143fa002a247c0020000070004eae'
                . 'ffb20c1500aa660c49ed0001b1cc6604702a4e7570ff4e75204d508f4e73'
                . '60aa0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct repeat write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructResumesLiteralWordsAfterASourceFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first longword is copied from the end of RAM as two words.
            // The handler supplies the second longword without repeating the first.
            $code = pack(
                'H*',
                '2c78000441fa004e21c800084bfa004c33fc0100001ffffa23fc11223344'
                . '001ffffc227c001ffffa45fa003670004eaeffb20c921122334466160caa'
                . '556677880004660c49ea0008b1cc6604702a4e7570ff4e75224d508f4e73'
                . '5566778800000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct literal copy recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructResumesLongOffsetReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The long offset crosses RAM's end. The handler supplies a full
            // offset and literal, and the destination follows the repaired read.
            $code = pack(
                'H*',
                '2c78000441fa003c21c800084bfa003a33fcc000001ffffe227c001ffffe'
                . '45fa003270004eaeffb20caa112233440004660c49ea0008b1cc6604702a'
                . '4e7570ff4e75224d508f4e73c00000041122334400000000000000000000'
                . '00000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct offset recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructUsesTheRepairedCommandAfterAnOffsetReadFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler sees the cleared offset-selector bit in D0,
            // then changes the pending transfer from a long to a byte.
            $code = pack(
                'H*',
                '2c78000441fa004221c8000833fcc000001ffffe227c001ffffe45fa0048'
                . '7c0070004eaeffb20c860000000166160c9211223344660e0caa7b667788'
                . '00046604702a4e7570ff4e7543fa00120c40008066025286303c00a0508f'
                . '4e73a00000047b0000001122334455667788',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct uses the live command after an offset fault');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructResumesByteOffsetReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The command is the last RAM byte. The handler supplies its byte
            // offset and literal, so A0 advances from the repaired destination.
            $code = pack(
                'H*',
                '2c78000441fa003a21c800084bfa003813fc00a0001fffff227c001fffff'
                . '45fa002a70004eaeffb20c2a00aa0004660c49ea0005b1cc6604702a4e75'
                . '70ff4e75224d508f4e7304aa00007777777777777777',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct byte offset recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructProcessesMixedLiteralRepeatAndOffsetCommands(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Exercise every transfer width, both offset forms and multiple
            // commands while checking the final cursors and untouched bytes.
            $code = pack(
                'H*',
                '2c78000443fa009245fa00b4203c78900000223cabcd98764eaeffb26676'
                . '2409c4bcffff0000b082666a49fa0091b3cc666249ea001ab1cc665a0c12'
                . '007766540c2a00110002664c0caaaabbccdd000366420c6a12340007663a'
                . '0c2a00ee000966320c6a5678000a662a0caa11223344000c66200caa5566'
                . '7788001066160caa777777770014660c0c6a9abc00186604702a4e7570ff'
                . '4e75a00211004000aabbccdd5000123460ee100056780100112233445566'
                . '7788d00000189abc00007777777777777777777777777777777777777777'
                . '777777777777777777777777',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct mixed commands');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith(['00'], 'empty table')]
    #[TestWith(['0100aabbccdd1122334400'], 'long copy')]
    #[TestWith(['11001234567800'], 'word copy')]
    #[TestWith(['21aabb0000'], 'byte copy')]
    #[TestWith(['4100aabbccdd00'], 'long repeat')]
    #[TestWith(['5100123400'], 'word repeat')]
    #[TestWith(['64ee00'], 'byte repeat')]
    #[TestWith(['61ee62ab00'], 'back-to-back byte repeats')]
    #[TestWith(['a108aabb00'], 'byte destination')]
    #[TestWith(['d000000a123400'], 'long destination')]
    #[TestWith(['3500'], 'reserved command')]
    #[TestWith(['b00800'], 'reserved command with destination')]
    public function testGuestInitStructMatchesDirectDecoderForCommandForms(string $encoded): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The program records InitStruct's four output registers and
            // returns their address. The direct decoder supplies known results.
            $code = pack(
                'H*',
                '2c78000443fa004445fa006047fa006c203c78900003223cabcd98764eae'
                . 'ffb257eb001055eb00115beb001259eb00137400d5021742001426c826c9'
                . '26c026c14e7141fa003620084e7500000000000000000000000000000000'
                . '000000000000000000000000000000007878787878787878787878787878'
                . '7878000000000000000000000000000000000000000000000000',
            );
            $tableBytes = pack('H*', $encoded);
            $code = substr_replace($code, $tableBytes, 0x4A, strlen($tableBytes));
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct command form');
            $exec->run();

            $results = $machine->exitCode($guest);
            self::assertNotNull($results);
            self::assertGreaterThan(0, $results);
            $guestMemory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            self::assertInstanceOf(InterpreterBus::class, $guestMemory);

            $table = $results - 0x30;
            $storage = $results - 0x10;
            $referenceMemory = new Memory();
            $referenceMemory->write($table, $tableBytes);
            $referenceMemory->write($storage, str_repeat('x', 16));
            $expected = new GuestLibraryLayout($referenceMemory)->initStruct($table, $storage, 0x78900003, 0xABCD9876);

            self::assertSame($expected['a0'], $guestMemory->readLong($results));
            self::assertSame($expected['a1'], $guestMemory->readLong($results + 4));
            self::assertSame($expected['d0'], $guestMemory->readLong($results + 8));
            self::assertSame($expected['d1'], $guestMemory->readLong($results + 12));
            self::assertSame($referenceMemory->read($storage, 16), $guestMemory->read($storage, 16));
            $ccr = ($guestMemory->readByte($results + 16) !== 0 ? 4 : 0)
                | ($guestMemory->readByte($results + 17) !== 0 ? 1 : 0)
                | ($guestMemory->readByte($results + 18) !== 0 ? 8 : 0)
                | ($guestMemory->readByte($results + 19) !== 0 ? 2 : 0)
                | ($guestMemory->readByte($results + 20) !== 0 ? 0x10 : 0);
            self::assertSame($expected['ccr'], $ccr);
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitStructReservedCommandKeepsItsRegisterAndExtendResults(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A reserved command stops the decoder after the clear pass and
            // exposes its count, dispatch value, cursors and extend flag.
            $code = pack(
                'H*',
                '2c78000443fa004445fa0042203c78900003223cabcd98764eaeffb20c80'
                . '7890000566220c81abcdfffe661a4bfa001db3cd6612b1ca660e7400d502'
                . '0c0200016604702a4e7570ff4e75350077777777',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitStruct reserved command');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeFunctionsResumesSavingA3WithARepairedUserStack(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A direct jump enters MakeFunctions with an unmapped user stack.
            // The handler restores USP so the saved A3 and return slot survive.
            $code = pack(
                'H*',
                '2c78000441fa004621c8000843fa004849fa004841fa004095ca267c123456784bfa00102f0d2a4f2e7c004000004eeeffa6'
                . '4a806612b7fc12345678660a0c1400016604702a4e7570ff4e754e6518bc0001508f4e73ffffffff0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeFunctions stack save recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeFunctionsResumesRestoringA3WithARepairedUserStack(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The cache hook returns with an unmapped user stack. The handler
            // restores USP before MakeFunctions reloads A3 and returns.
            $code = pack(
                'H*',
                '2c78000441fa005821c8000841fa00382d48fd8643fa00544bfa005441fa004c95ca267c123456784eaeffa64a806612b7fc'
                . '12345678660a0c1500016604702a4e7570ff4e7549ef00042c0c23d7001ffffc4e714e712e7c001ffffc4e7528464e641abc'
                . '0001508f4e73ffffffff0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeFunctions stack restore recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([40, 42], 'allocation succeeds')]
    #[TestWith([41, 0], 'allocator refuses')]
    public function testMakeLibraryUsesAllocatorCacheAndInitStructHooksInOrder(int $size, int $exitCode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The allocator returns its own block, the cache hook checks the generated
            // vectors, and InitStruct tail-chains to decode data before the initializer.
            $code = pack(
                'H*',
                '2c7800047030223c000100014eaeff3a4a806700003e284041fa003c2d48'
                . 'ff3c41fa00542d48fd862a6effb441fa00762d48ffb441fa001c2d48ffa8'
                . '41fa00b643fa00b845fa007e' . sprintf('70%02x', $size) . '72114eaeffac4e7570ff4e750c800000'
                . '003066140c8100010001660c297c0000000b002a200c4e7570004e750cac'
                . '0000000b002a66200c6c4ef9000266180c6c0008001866100c6c0028001a'
                . '6608297c00000017002a70004e750cac00000017002a66144a80661041ec'
                . '0008b5c86608297c00000026002a4ed543ec0008b089662022080c810000'
                . '001166160ca9000000260022660c0c699876002666044ee9fffa70fe4e75'
                . '702a4e75fffffffcffff902698760000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeLibrary hook order');

            $exec->run();

            self::assertSame($exitCode, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeLibraryKeepsItsFrameAcrossAllocatorCacheAndInitializerCalls(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The allocator edits the saved D7. Later calls still see the live
            // segment list in D7, and the original caller gets the edited value back.
            $code = pack(
                'H*',
                '2c78000441fa00602d48ff3c41fa00c82d48fd8649fa01364bfa002641fa012893c945fa'
                . '00dc267c234567897422763378447a557c667e77702872114eaeffac0c800000002a661a'
                . '0c820000002266120c87000000ff660ab7fc2345678966024e7570ff4e750c8000000030'
                . '66640c8100010001665c0c820000002866540c8300000008664cb88866484a856644bc8a'
                . '66400c8700000011663843fa00b0b7c966300caf00000022000466260caf000000770018'
                . '661c0caf2345678900206612bbef0024660c2f7c000000ff0018200c4e7570004e7543ec'
                . '0008b3ef000466180caf00000022000c660ebbef002c6608197c000100284e75197c00ff'
                . '00284e750c2c000100286600ff5a0c87000000116600ff50b0fc00116600ff48bbef0024'
                . '6600ff400caf000000ff00186600ff3443ec0008b0896600ff2ab7c96600ff24702a4e75'
                . '4e75fffffffeffff',
            ) . str_repeat("\0", 48);
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeLibrary nested call frames');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeLibraryUsesLiveRegistersAcrossInitializationHooks(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // AllocMem, CacheClearU and InitStruct each change the live D7.
            // InitStruct supplies the delayed initializer. The caller gets
            // back its original D6 and D7 after that initializer returns.
            $code = pack(
                'H*',
                '2c7800042a6eff3c41fa004a2d48ff3c41fa00522d48fd8641fa00562d'
                . '48ffb441fa007643fa007695ca7c6a7e6b702872114eaeffac0c800000'
                . '002a66120c860000006a660a0c870000006b66024e7570ff4e750c8700'
                . '00001166047e134ed570004e750c870000001366e47e174e75b7ca66dc'
                . '4a8666d80c870000001766d041fa00082c087e194e75b0fc001966c0b0'
                . '8b66bc702a4e75ffffffff0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeLibrary live register changes');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeLibraryAllocatesTheEntireLongDataSize(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The allocation consumes $10028 bytes. The positive-size field stores $0028.
            // With a null initializer, the zero flag is set even when D0 holds the base.
            $code = pack(
                'H*',
                '2c78000472004eaeff28280041fa003e93c995ca203c0001002872004eae'
                . 'ffac4e71662422404a690010661c0c6900280012661472004eaeff289880'
                . '0c84000100286604702a4e7570ff4e75ffffffff',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeLibrary long data size');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeLibraryResumesHeaderWritesWithTheRepairedBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AllocMem supplies an unmapped base. The handler changes A3 when
            // the first size field faults, and the second field follows A3.
            $code = pack(
                'H*',
                '2c78000441fa004e21c8000841fa00402d48ff3c49fa004e41fa004693c995ca203c0000123472004eaeffacb08c661a4a6c'
                . '001066140c6c12340012660c0c2c000100186604702a4e7570ff4e75704048404e75264c197c00010018508f4e73ffffffff'
                . '0000000000000000000000000000000000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeLibrary header write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeLibraryResumesSavingItsFrameWithARepairedUserStack(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Enter with an unmapped user stack. The bus-error handler restores
            // the stack holding the return address before the register save retries.
            $code = pack(
                'H*',
                '2c78000441fa002c21c80008487a00182a4f2e7c0040000091c893c995ca'
                . '702072004eeeffac4a806704702a4e7570ff4e754e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeLibrary stack save recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeLibraryResumesRestoringItsFrameWithARepairedUserStack(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The initializer returns through a spare slot at the end of RAM.
            // Its handler repairs USP before MakeLibrary restores the caller frame.
            $code = pack(
                'H*',
                '2c78000441fa003a21c8000891c893c945fa001a702072004eaeffac0c80'
                . '0000002a6604702a4e7570ff4e754bef000423d7001ffffc2e7c001ffffc'
                . '702a4e754e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeLibrary stack restore recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeLibraryResumesFunctionTableScanningAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first table read faults. The handler repairs A3, then the
            // allocator checks the resulting size and final scan cursor.
            $code = pack(
                'H*',
                '2c78000441fa005e21c8000841fa00322d48ff3c49fa00584bfa005c207c0040000093c995ca702072004eaeffac4a80660a'
                . '0c1500016604702a4e7570ff4e750c800000002866140c8100010001660c45ec0008b7ca660470004e751abc000270004e75'
                . '264c1abc0001508f4e7312345678ffffffff0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeLibrary table scan recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeLibraryResumesTheModeReadAfterAllocationChangesTheTable(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AllocMem replaces D4 with an unmapped table pointer. The handler
            // redirects A1 to the relative table before MakeFunctions runs.
            $code = pack(
                'H*',
                '2c78000441fa004021c8000841fa00302d48ff3c49fa00404bfa0038204d93c995ca702072004eaeffacb08c660c0c2c0001'
                . '00186604702a4e7570ff4e7578404844200c4e75224d197c00010018508f4e73ffffffff0000000000000000000000000000'
                . '000000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeLibrary mode read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeLibraryBuildsACallableCompactResource(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Build one vector and a 24-byte resource record. Check both size
            // fields, publish the resource, and invoke its vector after lookup.
            $code = pack(
                'H*',
                '2c78000441fa004e93c995ca701872004eaeffac4a80673828400c6c00'
                . '080010662e0c6c001800126626197c0008000841fa002c2948000a224c'
                . '4eaefe1a43fa001e4eaefe0eb08c66064eacfffa4e7570014e75ffff00'
                . '06ffff702a4e75',
            ) . "compact.resource\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeLibrary compact resource');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeLibraryPassesTheWrappedSizeAndExtendFlagToAllocMem(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Eight vector bytes wrap the sum with the requested positive size.
            // The allocator hook checks the wrapped request, extend flag and live sizes.
            $code = pack(
                'H*',
                '2c78000441fa00262d48ff3c41fa005293c995ca70f872004eaeffac4a'
                . '8066087000103805004e7570014e7524404eaefdf00c4000106624b4fc'
                . '0000661e0c810001000166160c8300000008660e0c82fffffff8660611'
                . 'fc002a050070004e75ffff0006ffff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'MakeLibrary wrapped allocator size');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testFindResidentCanContinueAfterATraceHandlerRepairsAnExtensionCycle(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A trace handler clears the repeated extension cell after the
            // lookup reaches the guest instruction that reads it.
            $code = pack(
                'H*',
                '2c78000441fa004821c8002449fa00562d4c012c200c08c0001f288028007e00'
                . '4bfa00264eaeffe243fa003e4eaeffa04a8066100c870000000166084a946604'
                . '702a4e7570ff4e75005780004e73b084661041ec0004b5c86608429452870257'
                . '7fff4e73000000006e616d65',
            ) . "\0\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'FindResident repair of a repeated extension');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testFindResidentExposesTheNameCursorsAndFlagsOnHitAndMiss(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Look up an exact name and then a shorter prefix. A0 and A1
            // advance past the last byte compared in each string.
            $code = pack(
                'H*',
                '2c78000449fa007a2d4c012c47fa007a288b4bfa008e274d000e43fa00'
                . '8c44fc001b4eaeffa024404eaefdf00c80000000146648b5cb664445fa'
                . '0074b1ca663c45fa0066b3ca663443fa006444fc001b4eaeffa024404e'
                . 'aefdf00c8000000014661ab4fc0000661445fa0047b1ca660c45fa0033'
                . 'b3ca6604702a4e7570ff4e750000000000000000000000000000000000'
                . '000000000000000000000000000000000068656c6c6f0068656c6c6f00'
                . '68650000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'FindResident result registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0], 'unmapped resident query byte')]
    #[TestWith([1], 'unmapped resident name byte')]
    #[TestWith([2], 'unmapped extension table')]
    public function testGuestFindResidentResumesAfterABusFault(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Resume using repaired string cursors or an updated extension-table pointer.
            $code = pack(
                'H*',
                '2c78000441fa009e21c8000841f9001fffee317c6e61001041fa010d'
                . '7e001e1049fa00d84bfa00e047fa00f62d4c012c288d2b4b000e224b'
                . '0c070001670e0c0700026712227c001ffffe60142b7c001ffffe000e'
                . '600a28bc80400000294d0004247c11223344267c556677884eaeffa0'
                . '662eb08d662ab5fc112233446622b7fc55667788661a45fa009db1ca'
                . '6612b3ca660e45fa00920c1200016604702a4e7570ff4e750c570011'
                . '664441fa007a4a10663c10bc00010c070002671a0caf002000000002'
                . '66280c6fb3080006662041fa0052224860200caf004000000002660e'
                . '0c6f201a0006660645ec0004600841faffb02f48000a508f4e73',
            ) . str_repeat("\0", 38) . "name\0\0\0" . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'resume a resident lookup after a bus fault');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith(['00400000'], 'flag read')]
    #[TestWith(['001ffff0'], 'initializer pointer read')]
    public function testDirectInitResidentResumesAHeaderReadAfterABusFault(string $address): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler supplies a valid resident tag for the faulting read.
            $code = pack(
                'H*',
                '2c78000441fa003645fa004c214a001641fa002221c80008227c'
                . $address . '72004eaeff9a0c800000002a6604702a4e7570ff4e7543fa0006508f'
                . '4e734afc000000000000000000010800000000000000000000000000702a4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitResident flag read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testDirectInitResidentPassesTheOriginalReturnAddressAndSegmentList(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The initializer sees the caller's return address and returns straight to it.
            $code = pack(
                'H*',
                '2c78000443fa003649fa0012234c0016223c102030404eaeff9a4e754a'
                . '806618b3cc6614b1fc10203040660c41faffecb1d76604702a4e7570ff'
                . '4e75',
            ) . str_repeat("\0", 26);
            $guest = $machine->startHunk(self::codeHunk($code), 'direct InitResident');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 3|8|9 $type */
    #[TestWith([3], 'device')]
    #[TestWith([8], 'resource')]
    #[TestWith([9], 'library')]
    public function testAutoInitResidentUsesTheLiveExecBaseThroughout(int $type): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // MakeLibrary and Add are patched only at the alternate ExecBase.
            // The initializer checks that it sees that same live base.
            $code = pack(
                'H*',
                '2a7800044dfa033641fa007e3d7c4ef9ffac2d48ffae41fa00ba3d7c4ef9'
                . 'fe742d48fe763d7c4ef9fe502d48fe523d7c4ef9fe1a2d48fe1c43fa00c2'
                . '41fa00d82348001641fa006441fa00cc45fa005c214a000c41fa04262348'
                . '000e41fa04271350000c7c00223c102030404eadff9a41fa00b4b1c0660c'
                . '0c86000000056604702a4e7570ff4e7541fa02b2bdc866680c8000000030'
                . '66600c81102030406658528641fa008220084e7545fa0290bdca664645fa'
                . '0072b5c0663eb1fc10203040663641fa03c11e10be2a0008662a52864e75'
                . '662445fa0266bdca661c45fa0048b3ca661445fa0016b1ca660c41fa0397'
                . 'b010660456864e7570004e754afc00000000000000008001000000000000'
                . '000000000000000000000030',
            ) . str_repeat("\0", 866) . "resident\0" . chr($type);
            $guest = $machine->startHunk(self::codeHunk($code), 'InitResident through the live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitResidentUsesThePatchedMakeLibraryAndReadsTheDelayedInitializerAfterward(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The MakeLibrary hook checks its register arguments, returns a supplied
            // base and replaces the delayed initializer in the resident's table.
            $code = pack(
                'H*',
                '2c7800047030223c000100014eaeff3a4a806748284047fa00ae41fa00da'
                . '2748000e4bfa00bc274d001641fa00c42b48000443fa00c02b49000845fa'
                . '00202b4a000c41fa001c2d48ffae224b72254eaeff9ab08c6606202c0022'
                . '4e7570004e750c800000003066f40c810000002566ecb1ed000466e6b3ed'
                . '000866e0200a66dc41fa00122b48000c297c0000000d0022200c4e75b08c'
                . '66c40cac0000000d002266ba22080c810000002566b00c2c0009000866a8'
                . '0c6c0028001466a0297c0000002a00224e754afc00000000000000008028'
                . '090000000000000000000000000000000030000000000000000000000000'
                . 'ffffffff0000706174636865642e6c69627261727900',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitResident MakeLibrary hook');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAutoInitResidentResumesTheInitPointerReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The tag flags are readable at the end of RAM; its init pointer is not.
            // The handler supplies a valid tag and MakeLibrary returns zero.
            $code = pack(
                'H*',
                '2c78000441fa006c45fa004e2548001641fa00422d48ffae41fa0030'
                . '21c8000813fc0080001ffffa227c001ffff072007e004eaeff9a4a80660c'
                . '0c87000000016604702a4e7570ff4e7543fa000c7e01508f4e7370004e75'
                . '4afc0000000000000000800108000000000000000000000000000000000000'
                . '000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitResident autoinit pointer recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAutoInitResidentResumesTheTableReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first two autoinit fields lie at the end of RAM. The handler
            // redirects A1 before retrying the faulting table load.
            $code = pack(
                'H*',
                '2c78000445fa004a207c001ffff82548001641fa00382d48ffae41fa'
                . '002621c8000843fa002c72007e004eaeff9a4a80660c0c8700000001'
                . '6604702a4e7570ff4e7543fa00267e01508f4e7370004e754afc000000'
                . '000000000080010800000000000000000000000000000000000000000000'
                . '00000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitResident autoinit table recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAutoInitResidentResumesALibraryFieldWriteAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // MakeLibrary returns an unmapped base. The handler redirects A1
            // before the first tag field is copied into the library record.
            $code = pack(
                'H*',
                '2c78000441fa009045fa00722548001641fa00642d48ffae41fa0052'
                . '21c8000843fa005a49fa008072007e004eaeff9a0c87000000016630'
                . '0c2c0007000866280cac12345678000a661e0c2c0006000e66160c2c'
                . '00010015660e0cac8765432100186604702a4e7570ff4e7543fa0038'
                . '7e01508f4e73704048404e754afc00000000000000008001070012345678'
                . '8765432100000000000000000000000000000000000000000000000000000000'
                . '0000000000000000000000000000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitResident library write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAutoInitResidentResumesTheTagTypeReadAfterAnInitializer(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The initializer replaces the saved tag pointer with an unmapped
            // address. The bus-error handler restores A0 before the type read.
            $code = pack(
                'H*',
                '2c78000441fa005221c8000847fa005249fa007845fa0064274a001641fa00302548000c41fa00242d48ffae224b72007e00'
                . '4eaeff9ab08c660c0c87000000016604702a4e7570ff4e75200c4e752f7c0040000000044e75204b7e01508f4e734afc0000'
                . '0060000000008001010000000000000000000000007a0000004000000000000000000000004e000000000000000000000000'
                . '0000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000'
                . '0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitResident tag type recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAutoInitResidentResumesTheInitializerResultWriteAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The initializer returns with its user stack at the end of RAM.
            // The handler restores that stack before retrying the result write.
            $code = pack(
                'H*',
                '2c78000441fa005e21c8000847fa005e49fa008445fa0070274a001641fa00302548000c41fa00242d48ffae224b72007e00'
                . '4eaeff9ab08c660c0c87000000016604702a4e7570ff4e75200c4e7547ef000423d7001ffffc4e714e712e7c001ffffc4e75'
                . '4e637e01508f4e734afc0000006c00000000800101000000000000000000000000860000004000000000000000000000004e'
                . '0000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000'
                . '0000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitResident initializer result recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAutoInitResidentCarriesLiveRegistersThroughConstructionAndPublication(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The MakeLibrary hook leaves D7 for the initializer. The initializer
            // leaves D6 for AddResource, which returns A4 to the caller.
            $code = pack(
                'H*',
                '2c78000421eeffae050441fa00922d48ffae21eefe1c050841fa008c2d'
                . '48fe1c47fa00d8274b000241fa010f2748000641fa00f22748000e2748'
                . '001249fa00d6274c001641fa00aa2948000441fa00722948000c224b22'
                . '3c123456784eaeff9ab9fc55443322660611fc002a05014a8067282840'
                . '0c6c001c0012661e43fa00a64eaefe0eb08c66124eacfffa0c80000000'
                . '2a6606203805004e7570014e757e332f3805044e750c86000000116606'
                . '11fc002a0502287c554433222f3805084e750c8700000033660611fc00'
                . '2a05007c11b1fc12345678661422400c2900080008660a0c6900070014'
                . '66024e7570004e75ffff0006ffff702a4e754afc000000000000000080'
                . '0708000000000000000000000000000000001c00000000000000000000'
                . '0000',
            ) . "compact.autoresource\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'InitResident live hook registers');

            $exec->run();

            self::assertSame(0x2A2A2A00, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAutoInitResidentUsesTheGuestStackAcrossAllThreeCallbacks(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // MakeLibrary edits the saved segment list and A2. The initializer
            // turns the tag into a resource, and AddResource edits the return slot.
            $code = pack(
                'H*',
                '2c78000441fa00582d48ffae41fa00ae2d48fe1c47fa00c241fa00d827'
                . '48000e41fa00da2748001643fa00622149000c49fa00da4bfa0106247c'
                . '10203040223c11223344224b4eaeff9ab08d660cb5fc778899aa660470'
                . '2a4e7570ff4e750caf112233440004666cb7ef000866660caf10203040'
                . '000c665c2f7c5566778800042f7c778899aa000c200c4e75b7ef000466'
                . '42b9ef0008663cb08c6638b1fc5566778866300c815566778866280c2c'
                . '000900086620177c0008000c4e75b1cb6614b3cc6610b9ef0004660a0c'
                . '00000866042f4d000470004e754afc0000000000000000802809000000'
                . '000000000000000000007265736964656e740000000000300000000000'
                . '000000000000',
            ) . str_repeat("\0", 53);
            $guest = $machine->startHunk(self::codeHunk($code), 'InitResident autoinit stack');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitCodeUsesSignedVersionsAndCallsThePatchedInitResident(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Version -100 accepts the AFTERDOS tag at 40 and skips version -104
            // and the COLDSTART tag. The hook checks the selected tag and zero segList.
            $code = pack(
                'H*',
                '2c78000441fa004c2d48012c47fa0054208b43fa00682149000443fa007a'
                . '2149000849fa002a43fa00122d49ff9c7004729c4eaeffb820144e75b3cb'
                . '660c4a81660806940000002a4e7552944e75000000000000000000000000'
                . '00000000000000004afc0000000000000000042800000000000000000000'
                . '000000004afc000000000000000004980000000000000000000000000000'
                . '4afc000000000000000001280000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitCode signed versions');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitCodeResumesItsRegisterSaveAfterAStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs USP before InitCode saves D2, D3 and A2.
            $code = pack(
                'H*',
                '2c78000441fa005621c800087e00247c11223344243c55667788263c89ab'
                . 'cdef700072004eba002e4a8066240c8700000001661cb5fc112233446614'
                . '0c8255667788660c0c8389abcdef6604702a4e7570294e752a4f9fcf4ef8'
                . '08480c6f48e7000666084e657e01508f4e737eff4e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitCode stack save recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitCodeResumesItsRegisterRestoreAfterAStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A replacement InitResident redirects USP; the handler repairs the saved-register restore.
            $code = pack(
                'H*',
                '2c78000441fa00942d48012c43fa0094208941fa00582d48ff9c41fa005a'
                . '21c800087e00247c11223344243c55667788263c89abcdef2c0f70017200'
                . '4eaeffb84a8066240c8700000001661cb5fc1122334466140c8255667788'
                . '660c0c8389abcdef6604702a4e7570294e752a5f2e7c004000004ed50c6f'
                . '4cdf0006660e204641e8fff04e607e01508f4e737eff204641e8fff04e60'
                . '508f4e7300000000000000004afc00000000000000000109080000000000'
                . '0000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitCode stack restore recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitCodeResumesAnUnmappedResidentTableRead(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler redirects A2 to a table whose selected tag reaches InitResident.
            $code = pack(
                'H*',
                '2c78000441fa007043fa007420892d7c00400000012c41fa004621c80008'
                . '41fa002e2d48ff9c7c007e00700172004eaeffb84a8066140c8700000001'
                . '660c0c86000000026604702a4e7570294e7541fa002eb3c866047c024e75'
                . '7cff4e750c6f201a0006660a45fa000e7e01508f4e737eff508f4e730000'
                . '0000000000004afc00000000000000000109080000000000000000000000'
                . '0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitCode table read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitCodeResumesAnUnmappedResidentVersionRead(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler redirects A1 to a valid tag before the version comparison retries.
            $code = pack(
                'H*',
                '2c78000441fa006c2d48012c20bc0040000041fa004621c8000841fa002e'
                . '2d48ff9c7c007e00700172004eaeffb84a8066140c8700000001660c0c86'
                . '000000026604702a4e7570294e7541fa002eb3c866047c024e757cff4e75'
                . '0c6fb6290006660a43fa00167e01508f4e737eff508f4e73000000000000'
                . '00004afc000000000000000001090800000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitCode version read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitCodeCallsTheInitResidentVectorAtTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Only the alternate ExecBase supplies the resident table and
            // the InitResident patch. The patch checks its entry registers.
            $code = pack(
                'H*',
                '2a7800044dfa00ee45fa006243fa006641fa00362348001624892d4a012c41fa'
                . '002c3d7c4ef9ff9a2d48ff9c700172004eadffb80c860000002a660c41fa00'
                . 'b6bdc86604702a4e7570ff4e7541fa00a6bdc866f441fa001eb3c866ec41'
                . 'fa0012b5c866e44a8166e07c2a4e7500000000000000004afc000000000000'
                . '0000010108',
            ) . str_repeat("\0", 435);
            $guest = $machine->startHunk(self::codeHunk($code), 'InitCode through the live InitResident vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitCodeExposesTheSelectionRegistersToPatchedInitResident(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patch checks the flags and registers on both calls. A2 starts
            // at the next cell of the linked table. InitCode restores D2, D3 and A2.
            $code = pack(
                'H*',
                '2c78000441fa00ce2d48012c43fa00ca200908c0001f208041fa00ca22'
                . '8841fa00de2348000441fa00522d48ff9c49fa00a045fa009e243c1122'
                . '3344263c556677887004729c44fc00114eaeffb80c14000266224a2c00'
                . '01661c0c821122334466140c8355667788660c41fa0066b5c86604702a'
                . '4e7570ff4e7520404eaefdf00c800000001466404a81663c0c82112233'
                . '0466340c835566779c662c20090280ffffff0000000004b1c0661c41fa'
                . '002e4a1467025888b5c8660eb3eafffc6608521444fc001b4e75197c00'
                . '0100014e75000000000000000000000000000000000000000000000000'
                . '0000000000000428000000000000000000000000000000000000000000'
                . '0000000428',
            ) . str_repeat("\0", 14);
            $guest = $machine->startHunk(self::codeHunk($code), 'InitCode patch registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitCodeCarriesLiveRegistersBetweenResidentCalls(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first resident hook leaves D7 for the next resident. The
            // second sets A4, which InitCode passes back to its caller.
            $code = pack(
                'H*',
                '2c78000441fa005a2d48012c43fa005e208943fa00722149000441fa00'
                . '282d48ff9c7e09700172004eaeffb8b9fc55443322660c0c8700000039'
                . '6604702a4e7570014e7541fa0026b3c866047e394e750c870000003966'
                . '06287c554433224e750000000000000000000000004afc000000000000'
                . '0000010908000000000000000000000000004afc000000000000000001'
                . '090800000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'InitCode live resident registers');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInitCodeFollowsTheLiveSelectionRegistersAfterInitResident(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first InitResident redirects A2 to a different table, changes
            // the mask and version, and edits the three saved caller registers.
            $code = pack(
                'H*',
                '2c78000441fa00d22d48012c47fa00da208b49fa00cc4bfa00ea288d'
                . '41fa004e2d48ff9c243c11223344263c55667788247c102030407001'
                . '72014eaeffb84a8066260c8266778899661e0c83223344556616b5fc'
                . '50607080660e41fa00780c1000026604702a4e7570ff4e75b3cb6642'
                . '0caf11223344000466560caf556677880008664c0caf10203040000c'
                . '66422f7c6677889900042f7c2233445500082f7c50607080000c143c'
                . '0002163c0005244c6018b3cd661a0c02000266140c030005660e41ec'
                . '0004b5c8660641fa000852104e754e71',
            ) . str_repeat("\0", 30) . "\x01\x01" . str_repeat("\0", 24) . "\x02\x05" . str_repeat("\0", 14);
            $guest = $machine->startHunk(self::codeHunk($code), 'InitCode live resident selection');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMakeLibraryRunsTheGuestInitialiserAndBuildsCallableVectors(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 2);
            $binary = pack(
                'H*',
                '000003f3000000000000000100000000000000000000001a000003e90000'
                . '001a2c780004781741fa005243fa005445fa003a702472074eaeffac4a80'
                . '67280c840000001766202a400c6d0008001066160c6d00240012660e0c6d'
                . '002a002266064eadfffa4e7570ff4e7526402408d56b002278ff4e75702a'
                . '4e75fffffffcffffd000002200230000000003f2',
            );
            $guest = $machine->startHunk($binary, 'build library');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAutovectorWrapperCanTailChainToTheOriginalExecHandler(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000002100000007'
                . '000003e9000000212c78000449f90000000441f90000001a2948000e'
                . '41fa005829480012224c70054eaeff5823f8006c0000000041fa0030'
                . '21c8006c33fc802000dff09c0c3900020000001a661421f900000000'
                . '006c224c70054eaeff5270004e7570ff4e7513fc00010000001a2f39'
                . '000000004e750c110001660812bc000270014e7512bc00ff70004e75'
                . '000003f7000700010006000c002800400048006200680000000003f2'
                . '000003eb00000007000003f2',
            );
            $guest = $machine->startHunk($program, 'autovector wrapper');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0, 0], 'all level-one requests cleared')]
    #[TestWith([0x8001, 2], 'wrapper posts another level-one request')]
    public function testGuestAutovectorResamplesRequestsAfterTheWrapper(int $newRequest, int $expected): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The wrapper clears DSKBLK before tail-chaining, and can request TBE instead.
            $code = pack(
                'H*',
                '2c78000447fa007243fa007441fa005a2348001270014eaeff5e43fa'
                . '007841fa004c2348001270004eaeff5e41fa004c20b8006441fa001c'
                . '21c8006433fc800300dff09a33fc800200dff09c700010134e7533fc'
                . '000200dff09c33fc' . sprintf('%04x', $newRequest) . '00dff09c2f3a00164e7552134e75541333fc'
                . '000100dff09c4e750000000000000000000000000000020000000000'
                . '00000000000000000000000000000000020000000000000000000000'
                . '0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'resample at the stock autovector');

            $exec->run();

            self::assertSame($expected, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testHardwareAutovectorUsesTheGuestRelocatedVectorTable(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000001800000101'
                . '000003e9000000182c78000447f90000000041fa00402748006c4bfa'
                . '00324eaeffe2703433fc802000dff09a33fc802000dff09c0c800000'
                . '0034660e0c39002a00000400660470004e7570ff4e754e7bb8014e73'
                . '13fc002a0000040033fc002000dff09c4e734e71000003f700030001'
                . '0006003800500000000003f2000003eb00000101000003f2',
            );
            $guest = $machine->startHunk($program, 'interrupt with a relocated VBR');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'new guest after relocation')]
    #[TestWith([true], 'resume a guest that last ran before relocation')]
    public function testGuestInterruptsUseTheMachineVectorBaseAcrossTaskSwitches(bool $alreadyWaiting): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Read VBR under Supervisor, then raise an IRQ through the relocated table.
            $read = pack(
                'H*',
                ($alreadyWaiting ? '2c78000470104eaefec2' : '')
                . '2c7800044bfa00204eaeffe2b0b80500661033fc800200dff09c7000'
                . '103805044e7570ff4e754e7a08014e73',
            );
            $reader = null;
            if ($alreadyWaiting) {
                $reader = $machine->startHunk(self::codeHunk($read), 'guest waiting before VBR relocation');
                $exec->run();
                self::assertSame(TaskState::Waiting, $reader->state);
            }

            // The owner installs a raw level-one handler in its table and waits with the table live.
            $relocate = pack(
                'H*',
                '2c78000441fa003e43fa002a21490064200821c005004bfa00164eae'
                . 'ffe233fc800200dff09a70104eaefec24e754e7b08014e7333fc0002'
                . '00dff09c11fc002a05044e73',
            ) . str_repeat("\0", 1024);
            $owner = $machine->startHunk(self::codeHunk($relocate), 'relocate the machine vector table');
            $exec->run();
            self::assertSame(TaskState::Waiting, $owner->state);

            if ($reader === null) {
                $reader = $machine->startHunk(self::codeHunk($read), 'guest starting after VBR relocation');
            } else {
                $exec->signal($reader, 16);
            }
            $exec->run();

            self::assertSame(42, $machine->exitCode($reader));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0, 0], 'no Gayle')]
    #[TestWith([0xD0, 0xD0], 'Gayle present')]
    #[TestWith([0xFF, 0], 'all ones identify no Gayle')]
    #[TestWith([0xFF, 0], 'floating ID register')]
    public function testReadGayleReturnsTheConfiguredId(int $id, int $expected): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, gayleId: $id);
            $code = pack('n*', 0x2C78, 4, 0x4EAE, 0xFCD0, 0x4E75); // ReadGayle()
            $guest = $machine->startHunk(self::codeHunk($code), 'probe Gayle');

            $exec->run();

            self::assertSame($expected, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testConfiguredGayleIdDoesNotMapADeviceRegister(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, gayleId: 0xD0);
            $code = pack('n*', 0x7000, 0x1039, 0x00DE, 0x1000, 0x4E75); // MOVE.B $DE1000,D0
            $guest = $machine->startHunk(self::codeHunk($code), 'read an unmapped device register');
            $exec->run();
            self::assertNull($machine->exitCode($guest));

            $alert = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x0202, 0x4E75)), 'read bus fault alert');
            $exec->run();
            self::assertSame(0x80000002 - 0x100000000, $machine->exitCode($alert));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'stock fallback')]
    #[TestWith([true], 'quick interrupt hardware')]
    public function testObtainQuickVectorUsesTheMachineProfileAndReturnsThroughRte(bool $quickInterrupts): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: $quickInterrupts);
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000001700000001'
                . '000003e9000000172c78000493c94eaefeda23c00000000041fa002e'
                . '4eaefcee4a80671c0c80000000ff6618701048404eaefec20c800010'
                . '0000660870004e7570114e7570ff4e7548e780422c78000422790000'
                . '0000701048404eaefebc4cdf42014e73000003f700020001000c004a'
                . '00000000000003f2000003eb00000001000003f2',
            );
            $guest = $machine->startHunk($program, 'quick interrupt vector');
            $exec->run();
            if ($quickInterrupts) {
                self::assertSame(TaskState::Waiting, $guest->state);
                $machine->requestQuickInterrupt(255, 4);
                $exec->run();
            }

            self::assertSame($quickInterrupts ? 0 : 17, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'disabled profile keeps the direct return')]
    #[TestWith([true], 'enabled profile honours the installed Supervisor')]
    public function testObtainQuickVectorExposesItsLiveSupervisorRegisters(bool $quickInterrupts): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: $quickInterrupts);
            // The patched Supervisor checks A0, A1 and the flags, then changes the CCR before chaining.
            $code = pack(
                'H*',
                '2c780004243803fc282effe443fa00802d49ffe42a7c112233447c00'
                . '41fa009444fc001f4eaefcee26404eaefdf03a00200b2d44ffe44a80'
                . '673cb0bc000000ff6648bcbc000000016640b67c0010663aba7c0013'
                . '6634bbfc11223344662cb2fc03fc6626b282662245fa0048b5f803fc'
                . '6618702a4e754a866610ba7c0014660ab4b803fc660470114e7570ff'
                . '4e7526404eaefdf03600200bb3fc11223344660a45fa0010b1ca6602'
                . '7c012f0444fc00134e754e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'quick vector Supervisor hook');

            $exec->run();

            self::assertSame($quickInterrupts ? 42 : 17, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestObtainQuickVectorResumesTheFaultingSlotRead(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: true);
            // Relocate VBR so the fault vector fits in RAM but slot 255
            // does not. The handler repairs A1 without changing the count.
            $code = pack(
                'H*',
                '2c7800042a3803fc41fa004e23c8001ffc184bfa00384eaeffe241fa005e'
                . '7c004eaefcee0c80000000ff661cb2fc03fc66160c8600000001660e41fa'
                . '003eb1f803fc6604702a4e7570ff4e75203c001ffc104e7b08014e730caf'
                . '0020000c000266160c80000000ff660eb285660a327c04007c01508f4e73'
                . '4afc4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'ObtainQuickVector recover first slot');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testObtainQuickVectorLeavesTheFinalScanAddressWhenExhausted(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: true);
            // Reserve all usable vectors. Compare the returned cursor with a marker below 68 and without it.
            $code = pack(
                'H*',
                '2c780004243803fc45fa004647f80400363c00bb270a51cbfffc2702'
                . '41fa00344eaefcee4a806624b3cb6620b493661cb282661842934eae'
                . 'fcee4a80660eb2fc00006608b2826604702a4e7570ff4e754e734e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'exhausted quick vectors');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0, 0x2FC], 'advertised VBR wraps the slot address')]
    #[TestWith([1, 0x3FC], 'clearing the CPU capability selects the base table')]
    public function testObtainQuickVectorUsesTheAdvertisedVectorBase(int $clearCapability, int $slot): void
    {
        $exec = new Exec();
        try {
            // The second Supervisor call reaches the stock privilege handler
            // through the high VBR. The quick-vector scan itself wraps into RAM.
            $machine = $this->machine(
                $exec,
                quickInterrupts: true,
                romImages: [0xFFFFFF20 => pack('N', GuestExec::RETURN_PC + 0x370)],
            );
            $code = pack('n*', 0x2C78, 4, 0x7000 | $clearCapability) . pack(
                'H*',
                '4a80670608ae00000129' // Optionally clear AttnFlags bit 0.
                . '4bfa00124eaeffe2' // Supervisor(relocate)
                . '41fa00164eaefcee20094e75' // ObtainQuickVector(handler), then return A1.
                . '203cffffff004e7b08014e73' // Set VBR to $FFFFFF00.
                . '4e73', // handler
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'quick vector across the address boundary');

            $exec->run();

            self::assertSame($slot, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, 0x810000FF], 'stock Alert')]
    #[TestWith([true, 0x81000011], 'patched Alert checks the interrupt frame')]
    public function testUnallocatedQuickVectorUsesTheCurrentFatalAlert(bool $patched, int $lastAlert): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: true);
            $code = $patched ? pack(
                'H*',
                '2c78000441fa005c20aeff9641fa000e2d48ff9670014eaefec24e75'
                . '0c87810000ff6632bdf80004662c4aaf000466264aaf000866204aaf'
                . '000c661a0c6f2000001066120caf00000800001266082e3c81000011'
                . '60062e3c81000022207a00044ed000000000',
            ) : pack('n*', 0x2C78, 4, 0x7001, 0x4EAE, 0xFEC2, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'waiting for a signal');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            $machine->requestQuickInterrupt(255, 4);
            $exec->run();

            self::assertNull($machine->exitCode($guest));
            self::assertNull($exec->findTask('waiting for a signal'));
            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x0202, 0x4E75)), 'read LastAlert');
            $exec->run();
            self::assertSame($lastAlert - 0x100000000, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testQuickVectorCanPointToAddressZero(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, quickInterrupts: true);
            // A branch at address zero reaches the custom handler, which signals the waiting task.
            $code = pack(
                'H*',
                '2c78000493c94eaefeda43fa0030228041fa001a558831fc60000000'
                . '31c8000242b803fc70014eaefec24e752c780004227a000a70014eae'
                . 'febc4e7300000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'zero quick vector');
            $exec->run();

            $machine->requestQuickInterrupt(255, 4);
            $exec->run();

            self::assertSame(1, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testReadGayleExposesTheProbeRegistersThroughAPatchedSupervisor(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, gayleId: 0x91);
            // The patched Supervisor checks the entry state and jumps to the original vector.
            $code = pack(
                'H*',
                '2c780004286effe441fa005e2d48ffe42a7c10203040223c11223344003c001f4eaefcd0'
                . '24404eaefdf0b4fc009166340c8000000014662c0c8111223f006624b1fc00dff000661c'
                . 'b3fc00de10006614bbfc10203040660c41fa003c4a106704702a4e7570ff4e7566286526'
                . '69246b22b1fc10203040661a4a8066160c8111223344660e43fa001012bc0001003c0014'
                . '4ed470004e750000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'ReadGayle Supervisor hook');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testNativeMessageDeliveryCanCauseAGuestSoftwareInterrupt(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $program = pack(
                'H*',
                '000003f300000000000000020000000000000001000000200000000e'
                . '000003e9000000202c78000493c94eaefeda41f9000000002140000e'
                . '43fa00522149001249f90000001629480010197c0001000e43fa0044'
                . '2949000a224c4eaefe9e702048404eaefec20c8000200000661a204c'
                . '4eaefe8c4a80671022404eaefe86224c4eaefe9870004e7570ff4e75'
                . '702048404eaefebc4e75666978747572652e697271004e71000003f7'
                . '00020001000c001e00000000000003f2000003eb0000000e000003f2',
            );
            $guest = $machine->startHunk($program, 'guest PA_SOFTINT message port');
            $exec->run();
            $port = $exec->ports->findPort('fixture.irq');
            self::assertInstanceOf(MsgPort::class, $port);
            self::assertSame(TaskState::Waiting, $guest->state);

            $message = new Message();
            $exec->ports->putMsg($port, $message);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertSame(MessageState::Free, $message->state);
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'last task waits')]
    #[TestWith([true], 'last task removes itself')]
    public function testGuestIdleCountChangesOnlyWhenTheSchedulerEntersIdle(bool $remove): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = $remove ? '2c78000493c94eaefee04afc' : '2c78000470104eaefec24afc';
            $task = $machine->startHunk(self::codeHunk(pack('H*', $code)), 'last runnable task');
            $exec->run();
            self::assertSame($remove ? TaskState::Removed : TaskState::Waiting, $task->state);
            $exec->run();
            $exec->run();

            // Return SysFlags in the high word and IdleCount in the low word.
            $probe = pack('n*', 0x2C78, 4, 0x7000, 0x302E, 0x0124, 0x4840, 0x80AE, 0x0118, 0x4E75);
            $reader = $machine->startHunk(self::codeHunk($probe), 'idle state reader');
            $exec->run();

            self::assertSame(-0x7FFFFFFF, $machine->exitCode($reader));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDispatchKeepsItsLaunchEntryAcrossAnIdleInterrupt(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // RemTask enters Dispatch with the first launch entry. An interrupt
            // while idle writes a different entry to ExecBase.
            $code = pack(
                'H*',
                '2c78000443fa005441fa002a2348001270014eaeff5e33fc800200df'
                . 'f09a21ee0230050841fa00202d48023093c94eaefee04afc33fc0002'
                . '00dff09c41fa00102d4802304e7511fc002a0500600611fc002b0500'
                . '207805084ed0',
            ) . str_repeat("\0", 22);
            $removed = $machine->startHunk(self::codeHunk($code), 'dispatch before idle interrupt');
            $exec->run();
            self::assertSame(TaskState::Removed, $removed->state);
            $machine->requestInterrupt(1);
            $exec->run();

            $read = self::codeHunk(pack('n*', 0x7000, 0x1038, 0x0500, 0x4E75));
            $first = $machine->startHunk($read, 'launch latched before the interrupt');
            $exec->run();
            $second = $machine->startHunk($read, 'launch stored by the interrupt');
            $exec->run();

            self::assertSame(42, $machine->exitCode($first));
            self::assertSame(43, $machine->exitCode($second));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'first idle transition')]
    #[TestWith([true], 'resume the alternate idle loop after an interrupt')]
    public function testGuestDispatchRepairsTheIdleCountAtTheCallerExecBase(bool $resumeIdle): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            self::assertInstanceOf(Memory::class, $memory);
            $base = $memory->reserve(0x280);
            $memory->writeLong(0x500, $base);
            $memory->writeLong($base + 0x230, $memory->readLong(GuestExec::LAUNCH_POINT));
            $memory->writeLong($base + 0x196, 0x400000);
            $memory->writeLong($base + 0x118, 7);
            $memory->writeWord($base + 0x124, 0x0144);
            $systemCount = $memory->readLong(GuestExec::SYS_BASE + 0x118);
            // Recover the ready-list read to its empty sentinel. A second fault
            // then repairs A6 for the idle count write.
            $code = pack(
                'H*',
                '2c78000441fa001c21c800084bfa00084eaeffe24afc47eeffc424780500'
                . '2c4a4ed3b7fc00400000662a47ea019a2c7c0040000043fa000a21c90008'
                . '508f4e73bdfc00400000660c2c4a11fc002a0504508f4e734afc',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Dispatch recovers the idle count write');
            $exec->run();

            self::assertSame(TaskState::Removed, $guest->state);
            self::assertSame(42, $memory->readByte(0x504));
            self::assertSame(8, $memory->readLong($base + 0x118));
            self::assertSame(0x8144, $memory->readWord($base + 0x124));
            self::assertSame($systemCount, $memory->readLong(GuestExec::SYS_BASE + 0x118));
            if ($resumeIdle) {
                // Install persistent handlers because the outgoing task has been removed.
                $handlers = pack('H*', '33fc000200dff09cbdf80500660611fc000105054e73bdf80500661047ee019a208b11fc00020506508f4e734afc');
                $entry = $memory->reserve(strlen($handlers));
                $memory->write($entry, $handlers);
                $memory->writeLong(0x64, $entry);
                $memory->writeLong(8, $entry + 22);
                $memory->writeWord(0x00DFF09A, 0xC002);
                $machine->requestInterrupt(1);
                $exec->run();

                self::assertSame(1, $memory->readByte(0x505), 'IRQ sees the idle ExecBase in A6');
                self::assertSame(2, $memory->readByte(0x506), 'The resumed ready read can fault and be repaired');
                self::assertSame(9, $memory->readLong($base + 0x118));
                self::assertSame($systemCount, $memory->readLong(GuestExec::SYS_BASE + 0x118));

                $memory->writeWord(0x505, 0);
                $machine->requestInterrupt(1);
                $exec->run();
                self::assertSame(1, $memory->readByte(0x505));
                self::assertSame(0, $memory->readByte(0x506));
                self::assertSame(10, $memory->readLong($base + 0x118));
                self::assertSame($systemCount, $memory->readLong(GuestExec::SYS_BASE + 0x118));
            }
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInterruptsReturnToTheIdleDispatcher(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The raw IRQ handler records the interrupted status, idle fields and last dispatched task.
            $code = pack(
                'H*',
                '2c78000421ee0114050c41fa001621c8006433fc800200dff09a7010'
                . '4eaefec24afc2f0033fc000200dff09c31ef0004050021f819180504'
                . '31f81924050821f819140510201f4e73',
            );
            $waiting = $machine->startHunk(self::codeHunk($code), 'wait without signalling from the IRQ');
            $exec->run();
            self::assertSame(TaskState::Waiting, $waiting->state);
            $machine->requestInterrupt(1);
            $exec->run();
            $machine->requestInterrupt(1);
            $exec->run();
            $exec->run();

            $probe = pack(
                'H*',
                '2c7800040c782000050066320cb8000000020504662c083800070508'
                . '672c0cae000000030118661e082e00070124671a2038050cb0b80510'
                . '6614702a4e7570ff4e7570fe4e7570fd4e7570fc4e7570fb4e75',
            );
            $reader = $machine->startHunk(self::codeHunk($probe), 'idle state after two interrupts');
            $exec->run();

            self::assertSame(42, $machine->exitCode($reader));
            self::assertSame(TaskState::Waiting, $waiting->state);
        } finally {
            $exec->shutdown();
        }
    }

    public function testHostInterruptWakesAnIdleMachineAndSignalsAWaitingGuest(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000001700000006'
                . '000003e9000000172c78000493c94eaefeda43f9000000002340000e'
                . '41fa003423480012700b4eaeff5e33fc880000dff09a701048404eae'
                . 'fec20c8000100000660c93c9700b4eaeff5e70004e7570ff4e75317c'
                . '0800009c701048404eaefebc4e754e71000003f700010001000c0000'
                . '000003f2000003eb00000006000003f2',
            );
            $guest = $machine->startHunk($program, 'guest waiting for a device IRQ');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);

            $machine->requestInterrupt(11);
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSetIntVectorRecoversTheDataReadAfterPublishingTheNode(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The alternate table has the new node when IS_DATA faults.
            // Repair A1 and verify the node write is not performed again.
            $code = pack(
                'H*',
                '2a7800044dfa010041fa00b421c8000847fa00de49fa00d845ee00603d'
                . '7cffff012624bc22222222257c111111110004257c333333330008277c'
                . '11223344000e274c0012227c001ffff270017c004eadff5e0c80333333'
                . '336660b1ca665c0c92112233446654b9ea0004664e0caa001ffff20008'
                . '66440c8600000001663c93c970014eadff5e0c80001ffff2662c0c92ff'
                . 'ffffff66240caaffffffff0004661a4aaa000866140c6effff0126660c'
                . '0c6dffff01266604702a4e7570ff4e75b5c8662a0c803333333366220c'
                . 'aa001ffff2000866180c6e00ff012666100c6dffff01266608224b7c01'
                . '508f4e734afc4e75',
            ) . str_repeat("\0", 342);
            $guest = $machine->startHunk(self::codeHunk($code), 'SetIntVector live table data recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSetIntVectorReturnsTheTableEntryAndRestoresInterruptNesting(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Install a vector with the master bit clear, then remove it under Disable.
            $code = pack(
                'H*',
                '2c78000447fa00e649fa00e0274c0012277c11223344000e4bee009c33'
                . 'fc400000dff09a203caabc0006223c12345678224b4eaeff5e24404eae'
                . 'fdf00c8000000018660000a2b4fc00006600009ab2bc12345678660000'
                . '90b1cd6600008ab3cb660000840c9511223344667ab9ed00046674b7ed'
                . '0008666e0839000600dff01c67644eaeff8893c970064eaeff5e24404e'
                . 'aefdf00c8000000004664ab5cb6646b1cd66420c81ffffffff663a0c95'
                . 'ffffffff66320cadffffffff000466284aad000866224a2e0126661c08'
                . '39000600dff01c66124eaeff820839000600dff01c6704702a4e7570ff'
                . '4e754e75',
            ) . str_repeat("\0", 22);
            $guest = $machine->startHunk(self::codeHunk($code), 'interrupt vector registers and nesting');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInterruptServerRegistrationRecoversTheLiveChainReadAndUnlink(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair the chain read before masking, then the final unlink
            // write after its predecessor's successor has changed.
            $code = pack(
                'H*',
                '2a78000441fa00a421c8000847fa011649fa00fe45fa00e4274c009037'
                . '7cffff012641ec00042888294c00082c7c001fff70243c12345678224a'
                . '70054eadff58bdcb6662b5d4665eb5ec000866580c821234567866504a'
                . '86674c0839000500dff01d674224bc00200000224a70054eadff520c86'
                . '00000002662c41ec0004b1d46624b9ec0008661e0c6bffff012666160c'
                . '8212345678660e0839000500dff01d6604702a4e7570ff4e754a866626'
                . '0839000600dff01c67400c82000000056638b1fc00200000663041eb00'
                . '902c4b7c01508f4e730839000600dff01c661a0c940020000066124a2b'
                . '0126660c41ec000428887c02508f4e734afc',
            ) . str_repeat("\0", 338);
            $guest = $machine->startHunk(self::codeHunk($code), 'interrupt server chain recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInterruptServerRegistrationReturnsItsListRegistersAndFlags(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first node is above 64 KiB, so its address contributes the upper
            // half of D0 when the second server follows it in the chain.
            $code = pack(
                'H*',
                '2c78000447fa013049fa01422a6e009041fa0120274800122948001237'
                . '7c02020008397c02fb0008243c123456782a0f224b70054eaeff582440'
                . '4eaefdf00c4000104e71660000e8b5fc00008020660000de0c81000000'
                . '02660000d4b1cd660000ceb3cb660000c8b7d5660000c2224c203caabc'
                . '00054eaeff5824404eaefdf00c4000104e71660000a6260b0283ffff00'
                . '00008300008020b5c3660000920c81aabc00fb66000088b1cb66000082'
                . 'b3cc667cb9d36678224c70054eaeff5224404eaefdf00c4000104e7166'
                . '62b4fc003c665cb28d6658b1cd6654b3cb66500839000500dff01d6746'
                . '224b70054eaeff5224404eaefdf00c4000104e716630b4fc003c662a0c'
                . '81000000206622b1cd661eb3cd661a0c82123456786612ba8f660e0839'
                . '000500dff01d6604702a4e7570ff4e7570004e75',
            ) . str_repeat("\0", 44);
            $guest = $machine->startHunk(self::codeHunk($code), 'interrupt server insertion and removal registers', stackSize: 0x10000);
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAddIntServerDeliversPendingInterruptBeforeRestoringD2(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A raw autovector handler checks the interrupted registers, user stack and SR.
            $code = pack(
                'H*',
                '2c78000441fa005221c8006c47fa00a249fa00a041fa00962948001239'
                . '7c020300082a6e009033fc802000dff09c243c123456782a0f7005224c'
                . '4eaeff580c13000166100c82123456786608ba8f6604702a4e7570ff4e'
                . '750c820000000566420c8000008020663a0c81000000036632b1cd662e'
                . 'b3cc662a48e708204e6a0c92123456786618508aba8a6612382f000802'
                . '44001f0c440018660416bc00014cdf041033fc002000dff09c4e737000'
                . '4e75',
            ) . str_repeat("\0", 24);
            $guest = $machine->startHunk(self::codeHunk($code), 'pending interrupt during AddIntServer');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInterruptRegistersDriveVectorsAndPriorityOrderedServerChains(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 256);
            // A direct handler acknowledges its own request and jumps through ExitIntr. A
            // shared chain stops at the first claiming server and acknowledges its own source.
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000005200000011'
                . '000003e9000000522c78000449f90000000041f9000000422948000e'
                . '41fa00ec29480012224c70014eaeff5e4a80660000d6b9ee00686600'
                . '00ce33fc800200dff09a33fc800200dff09c0c390003000000426600'
                . '00b293c970014eaeff5eb08c660000a40caeffffffff006066000098'
                . '49f9000000164bf90000002c41f9000000422948000e2b48000e41fa'
                . '00ae2948001241fa00922b4800121b7c000a0009224c70054eaeff58'
                . '224d70054eaeff5842390000004233fc802000dff09c0c3900020000'
                . '0042663e33fc802000dff09c0c39000400000042662c224d70054eae'
                . 'ff52224c70054eaeff52303900dff01c080000056610303900dff01e'
                . '08000005660470004e7570ff4e75b1fc00dff0006636080100016730'
                . '12bc0003317c0002009c4e754e714a11660812bc000170004e7512bc'
                . '000470014e750c110001660812bc000270004e7512bc00ff70014e75'
                . '000003f7000900010006000c0046006a0070007600aa00ba00cc0000'
                . '000003f2000003eb00000011000003f2',
            );
            $guest = $machine->startHunk($program, 'interrupt vector and server chain');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInterruptServerFollowsTheLiveCursorAndRestoresA2FromItsStack(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first server replaces its saved A2 and advances the live cursor past the second server.
            $code = pack(
                'H*',
                '2c78000449fa00d643fa00d441fa00562348001270054eaeff5843fa00'
                . 'd841fa008c2348001270054eaeff5843fa00dc41fa0082234800127005'
                . '4eaeff58266e0090247c5566778833fc802000dff09c70001014b5fc10'
                . '20304067060680000000644e75673e41fa0076b5c8663641fa0084b088'
                . '662eb7ef000466280caf556677880008661e43eeffdcb3ef000c66142f'
                . '7c1020304000082448223c1234567870004e7518bc000170014e7518bc'
                . '000270014e7541fa0054b5c8661841eb0004b08866100c811234567866'
                . '0818bc002a70014e7518bc000370014e7500000000000000000000021e'
                . '0000000000000000000000000000000000000000021400000000000000'
                . '00000000000000000000000000020a000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'live interrupt server frame');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInterruptServerAcknowledgesTheLiveChainRequestMask(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Leave the request pending on the first invocation by changing the chain's mask.
            $code = pack(
                'H*',
                '2c78000449fa003c43fa003a41fa001e2348001270054eaeff58266e00'
                . '9033fc802000dff09c700010144e755214426b000e0c1400026606377c'
                . '0020000e70014e75000000000000000000000200000000000000000000'
                . '000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'interrupt server request mask');

            $exec->run();

            self::assertSame(2, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDirectInterruptReplacesOnlyTheLowWordOfD1(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The DSKBLK handler checks that the active request word leaves D1's high word intact.
            $code = pack(
                'H*',
                '2c78000447fa004c43fa004a41fa00282348001270014eaeff5e33fc'
                . '800200dff09a223ca1b2c3d433fc800200dff09c700010134e7533fc'
                . '000200dff09c0c81a1b20002660616bc002a4e7516bc00014e750000'
                . '00000000000000000200000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'direct interrupt D1 word');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0x8500], 'both audio channels pending')]
    #[TestWith([0x8100], 'second request posted during the first handler')]
    public function testGuestAudioInterruptServicesPendingChannelsInOneFrame(int $initialRequest): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AUD3 sees the refreshed request word and the live D1 high word from AUD1.
            // The patched ExitIntr records how many times the pair leaves the dispatcher.
            $code = pack(
                'H*',
                '2c78000447fa00a8224e307cffdc45fa0094200a4eaefe5c45fa0096'
                . '248043fa009441fa003c2348001270084eaeff5e43fa009841fa004a'
                . '23480012700a4eaeff5e33fc850000dff09a33fc' . sprintf('%04x', $initialRequest) . '00dff09c7000'
                . '1013c0fc000ad02b00014e755213223cabcd00002c7c1234567833fc'
                . '010000dff09c33fc840000dff09c4e7533fc040000dff09c0c81abcd'
                . '04006610bdf80004660a0c130001660452134e755a134e75522b0001'
                . '2f3a00064e7500000000000000000000000000000200000000000000'
                . '00000000000000000000000000000200000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'level-four audio interrupt frame');

            $exec->run();

            self::assertSame(21, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExitIntrRecoversTheTaskNestingReadThroughTheStackedExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Replace the ExecBase saved by the interrupt dispatcher. The
            // fault handler repairs A6 after ExitIntr has consumed its slot.
            $code = pack(
                'H*',
                '2c78000441fa007621c80008224e307cffdc45fa005c200a4eaefe5c'
                . '41fa0082208041fa004043fa007e2348001270014eaeff5e33fc8002'
                . '00dff09a702a33fc800200dff09c0c800000002a6612bdf80004660c'
                . '41fa004e0c10000166024e7570ff4e7533fc000200dff09c70fe4e75'
                . '2ebc001ffed92f3a00284e75bdfc001ffed9661a0caf0000002a000e'
                . '661041fa001410bc00012c780004508f4e734afc',
            ) . str_repeat("\0", 28);
            $guest = $machine->startHunk(self::codeHunk($code), 'ExitIntr live ExecBase recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInterruptReturnsThroughPatchedExitIntr(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The direct handler acknowledges the interrupt, clobbers D0 and D1, and returns.
            // The ExitIntr patch checks the saved registers on the stack before chaining.
            $code = pack(
                'H*',
                '2c780004224e307cffdc45fa0064200a4eaefe5c45fa007e248043fa007e'
                . '41fa00422348001270014eaeff5e33fc800200dff09a702a721533fc8002'
                . '00dff09c0c800000002a66160c8100000015660e41fa00460c1000016604'
                . '70004e7570ff4e7533fc000200dff09c70ff72ff4e75bdd7661a0caf0000'
                . '002a000466100caf000000150008660641fa000e52102f3a00044e750000'
                . '0000000000000000000000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'patched interrupt exit');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0xC000, 1], 'interrupt requests scheduling with expired quantum')]
    #[TestWith([0x4000, 0], 'interrupt leaves scheduling attention clear')]
    public function testGuestInterruptExitHonoursSchedulingAttentionForAnExpiredQuantum(int $flags, int $expected): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The direct handler sets SysFlags and acknowledges the interrupt. The
            // interrupted task can see the peer's store only if it was rescheduled.
            $code = pack(
                'H*',
                '2c78000443fa003641fa00222348001270014eaeff5e33fc800200df'
                . 'f09a33fc800200dff09c303805004e75006e' . sprintf('%04x', $flags) . '012433fc000200df'
                . 'f09c4e75',
            ) . str_repeat("\0", 22);
            $interrupted = $machine->startHunk(self::codeHunk($code), 'interrupt requests scheduling');
            $peer = $machine->startHunk(self::codeHunk(pack('n*', 0x31FC, 1, 0x500, 0x702A, 0x4E75)), 'interrupted task peer');
            $exec->run();

            self::assertSame($expected, $machine->exitCode($interrupted));
            self::assertSame(42, $machine->exitCode($peer));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, true, 1], 'ready peer with interrupt nesting only')]
    #[TestWith([true, true, 0], 'ready peer while task switching is forbidden')]
    #[TestWith([false, false, 0], 'no ready peer')]
    public function testGuestExitIntrUsesTaskNestingAfterDirectlyEnablingTheInterruptMaster(bool $forbid, bool $readyPeer, int $expected): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The handler sets scheduling attention and quantum expiry. Interrupt
            // nesting stays at zero, even when the master bit is reopened directly.
            $code = pack(
                'H*',
                '2c78000443fa006a41fa00562348001270014eaeff5e33fc800200df'
                . 'f09a4eaeff88' . ($forbid ? '4eaeff7c' : '4e714e71') . '33fc800200dff09c33fcc00000dff09a4a2e'
                . '01266620700030380500670c0839000600dff01c660e4e7508390006'
                . '00dff01c67024e7570ff4e75006ec000012433fc000200dff09c4e75',
            ) . str_repeat("\0", 22);
            $interrupted = $machine->startHunk(self::codeHunk($code), 'ExitIntr with IDNestCnt still zero');
            $peer = $readyPeer
                ? $machine->startHunk(self::codeHunk(pack('n*', 0x31FC, 1, 0x500, 0x702A, 0x4E75)), 'ExitIntr peer')
                : null;
            $exec->run();

            self::assertSame($expected, $machine->exitCode($interrupted));
            if ($peer !== null) {
                self::assertSame(42, $machine->exitCode($peer));
            }
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0, 1], 'no scheduling attention')]
    #[TestWith([0x8000, 42], 'scheduling attention opens the supervisor priority window')]
    public function testGuestExitIntrDrainsLowerPrioritiesBeforeRescheduling(int $flags, int $expected): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AUD1 can request scheduling. BLIT then runs before the raw level-one handler.
            // The raw handler checks the interrupted SR and the D0 that BLIT restored.
            $code = pack(
                'H*',
                '2c78000447fa00a443fa00a241fa00422348001270084eaeff5e43fa'
                . '00a641fa00462348001270064eaeff5e41fa004821c80064203c5566'
                . '778833fc814200dff09a33fc814200dff09c700010134e75006e' . sprintf('%04x', $flags)
                . '0124203c1122334433fc010000dff09c4e75203c99aabbcc33fc0040'
                . '00dff09c4e7533fc000200dff09c0c170020660e0c80112233446618'
                . '16bc002a4e734a17660e0c8055667788660616bc00014e7316bc0002'
                . '4e730000000000000000000002000000000000000000000000000000'
                . '0000000000000200000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'interrupt exit priority window');

            $exec->run();

            self::assertSame($expected, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInterruptDefersReschedulingUntilReturningToUserMode(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The higher-priority observer waits until the interrupt signals it, then writes $500.
            $observerCode = pack('H*', '2c780004701048404eaefec211fc0001050070004e75');
            $observer = $machine->startHunk(self::codeHunk($observerCode), 'interrupt observer', priority: 1);
            // Supervisor code triggers the interrupt and samples $500 before its own RTE.
            $code = pack(
                'H*',
                '2c78000443fa00664eaefeda4a80673643fa006e2340000e41fa00402348'
                . '001270014eaeff5e33fc800200dff09a4bfa001a4eaeffe24a80660c0c38'
                . '00010500660470004e7570ff4e7533fc800200dff09c7000103805004e73'
                . '33fc000200dff09c701048404eaefebc4e75696e74657272757074206f62'
                . '736572766572000000000000000000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'interrupt in Supervisor');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertSame(0, $machine->exitCode($observer));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCanSleepWithInterruptsDisabledAndBeWokenByAPendingSoftInterrupt(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Disable, post a software interrupt, then Wait. The interrupt signals
            // the sleeping task, whose original disable count is restored on wake-up.
            $code = pack(
                'H*',
                '2c78000493c94eaefeda43fa004e2340000e41fa003c234800124eaeff88'
                . '43fa003a4eaeff4c701048404eaefec20c800010000066164a2e01266610'
                . '4eaeff820c2e00ff0126660470004e7570ff4e75701048404eaefebc4e75',
            ) . str_repeat("\0", 22);
            $guest = $machine->startHunk(self::codeHunk($code), 'wait with an interrupt pending');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testGuestDispatchServicesAnInterruptPendingAfterSelfRemoval(bool $hasReadyPeer): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Publish the waiting task's address, then return the nesting bytes sampled by the interrupt.
            $waiter = pack('H*', '2c78000421ee01140500701048404eaefec27000303805044e75');
            $waiting = $machine->startHunk(self::codeHunk($waiter), 'interrupt waiter');
            $exec->run();
            self::assertSame(TaskState::Waiting, $waiting->state);

            // Install the level-one vector, Disable and Forbid, request the interrupt and call RemTask(NULL).
            // The handler records the live nesting and ThisTask, then signals the waiter.
            $remover = pack(
                'H*',
                '2c78000443fa005241fa002c2348001270014eaeff5e33fc800200df'
                . 'f09a4eaeff884eaeff7c33fc800200dff09c93c94eaefee04afc33fc'
                . '000200dff09c31ee0126050421ee0114050822780500701048404eae'
                . 'febc4e75',
            ) . str_repeat("\0", 22);
            $removed = $machine->startHunk(self::codeHunk($remover), 'self removal with a pending interrupt', priority: 1);
            $peer = $hasReadyPeer ? $machine->startHunk(
                self::codeHunk(pack('H*', '2c780004202e0114b0b805086604702a4e7570ff4e75')),
                'verify the interrupt ran in the incoming task context',
            ) : null;
            $exec->run();

            self::assertSame(TaskState::Removed, $removed->state);
            self::assertSame(0xFFFF, $machine->exitCode($waiting));
            if ($peer !== null) {
                self::assertSame(42, $machine->exitCode($peer));
            }
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestLevelOneHardwareInterruptPreemptsASoftwareInterruptCallback(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The soft interrupt posts DSKBLK and reads the marker written by its hardware handler.
            $code = pack(
                'H*',
                '2c78000447fa005843fa005641fa00442348001270014eaeff5e33fc'
                . '800200dff09a43fa005241fa0010234800124eaeff4c700010134e75'
                . '33fc800200dff09c0c130001660616bc002a4e7516bc000c4e755213'
                . '33fc000200dff09c4e75000000000000000000000200000000000000'
                . '00000000000000000000000000000200000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'hardware preempts soft interrupt');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSoftInterruptMasksItsSourceWhileDrainingTheQueue(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first callback requeues itself. The source stays masked through both
            // callbacks and is enabled after the outer dispatch returns.
            $code = pack(
                'H*',
                '2c78000447fa005e43fa005c41fa001e234800124eaeff4c08390002'
                . '00dff01d6706700010134e7570ff4e750839000200dff01d66284a13'
                . '661816bc000a43fa00264eaeff4c0c13000a661216bc000b4e750c13'
                . '000b660616bc002a4e7516bc00014e75000000000000000000000200'
                . '000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'requeue a software interrupt without nesting');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSoftwareInterruptExitLeavesTheCompletedQueueScanRegisters(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched ExitIntr sees the exhausted scan cursor and counter,
            // and the flags from re-enabling the software interrupt source.
            $code = pack(
                'H*',
                '2c78000447fa005e224e307cffdc45fa0032200a4eaefe5c45fa004c'
                . '248043fa004a41fa0010234800124eaeff4c700010134e75203c3333'
                . '3333207c444444444e756a160c800000ffff660e43ee01a2b1c96606'
                . '16bc002a600416bc00012f3a00064e75000000000000000000000000'
                . '00000200000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'software interrupt exit registers');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSoftInterruptsStayPendingUntilTheLastEnable(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $program = pack(
                'H*',
                '000003f30000000000000002000000000000000100000037000000'
                . '0c000003e9000000372c78000449f9000000004bf90000001641f9'
                . '0000002c2948000e2b48000e41fa00902948001241fa00942b4800'
                . '12197c00e100091b7c002100094eaeff884eaeff880c2e00010126'
                . '6662224c4eaeff4c224d4eaeff4c224d4eaeff4c0c2d000b000866'
                . '484a390000002c66404eaeff824a390000002c663470374eaeff82'
                . '0c800000003766260c2e00ff0126661e0c3900020000002c66140c'
                . '2c00020008660c0c2d00020008660470004e7570ff4e750c110001'
                . '661e12bc00024e75700072004eaeff700800000d670a4a11660612'
                . 'bc00014e7512bc00ff4e754e71000003f7000600010006000c0012'
                . '00660072009200000000000003f2000003eb0000000c000003f2',
            );
            $guest = $machine->startHunk($program, 'defer two soft interrupts');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0], 'use the nesting counter in live A6')]
    #[TestWith([1], 'repair both nesting accesses after bus faults')]
    #[TestWith([2], 'unmask after signed decrement overflow')]
    public function testGuestDisableAndEnableUseTheLiveInterruptDisableCounter(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Call the saved vectors with another ExecBase. The bus handler
            // checks that the master bit is cleared before each counter access.
            $code = pack(
                'H*',
                '2c780004244e266eff8a2a6eff8449fa00e2197c00ff012641fa00ba21c8'
                . '00082c4c7c001c3a00ca7e000c06000166062c7c00400000223c10203040'
                . '4e934eaafdf00240001f0c40001566000084bdcc667e4a2e012666780839'
                . '000600dff01c666e0c06000166082c7c00400000600c0c06000266061d7c'
                . '008001264e954eaafdf00240001f0c81102030406642bdcc663e08390006'
                . '00dff01c67340c060002671c0c40001866280c2e00ff012666200c060001'
                . '66160c0700026614600e0c400008660c0c2e007f01266604702a4e7570ff'
                . '4e750caf004001260002660c0839000600dff01c660252872c4c508f4e73',
            ) . chr($mode) . str_repeat("\0", 1 + 0x128);
            $guest = $machine->startHunk(self::codeHunk($code), 'Disable and Enable with live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestEnableHonoursALiveWriteToTheInterruptDisableCounter(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Queue an interrupt under two Disables. Clear IDNestCnt and Enable once.
            $code = pack(
                'H*',
                '2c78000443fa005441fa00402348001270014eaeff5e33fc800200df'
                . 'f09a4eaeff884eaeff8833fc800200dff09c422e01264eaeff820c2e'
                . '00ff012666087000303805004e7570ff4e7531fc002a050033fc0002'
                . '00dff09c4e75',
            ) . str_repeat("\0", 22);
            $guest = $machine->startHunk(self::codeHunk($code), 'Enable uses live IDNestCnt');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestInterruptMasterCanBeEnabledWithoutChangingTheNestingCounter(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Use the interrupt-enable register directly while IDNestCnt is zero.
            $code = pack(
                'H*',
                '2c78000443fa004e41fa003a2348001270014eaeff5e33fc800200df'
                . 'f09a4eaeff8833fc800200dff09c33fcc00000dff09a4a2e01266608'
                . '7000303805004e7570ff4e7531fc002a050033fc000200dff09c4e75',
            ) . str_repeat("\0", 22);
            $guest = $machine->startHunk(self::codeHunk($code), 'guest directly enables interrupt master');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCauseRepairsThePriorityReadAfterMarkingTheInterruptPending(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The final RAM byte holds LN_TYPE. Repair the LN_PRI read with
            // a new cursor and verify the original node type was written first.
            $code = pack(
                'H*',
                '2a7800044dfa00cc47ee01d249eb0004268c274b000845fa00a441fa'
                . '006c21c80008227c001ffff7422900084eadff4cb3ca6650b08c664c'
                . 'b1cb6648b5d36644b9d26640b7ea0004663ab5eb000866340c2a0002'
                . '0008662c4a2e01266626082e00050124671e0839000200dff01f6714'
                . '33fc000400dff09c33fcc00000dff09a702a4e7570ff4e750c800000'
                . '000b662ab3fc001ffff766220c29000b0008661a0c2e000101266612'
                . '0c2d00ff0126660ab9d36606224a508f4e734afc0000000000000000'
                . '02000000000000000000000000000000',
            ) . str_repeat("\0", 544);
            $guest = $machine->startHunk(self::codeHunk($code), 'Cause live priority recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testCauseExposesQueueRegistersBeforeDeliveringTheInterrupt(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Check the queue cursors and duplicate result under Disable. A raw level-one
            // handler then checks the live registers and the return address on the user stack.
            $code = pack(
                'H*',
                '2c78000447fa00de49fa00f04bee01d241fa008821c8006441fa00c62748001229480012'
                . '377c02070008397c020700084eaeff88224b4eaeff4c665a45ed0004b08a6652b1cd664e'
                . 'b7d5664a0c2b000b000866424a2e0126663c204b4eaeff4c66340c800000000b662cb1cb'
                . '6628b7ed000866224eaeff82224c223c123456782a0f4eaeff4c41fa005a4a106708ba8f'
                . '6604702a4e7570ff4e75b3cc6638b1cb663445ed0004b08a662c0c811234567866244e6a'
                . '41faffd0b1d2661a588aba8a661438170244001f0c440018660841fa001210bc000133fc'
                . '000400dff09c4e734e75',
            ) . str_repeat("\0", 46);
            $guest = $machine->startHunk(self::codeHunk($code), 'Cause queue registers and delivery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdRebootRemovesGuestTasksAndReinitialisesTheMachine(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $waiting = pack(
                'H*',
                '2c7800044eaefe0821fcdeadbeef050043fa001841fa00422348000a4eae'
                . 'fda870104eaefec270ff4e75000000000000000000000000000000000000'
                . '000000000000000000000000000000000000000000000000000000006775'
                . '6573742e726573657400',
            );
            $guest = $machine->startHunk(self::codeHunk($waiting), 'guest waiting for reset');
            $native = new MsgPort('native.port', action: PortAction::Ignore);
            $exec->ports->addPort($native);
            $exec->run();

            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertSame(9600, $machine->serial->baud);
            self::assertInstanceOf(SignalSemaphore::class, $exec->semaphores->findSemaphore('guest.reset'));
            $reboot = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x4EAE, 0xFD2A, 0x70FF, 0x4E75)), 'reboot', priority: 5);
            $queued = $machine->startHunk(self::codeHunk(pack('n*', 0x7029, 0x4E75)), 'cancelled before launch');
            $exec->run();

            self::assertNull($exec->findTask('guest waiting for reset'));
            self::assertSame(TaskState::Removed, $queued->state);
            self::assertNull($machine->exitCode($reboot));
            self::assertNull($machine->exitCode($queued));
            self::assertSame(0, $machine->serial->baud);
            self::assertSame($native, $exec->ports->findPort('native.port'));
            self::assertNull($exec->semaphores->findSemaphore('guest.reset'));

            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x2038, 0x500, 0x4E75)), 'fresh RAM');
            $exec->run();
            self::assertSame(0, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdRebootClearsVbrAfterRunningColdCapture(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // ColdCapture changes the saved alert timeout only if it sees the old VBR.
            $code = pack(
                'H*',
                '2c780004203c010000004bfa00264eaeffe241fa00242d48002a41ee'
                . '002270007217d05851c9fffc464030804eaefd2a4afc4e7b08014e73'
                . '4e7a08010c800100000066082d7c0000007b020e4ed5',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'restart with VBR relocated');
            $exec->run();
            self::assertSame(TaskState::Removed, $guest->state);

            // The replacement machine should have VBR zero and the timeout set by ColdCapture.
            $read = pack('H*', '2c7800044bfa00144eaeffe24a806606202e020e4e7570ff4e754e7a08014e73');
            $probe = $machine->startHunk(self::codeHunk($read), 'read VBR and timeout after restart');
            $exec->run();

            self::assertSame(123, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdRebootCallsTheCurrentCacheControlAndSupervisorVectors(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // CacheControl validates the arguments and that interrupts are
            // disabled. Supervisor sees its result before chaining to the restart.
            $code = pack(
                'H*',
                '2c780004286effe441fa00162d48fd7a41fa00362d48ffe44eaefd2a70'
                . 'ff4e756a224a80661e0c81ffffffff6616303900dff01c0800000e660a'
                . '70434eaefdfc70444e7570004e750c8000000044660a200d670670534e'
                . 'aefdfc4ed4',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'ColdReboot vector hooks');
            $exec->run();

            self::assertSame('CS', $machine->serial->drain());
            self::assertNull($machine->exitCode($guest));
            self::assertNull($exec->findTask('ColdReboot vector hooks'));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdRebootRecoversTheRestartStackWrite(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched CacheControl returns with a user stack just beyond RAM.
            // The bus handler reports the fault, then repairs USP so the
            // restart push can complete.
            $code = pack(
                'H*',
                '2c78000441fa00142d48fd7a41fa001621c800084eaefd2a4afc205f'
                . '2e7c002000044ed070584eaefdfc207c001ffff04e60508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'restart stack recovery');
            $exec->run();

            self::assertSame(TaskState::Removed, $guest->state);
            self::assertNull($machine->exitCode($guest));
            self::assertSame('X', $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdRebootRecoversTheCacheControlCallPush(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Enter ColdReboot with a user stack beyond RAM. The first guest
            // JSR faults while saving CacheControl's return address.
            $code = pack(
                'H*',
                '2c78000441fa001021c800082e7c002000044eeefd2a70434eaefdfc'
                . '207c001ffff04e60508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'cache reset stack recovery');
            $exec->run();

            self::assertSame(TaskState::Removed, $guest->state);
            self::assertNull($machine->exitCode($guest));
            self::assertSame('C', $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith(['', 123], 'matching ExecBase')]
    #[TestWith(['3d7c00010022', 540], 'invalid static checksum')]
    #[TestWith(['42ae0026', 540], 'invalid address complement')]
    #[TestWith(['3d7c00270014', 540], 'different Exec version')]
    public function testColdRebootOnlyRestoresTheAlertTimeoutFromAValidMatchingExecBase(string $change, int $timeout): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack('H*', '2c7800042d7c0000007b020e' . $change . '4eaefd2a70ff4e75');
            $guest = $machine->startHunk(self::codeHunk($code), 'set timeout and restart');
            $exec->run();
            self::assertNull($machine->exitCode($guest));

            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x020E, 0x4E75)), 'read reboot timeout');
            $exec->run();

            self::assertSame($timeout, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, false, 123], 'ColdReboot')]
    #[TestWith([true, false, 123], 'fatal Alert')]
    #[TestWith([false, true, 540], 'invalid old checksum')]
    public function testGuestColdCaptureRunsOnceBeforeRestartCollectsTheAlertTimeout(bool $alert, bool $badChecksum, int $timeout): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Install ColdCapture and update the static checksum. The callback
            // changes the timeout only after it sees its own field cleared.
            $code = pack(
                'H*',
                '2c78000441fa00262d48002a41ee002270007217d05851c9fffc'
                . ($badChecksum ? '4e71' : '4640') . '30802e3c80000002'
                . ($alert ? '4eaeff94' : '4eaefd2a')
                . '70ff4e754aae002a66082d7c0000007b020e4ed5',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'ColdCapture installer');
            $exec->run();
            self::assertNull($machine->exitCode($guest));

            $readTimeout = pack('H*', '2c7800044aae002a6606202e020e4e7570ff4e75');
            $probe = $machine->startHunk(self::codeHunk($readTimeout), 'read timeout after ColdCapture');
            $readAlert = self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x0202, 0x4E75));
            $lastAlert = $machine->startHunk($readAlert, 'read alert after ColdCapture');
            $exec->run();

            self::assertSame($timeout, $machine->exitCode($probe));
            self::assertSame($alert ? 0x80000002 - 0x100000000 : -1, $machine->exitCode($lastAlert));
        } finally {
            $exec->shutdown();
        }
    }

    public function testBootInitCodeResumesARedirectedResidentTableRead(): void
    {
        $exec = new Exec();
        try {
            // The first resident redirects A2. Its bus-error handler repairs the
            // next table read and records that guest execution resumed.
            $rom = pack(
                'H*',
                '4afc00f0000000f0004c0201080000f0004000f0004000f0001a21fc00f0'
                . '00300008247c00400000700111c01fa84e75246e012c588a702a11c01fa8'
                . '508f4e73626f6f742e6661756c740000',
            );
            $machine = $this->machine($exec, romImages: [0xF00000 => $rom]);
            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x7000, 0x1038, 0x1FA8, 0x4E75)), 'boot scan recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSingleTaskResidentsSeeNoCurrentTaskBeforeColdStart(): void
    {
        $exec = new Exec();
        try {
            // The first resident checks supervisor mode, ThisTask, FindTask and
            // allocation. The cold-start resident then checks the normal task view.
            $rom = pack(
                'H*',
                '4afc00f0000000f000740228000000f000620000000000f0001a72004e'
                . 'aeff70024027000c402700662e4aae0114662893c94eaefeda4a80661e'
                . '701072004eaeff3a4a806712224070104eaeff2e2d7c0000007b020e4e'
                . '752d7c000003e7020e4e7573696e676c652d7461736b2d70726f626500'
                . '4afc00f0007400f000c20128000000f000b20000000000f0008e0cae00'
                . '00007b020e66c0242e011467ba93c94eaefedab08266b02d7c000000ea'
                . '020e4e75636f6c642d7461736b2d70726f626500',
            );
            $machine = $this->machine($exec, instructionsPerBatch: 3, romImages: [0xF00000 => $rom]);
            $code = pack('n*', 0x2C78, 4, 0x202E, 0x020E, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($code), 'read single-task boot result');
            $exec->run();

            self::assertSame(234, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestStartupSumsExecThroughTheVectorPatchedByASingleTaskResident(): void
    {
        $exec = new Exec();
        try {
            // The initializer sees the changed bit, then patches SumLibrary.
            // Its hook verifies the ExecBase argument before task startup.
            $rom = pack(
                'H*',
                '4afc00f0000000f0005d0228000000f000540000000000f0001a0c2e00'
                . '06000e662821eefe581c4041fa00082d48fe584e75b3ce66144aae0114'
                . '660e2d7c0000007b020e20781c404ed02d7c000003e7020e4e75626f6f'
                . '742d73756d00',
            );
            $machine = $this->machine($exec, instructionsPerBatch: 3, romImages: [0xF00000 => $rom]);
            $code = pack('n*', 0x2C78, 4, 0x202E, 0x020E, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($code), 'read startup library checksum hook result');
            $exec->run();

            self::assertSame(123, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestColdStartCallsInitCodeThroughTheVectorPatchedByASingleTaskResident(): void
    {
        $exec = new Exec();
        try {
            // The single-task resident replaces InitCode. Its hook checks the
            // cold-start arguments and that a guest task is now visible.
            $rom = pack(
                'H*',
                '4afc00f0000000f000580228000000f0004a0000000000f0001a41fa00'
                . '082d48ffba4e750c800000000166144a8166104aae0114670a2d7c0000'
                . '007b020e4e752d7c000003e7020e4e75696e6974636f64652d686f6f6b'
                . '00',
            );
            $machine = $this->machine($exec, instructionsPerBatch: 3, romImages: [0xF00000 => $rom]);
            $code = pack('n*', 0x2C78, 4, 0x202E, 0x020E, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($code), 'read patched cold-start result');
            $exec->run();

            self::assertSame(123, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, 123], 'without residents')]
    #[TestWith([true, 234], 'before cold-start residents')]
    public function testGuestCoolCaptureRunsFromPreservedRamBeforeColdStart(bool $withResidents, int $timeout): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // CoolCapture writes 123. A cold-start resident expects that
            // value and writes 234 instead. An incorrect order leaves 999.
            $code = pack(
                'H*',
                '2c780004227c00010000203c000001004eaeff344a806742224041fa00'
                . '42706d4eaefd902d7c0001000002222d7c'
                . ($withResidents ? '00010018' : '00000000')
                . '02264eaefd9c2d40022a2d7c0001003a002e41ee002270007217d05851'
                . 'c9fffc464030804eaefd2a70ff4e750000000000000000000000000000'
                . '0001000100000000010000010020000000004afc000100200001006d01'
                . '2800000001006200000000000100442d7c0000007b020e4e750cae0000'
                . '007b020e660a2d7c000000ea020e4e752d7c000003e7020e4e75636f6f'
                . '6c2d6f7264657200',
            );
            $installer = $machine->startHunk(self::codeHunk($code), 'CoolCapture installer');
            $exec->run();
            self::assertNull($machine->exitCode($installer));

            $readTimeout = self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x020E, 0x4E75));
            $probe = $machine->startHunk($readTimeout, 'read timeout after CoolCapture');
            $exec->run();
            self::assertSame($timeout, $machine->exitCode($probe));

            $restart = self::codeHunk(pack('n*', 0x2C78, 4, 0x4EAE, 0xFD2A));
            $machine->startHunk($restart, 'restart with preserved CoolCapture');
            $exec->run();
            $probe = $machine->startHunk($readTimeout, 'read timeout after second CoolCapture');
            $exec->run();

            self::assertSame($timeout, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testRepeatedColdRebootsResetGuestMemoryAndKeepHostMemoryBounded(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $reboot = self::codeHunk(pack('n*', 0x2C78, 4, 0x4EAE, 0xFD2A));
            // Read a marker through (A0), then overwrite it before the next restart.
            $probe = self::codeHunk(pack('n*', 0x41F8, 0x500, 0x2010, 0x20BC, 0xDEAD, 0xBEEF, 0x4E75));
            $machine->startHunk($probe, 'first RAM probe');
            $exec->run();
            gc_collect_cycles();
            $before = memory_get_usage();

            for ($restart = 0; $restart < 5; ++$restart) {
                $resetter = $machine->startHunk($reboot, 'cold reboot');
                $exec->run();
                self::assertNull($machine->exitCode($resetter));

                $guest = $machine->startHunk($probe, 'fresh RAM probe');
                $exec->run();
                self::assertSame(0, $machine->exitCode($guest));
            }

            // Obsolete RAM should be released even if the cycle collector has not run.
            self::assertLessThan(2 * 1024 * 1024, memory_get_usage() - $before);
        } finally {
            $exec->shutdown();
        }
    }

    public function testRestartFromAResidentInitialiserReleasesItsAbandonedCallbacks(): void
    {
        $exec = new Exec();
        try {
            $base = 0xF00000;
            $name = "boot.reboot\0";
            $entry = $base + 26 + strlen($name);
            // Use the preserved alert timeout to request a finite number of reboots.
            $code = pack('n*', 0x0CAE, 0, 540, 0x020E, 0x6308, 0x53AE, 0x020E, 0x4EEE, 0xFD2A, 0x4E75);
            $rom = pack('nNNCCCCNNN', 0x4AFC, $base, $entry + strlen($code), 1, 1, 0, 0, $base + 26, 0, $entry) . $name . $code;
            $machine = $this->machine($exec, romImages: [$base => $rom]);
            $exec->run();
            gc_collect_cycles();
            $before = memory_get_usage();

            $starter = pack('n*', 0x2C78, 4, 0x2D7C, 0, 548, 0x020E, 0x4EEE, 0xFD2A);
            $machine->startHunk(self::codeHunk($starter), 'request resident restarts');
            $exec->run();
            $probe = pack('n*', 0x2C78, 4, 0x202E, 0x020E, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($probe), 'read remaining restarts');
            $exec->run();

            self::assertSame(540, $machine->exitCode($guest));
            self::assertLessThan(2 * 1024 * 1024, memory_get_usage() - $before);
        } finally {
            $exec->shutdown();
        }
    }

    public function testResidentRestartDiscardsBinariesWaitingForTheAbandonedBoot(): void
    {
        $exec = new Exec();
        try {
            $base = 0xF00000;
            $name = "boot.reboot\0";
            $entry = $base + 26 + strlen($name);
            // Change the retained timeout and restart once, before the queued binary can run.
            $code = pack('n*', 0x0CAE, 0, 540, 0x020E, 0x660C, 0x2D7C, 0, 539, 0x020E, 0x4EEE, 0xFD2A, 0x4E75);
            $rom = pack('nNNCCCCNNN', 0x4AFC, $base, $entry + strlen($code), 1, 1, 0, 0, $base + 26, 0, $entry) . $name . $code;
            $machine = $this->machine($exec, romImages: [$base => $rom]);
            $probe = self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x020E, 0x4E75));
            $abandoned = $machine->startHunk($probe, 'queued for the abandoned boot', priority: 10);
            $exec->run();
            $replacement = $machine->startHunk($probe, 'queued after restart');
            $exec->run();

            self::assertSame(TaskState::Removed, $abandoned->state);
            self::assertNull($machine->exitCode($abandoned));
            self::assertSame(539, $machine->exitCode($replacement));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExecBaseHasTheAddressComplement(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack('H*', '2c780004202e00264680b08e6604702a4e7570ff4e75');
            $guest = $machine->startHunk(self::codeHunk($code), 'ExecBase address complement');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestExecBaseHasTheStaticChecksum(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The sum of the words from SoftVer through ChkSum wraps to $FFFF.
            $code = pack('H*', '2c78000441ee002270007218d05851c9fffc0c40ffff6604702a4e7570ff4e75');
            $guest = $machine->startHunk(self::codeHunk($code), 'ExecBase static checksum');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith(['42ae0026'], 'incorrect complement')]
    #[TestWith(['52b80004'], 'odd ExecBase pointer')]
    public function testGuestAlertRejectsAnInvalidExecBaseBeforeCallingTheDisplayPath(string $corruptBase): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched OpenLibrary outputs B if Alert reaches it.
            $code = pack(
                'H*',
                '2c78000441fa00182d48fdda' . $corruptBase
                . '2e3c010000024eaeff9470ff4e7570424eaefdfc70004e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Alert with invalid ExecBase');
            $exec->run();

            self::assertNull($exec->findTask('Alert with invalid ExecBase'));
            self::assertNull($machine->exitCode($guest));
            self::assertSame('', $machine->serial->drain());
            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x0202, 0x4E75)), 'read LastAlert');
            $exec->run();

            self::assertSame(0x81000002 - 0x100000000, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith(['42b80004'], 'missing ExecBase')]
    #[TestWith(['42ae0026'], 'invalid ExecBase complement')]
    public function testGuestDebugRejectsAnInvalidExecBaseBeforeOpeningTheDebugger(string $damage): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Damage ExecBase and call Debug through the saved base.
            $code = pack('H*', '2c780004' . $damage . '4eaeff8e70ff4e75');
            $guest = $machine->startHunk(self::codeHunk($code), 'Debug with invalid ExecBase');
            $exec->run();

            self::assertNull($exec->findTask('Debug with invalid ExecBase'));
            self::assertNull($machine->exitCode($guest));
            self::assertSame('', $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testRecoverableAlertPublishesItsNumberBeforeTheTaskAddress(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Trace between the stores, then fault the task write. The bus
            // handler reports that the first store is still visible and repairs A0.
            $code = pack(
                'H*',
                '2c7800042d7c11223344020641fa002a21c8002441fa005221c800084bfa'
                . '00144eaeffe22e3c010000024eaeff9470ff4e75005780004e73226f0002'
                . '0c51208d662443ee0206b1c9661c0cae01000002020266120c9011223344'
                . '660a207c0040000002577fff4e73b1fc0040000066180cae010000020202'
                . '660e70464eaefdfc41ee0206508f4e734afc',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Alert recovers its task address store');
            $exec->run();

            self::assertNull($machine->exitCode($guest));
            self::assertSame('F', $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testAlertSkipsTheDisplayWhenTheGuestStackProbeIsCorrupted(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Corrupt the probe word just before the guest compares it. The
            // trace reports P. RawDoFmt would report F if display were attempted.
            $code = pack(
                'H*',
                '2c78000441fa00502d48fdf841fa002221c800244bfa00144eaeffe22e3c'
                . '010000024eaeff9470ff4e75005780004e73226f00020c51b09f661a4e6a'
                . '0c9251f0a17e661042922f0070504eaefdfc201f02577fff4e7370464eee'
                . 'fdfc',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Alert detects a corrupted stack probe');
            $exec->run();

            self::assertNull($machine->exitCode($guest));
            self::assertSame('P', $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testRecoverableAlertUsesTheCurrentRawDoFmtVectorBeforeOpeningIntuition(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched formatter outputs F. With no display library, the
            // alert still formats its message before the guest restarts.
            $code = pack(
                'H*',
                '2c78000441fa00142d48fdf82e3c010000024eaeff9470ff4e7570464e'
                . 'aefdfc70004e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Alert RawDoFmt hook');
            $exec->run();

            self::assertNull($machine->exitCode($guest));
            self::assertSame('F', $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testRecoverableAlertUsesTheSavedAndLiveGuestRegisters(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // RawDoFmt edits saved D0 and D2 on the stack, then changes live
            // D2 for TimedDisplayAlert. CloseLibrary sees the display result in A2.
            $code = pack(
                'H*',
                '2c78000441fa00582d48fdf841fa00a42d48fdda41fa00902d48fe6441'
                . 'fa007649fa03ca2948fccc203c11223344243c998877662e3c01000002'
                . '4eaeff940c805566778866140c8255443322660c0c2c00020022660470'
                . '2a4e7570ff4e750caf1122334400e466280caf9988776600cc661e0c82'
                . '0100000266162f7c5566778800e42f7c5544332200cc243c0200000370'
                . '004e750c800200000366f4197c0001002270224e75b4fc002266e4522c'
                . '002260de200c4e754ef9',
            ) . str_repeat("\0", 836) . pack('nn', 822, 34) . str_repeat("\0", 16);
            $guest = $machine->startHunk(self::codeHunk($code), 'Alert saved and live registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith(['00ff', '4000', '6704'], 'enable when the live nest is negative')]
    #[TestWith(['0000', 'c000', '6604'], 'stay disabled when the live nest is nonnegative')]
    public function testRecoverableAlertUsesTheValidatedExecBaseAndLiveInterruptNest(string $nest, string $master, string $unexpectedMaster): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Call a cached Alert while address four points to another valid
            // ExecBase. Its hooks check the task, timeout and callback ABI.
            // The patched OpenLibrary returns an unregistered display base.
            $code = pack(
                'H*',
                '2c78000449fa048247fa09d4200c468029400026297c001234560114297c00000021020e377c00000010'
                . '397c4ef9fdf641fa00a02948fdf8397c4ef9fdd841fa00be2948fdda377c4ef9fcca41fa00ca2748fccc'
                . '397c4ef9fe6241fa00e02948fe64197c' . $nest . '01267c002d7c55667788020221cc000433fc' . $master . '00dff09a'
                . '203c112233442e3c0100000244fc00104eaeff9421ce00040c8011223344662c0c860000000466240cac'
                . 'ffffffff0202661a0cae5566778802026610303900dff01c0800000e' . $unexpectedMaster . '702a4e7521ce000470ff4e75'
                . 'bdcc66000084bbfc00123456667a0c910100000266720ca900123456000466680c970000200065607c01'
                . '4e750c800000000066540c8600000001664c7c0241fa08cc20084e75b2fc0021663c0c80010000026634'
                . '0c8100000028662c0c860000000266247c03700b4e75bdcc661a41fa089cb3c86612b4fc000b660c0c86'
                . '0000000366047c044e757cff4e75',
            ) . str_repeat("\0", 2204);
            $guest = $machine->startHunk(self::codeHunk($code), 'Alert with a validated alternate ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testRecoverableAlertCallsTheGuestDisplayAndReturns(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Publish a minimal intuition.library. Its alert vector validates the number,
            // message and timeout. The caller verifies the library is closed before return.
            $code = pack(
                'H*',
                '2c780004203c00000358223c000100014eaeff3a284049ec033641fa00c0'
                . '2948000a397c03360010397c00220012397c00280014397c4ef9fffa41fa'
                . '00602948fffc397c4ef9fff441fa00562948fff6397c4ef9fcca41fa0050'
                . '2948fccc224c4eaefe742e3c12345678702a4eaeff940c800000002a6620'
                . '0c871234567866180caeffffffff0202660e41fa00620c10000266047000'
                . '4e7570ff4e75200e4e7541fa004c52104e750c801234567866e80c810000'
                . '002866e022090c810000021c66d624780004b0aa020266cc4a28000367c6'
                . '41fa001a521070014e75696e74756974696f6e2e6c696272617279000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'recoverable alert');
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0x80000003])]
    #[TestWith([0x00000003])]
    public function testUnrecoverableAlertRestartsAndPreservesTheAlertNumber(int $number): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack('n2Nn*', 0x2C78, 4, (0x2E3C << 16) | ($number >> 16), $number & 0xFFFF, 0x4EAE, 0xFF94, 0x70FF, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'unrecoverable alert');
            $exec->run();

            self::assertNull($machine->exitCode($guest));
            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x0202, 0x4E75)), 'read LastAlert');
            $exec->run();

            self::assertSame(($number | 0x80000000) - 0x100000000, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([true], 'unwritable supervisor stack')]
    #[TestWith([false], 'unwritable user stack')]
    #[TestWith([true, true], 'debugger uses the emergency stack')]
    public function testAlertPreservesTheNumberWhenItsInitialSaveFaults(bool $supervisor, bool $debug = false): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Jump because the caller cannot put a return address on this stack.
            $code = pack(
                'H*',
                $supervisor ? '2c7800044bfa00084eaeffe24afc' : '2c780004',
            ) . pack('H*', '2e3c010000022e7c004000004eeeff94');
            if ($debug) {
                $machine->serial->feed("\x7F");
            }
            $guest = $machine->startHunk(self::codeHunk($code), 'Alert with an unusable stack');
            $exec->run();
            if ($debug) {
                self::assertSame(TaskState::Waiting, $guest->state);
                self::assertSame('SAD!', $machine->serial->drain());
                $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
                self::assertInstanceOf(Memory::class, $memory);
                self::assertSame(0x01000002, $memory->readLong(0x100));
                $machine->serial->feed("\x1B");
                $exec->run();
            }
            self::assertNull($machine->exitCode($guest));

            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x0202, 0x4E75)), 'read preserved alert');
            $exec->run();
            self::assertSame(0x81000002 - 0x100000000, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testNestedAlertRestartsWithTheFirstAlertNumber(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Raise a second alert from the first alert's formatter.
            $code = pack(
                'n*', 0x2C78, 4, 0x41FA, 0x0012, 0x2D48, 0xFDF8,
                0x2E3C, 0x0100, 0x0002, 0x4EAE, 0xFF94, 0x70FF, 0x4E75,
                0x2E3C, 0x8000, 0x0003, 0x4EAE, 0xFF94, 0x4E75,
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'nested alert');
            $exec->run();
            self::assertNull($machine->exitCode($guest));

            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x0202, 0x4E75)), 'read first alert');
            $exec->run();
            self::assertSame(0x81000002 - 0x100000000, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'explicit Alert')]
    #[TestWith([true], 'unhandled CPU exception')]
    public function testLeavingTheFatalAlertDebuggerRestartsTheGuest(bool $fromCpu): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $machine->serial->feed("\x7F");
            $number = $fromCpu ? 0x80000004 : 0x80000003;
            $code = $fromCpu
                ? pack('n*', 0x2E3C, 0x1234, 0x5678, 0x4AFC)
                : pack('n*', 0x2C78, 4, 0x2E3C, 0x8000, 3, 0x4EAE, 0xFF94, 0x70FF, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'fatal debugger');
            $exec->run();

            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertSame('SAD!', $machine->serial->drain());
            $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            self::assertInstanceOf(Memory::class, $memory);
            self::assertSame($number, $memory->readLong(0x100));
            self::assertSame($memory->readLong(GuestExec::THIS_TASK), $memory->readLong(0x104));
            self::assertSame(0xFFFFFFFF, $memory->readLong(GuestExec::LAST_ALERT));
            if ($fromCpu) {
                $machine->serial->feed("\xAF\x09");
                $exec->run();
                $context = unpack('Nframe', $machine->serial->drain(), 4);
                self::assertIsArray($context);
                $frame = $context['frame'] ?? null;
                self::assertIsInt($frame);
                self::assertSame(0x12345678, $memory->readLong($frame + 44));
                self::assertSame(0x4006, $memory->readLong($frame + 82));
            }
            $machine->serial->feed("\x1B");
            $exec->run();

            self::assertNull($exec->findTask('fatal debugger'));
            self::assertNull($machine->exitCode($guest));
            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x0202, 0x4E75)), 'read fatal alert');
            $exec->run();
            self::assertSame($number - 0x100000000, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCanEnableTheSerialDebuggerAtTheNmiVector(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Advance the level-seven autovector past its default RTE, then wait.
            $code = pack('n*', 0x2C78, 4, 0x54B8, 0x007C, 0x7010, 0x4EAE, 0xFEC2, 0x702A, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'NMI debugger');
            $exec->run();
            $machine->requestInterrupt(15);
            $exec->run();

            self::assertSame("SAD\xBF", $machine->serial->drain());
            $machine->serial->feed("\x1B");
            $exec->run();

            self::assertSame(TaskState::Waiting, $guest->state);
            $exec->signal($guest, 16);
            $exec->run();
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDebuggerResetCommandRebootsTheMachine(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = self::codeHunk(pack('n*', 0x2C78, 4, 0x4EAE, 0xFF8E, 0x70FF, 0x4E75));
            $guest = $machine->startHunk($code, 'debugger reset');
            $exec->run();
            self::assertSame('SAD?', $machine->serial->drain());

            $machine->serial->feed("\xAF\x10\xFF\xFF\xFF\xFF");
            $exec->run();

            self::assertSame("\0\x10", $machine->serial->drain());
            self::assertSame(TaskState::Removed, $guest->state);
            self::assertNull($machine->exitCode($guest));
            self::assertSame(0, $machine->serial->baud);
            $machine->startHunk($code, 'fresh debugger');
            $exec->run();
            self::assertSame('SAD?', $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDebuggerSingleStepsOneInstructionAndRestoresTheTraceVector(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack('n*', 0x2C78, 4, 0x7029, 0x4EAE, 0xFF8E, 0x5280, 0x5280, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'debugger trace');
            $exec->run();
            self::assertSame('SAD?', $machine->serial->drain());
            $machine->serial->feed("\xAF\x06" . pack('N', 36));
            $exec->run();
            $response = $machine->serial->drain();
            self::assertStringStartsWith("\x00\x06\x1F\x06", $response);
            $traceVector = substr($response, 4, 4);
            self::assertNotSame("\0\0\0\0", $traceVector);
            $machine->serial->feed("\xAF\x0C\xAF\x08\x00\x00\x00\x00");
            $exec->run();

            self::assertSame("\x00\x0C\x1F\x0C" . $traceVector . "SAD?\x00\x08SAD?", $machine->serial->drain());
            self::assertSame(TaskState::Waiting, $guest->state);
            $machine->serial->feed("\xAF\x09");
            $exec->run();
            $context = unpack('Nframe', $machine->serial->drain(), 4);
            self::assertIsArray($context);
            $frame = $context['frame'] ?? null;
            self::assertIsInt($frame);
            $machine->serial->feed("\xAF\x06" . pack('N', $frame + 16));
            $exec->run();
            self::assertSame("\x00\x06\x1F\x06" . pack('N', 42) . 'SAD?', $machine->serial->drain());

            $machine->serial->feed("\xAF\x0D" . $traceVector . "\xAF\x06" . pack('N', 36) . "\xAF\x08\0\0\0\0");
            $exec->run();

            self::assertSame(
                "\x00\x0D\x1F\x0D" . $traceVector . "SAD?\x00\x06\x1F\x06" . $traceVector . "SAD?\x00\x08",
                $machine->serial->drain(),
            );
            self::assertSame(43, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, false], 'baseline user mode')]
    #[TestWith([false, true], 'baseline supervisor mode')]
    #[TestWith([true, false], 'extended user mode')]
    #[TestWith([true, true], 'extended supervisor mode')]
    public function testGuestDebugUsesTheCurrentSupervisorVectorAndRestoresSavedA5(bool $quickInterrupts, bool $supervisor): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3, quickInterrupts: $quickInterrupts);
            // Supervisor edits the saved A5 on the stack, then tail-chains
            // to the stock vector. Debug restores the edited value on exit.
            $code = pack('n*', 0x2C78, 4, 0x7C00 | (int) $supervisor) . pack(
                'H*',
                '67064eaeff6a2640286effe441fa002a2d48ffe42a7c11'
                . '2233444eaeff8ebbfc55667788660e4a866706200b4eaeff64702a4e75'
                . '70ff4e750caf11223344000466082f7c5566778800044ed4',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Debug current Supervisor vector');
            $machine->serial->feed("\x1B");
            $exec->run();

            self::assertSame('SAD?', $machine->serial->drain());
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDebugRecoversTheSavedA5StackWrite(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Enter Debug with USP beyond RAM. The bus handler reports the
            // fault and repairs USP before the A5 save is retried.
            $code = pack(
                'H*',
                '2c78000441fa001621c8000821cf0500702a2e7c002000044eeeff8e'
                . '70424eaefdfc207805004e60508f702a4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Debug stack recovery');
            $exec->run();

            self::assertSame('BSAD?', $machine->serial->drain());
            self::assertSame(TaskState::Waiting, $guest->state);
            $machine->serial->feed("\x1B");
            $exec->run();
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDebugRecoversTheSavedA5StackRead(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched Supervisor returns with USP beyond RAM. The bus
            // handler repairs the stack before Debug restores the saved A5.
            $code = pack(
                'H*',
                '2c78000421cf050041fa00162d48ffe441fa001821c80008702a4eae'
                . 'ff8e4e75205f2e7c002000044ed070524eaefdfc2078050051884e60'
                . '508f702a4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Debug restore recovery');
            $exec->run();
            self::assertSame('RSAD?', $machine->serial->drain());
            self::assertSame(TaskState::Waiting, $guest->state);
            $machine->serial->feed("\x1B");
            $exec->run();
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDebuggerEmitsHeartbeatsAndLeavesAfterSerialInactivity(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack('n*', 0x2C78, 4, 0x702A, 0x4EAE, 0xFF8E, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'debugger timeout');
            $exec->run();
            self::assertSame('SAD?', $machine->serial->drain());
            self::assertSame(TaskState::Waiting, $guest->state);

            $machine->serial->advanceTime(2000);
            $exec->run();
            self::assertSame('SAD?', $machine->serial->drain());
            self::assertSame(TaskState::Waiting, $guest->state);

            $machine->serial->advanceTime(18000);
            $exec->run();

            self::assertSame(str_repeat('SAD?', 8), $machine->serial->drain());
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'command after marker')]
    #[TestWith([true], 'marker after stray byte')]
    public function testGuestDebuggerGivesTheNextSerialByteAFreshTimeout(bool $strayByte): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack('n*', 0x2C78, 4, 0x4EAE, 0xFF8E, 0x702A, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'debugger serial byte timeout');
            $exec->run();
            self::assertSame('SAD?', $machine->serial->drain());

            $machine->serial->advanceTime(1900);
            $machine->serial->feed($strayByte ? "\x01" : "\xAF");
            $exec->run();
            $machine->serial->advanceTime(200);
            $exec->run();
            self::assertSame('', $machine->serial->drain());

            $machine->serial->feed($strayByte ? "\xAF\x09\x1B" : "\x09\x1B");
            $exec->run();

            $response = $machine->serial->drain();
            self::assertSame("\x00\x09\x1F\x09", substr($response, 0, 4));
            self::assertSame('SAD?', substr($response, 8));
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDebuggerExchangesFramesAndResumesWithEditedRegisters(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000000d00000001'
                . '000003e90000000d2c78000445fa002270004eaeff8e0c800000002a'
                . '660e0c39006300000000660470004e7570ff4e7513fc006300000000'
                . '4e754e71000003f700020001001a002c00000000000003f2000003eb'
                . '00000001000003f2',
            );
            $guest = $machine->startHunk($program, 'serial debugger');
            $exec->run();
            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertSame('SAD?', $machine->serial->drain());

            $machine->serial->feed("\xAF\x09");
            $exec->run();
            $response = $machine->serial->drain();
            self::assertSame("\x00\x09\x1F\x09", substr($response, 0, 4));
            self::assertSame('SAD?', substr($response, 8));
            $values = unpack('Nframe', $response, 4);
            self::assertIsArray($values);
            $frame = $values['frame'] ?? null;
            self::assertIsInt($frame);

            $machine->serial->feed("\xAF\x06" . pack('N', $frame + 56)); // Saved A2.
            $exec->run();
            $response = $machine->serial->drain();
            self::assertSame("\x00\x06\x1F\x06", substr($response, 0, 4));
            self::assertSame('SAD?', substr($response, 8));
            $entry = substr($response, 4, 4);

            $machine->serial->feed(
                "\xAF\x01" . pack('N', $frame + 19) . "\x2A" // Low byte of saved D0.
                . "\xAF\x07" . $entry
                . "\xAF\x08\x00\x00\x00\x00",
            );
            $exec->run();

            self::assertSame("\x00\x01\x1F\x01SAD?\x00\x07\x1F\x07SAD?\x00\x08", $machine->serial->drain());
            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 1|2|3|14 $command */
    #[TestWith([0x01, '!'], 'byte')]
    #[TestWith([0x02, '!W'], 'word')]
    #[TestWith([0x03, '!LNG'], 'long')]
    #[TestWith([0x0E, '!array'], 'array')]
    public function testGuestDebuggerFlushesMemoryWritesBeforeAcknowledgingCompletion(int $command, string $payload): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The patched CacheClearU emits C only after the new byte is visible.
            $code = pack(
                'H*',
                '2c78000441fa001e2d48fd8642381c404eaeff8e0c3800211c40660470'
                . '2a4e7570ff4e750c3800211c4066f470434eaefdfc4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Debug write cache flush');
            $exec->run();
            self::assertSame('SAD?', $machine->serial->drain());

            $header = "\xAF" . chr($command) . pack('N', 0x1C40);
            $ack = "\0" . chr($command);
            if ($command === 0x0E) {
                $machine->serial->feed($header . pack('N', strlen($payload)));
                $exec->run();
                self::assertSame($ack, $machine->serial->drain());
                $header = $ack = '';
            }
            $machine->serial->feed($header . $payload . "\x1B");
            $exec->run();

            self::assertSame($ack . "C\x1F" . chr($command) . 'SAD?', $machine->serial->drain());
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawSerialHonoursFlowControlAndCallsThePatchedDebugVector(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000001e00000001'
                . '000003e90000001e2c7800044eaefe084eaefe020c8000000041664a'
                . '224e307cff8e45fa0046200a4eaefe5c280070424eaefdfc0c390001'
                . '0000000066284eaefe020c80ffffffff661c70004eaefdfc700a4eae'
                . 'fdfc224e307cff8e20044eaefe5c70004e7570ff4e754a8066085239'
                . '000000004e7513fc00ff000000004e75000003f70003000100300068'
                . '00720000000003f2000003eb00000001000003f2',
            );
            $guest = $machine->startHunk($program, 'raw serial');
            $machine->serial->feed("\xC1\x13");
            $exec->run();
            self::assertSame(9600, $machine->serial->baud);
            self::assertSame(TaskState::Waiting, $guest->state);
            self::assertSame('B', $machine->serial->drain());
            $exec->signal($guest, 1 << 20);
            self::assertSame(TaskState::Waiting, $guest->state);

            $machine->serial->feed("\x13\x7F");
            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertSame("\r\n", $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawPutCharExposesTheDebugReturnAndSavedNewline(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Debug sees the caller's return address for an ordinary byte.
            // While sending CR, it sees an internal return and can edit the LF.
            $code = pack(
                'H*',
                '2c78000441fa002a2d48ff9047fa004e70414eaefdfc0c130001661070'
                . '0a4eaefdfc0c1300026604702a4e7570ff4e754a8066264a13660a41fa'
                . 'ffdcb1d7661a601641faffdeb1d767100c6f000a000466083f7c002100'
                . '0452134e750000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawPutChar Debug stack');
            $machine->serial->feed("\x7F\x7F");
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame("A\r!", $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawPutCharResumesSavingNewlineAfterAStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Enter with an unmapped user stack. The handler restores the
            // return slot before RawPutChar saves and emits the newline.
            $code = pack(
                'H*',
                '2c78000441fa001c21c80008487a00102a4f2e7c00400000700a4eeefdfc'
                . '702a4e754e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawPutChar stack save recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame("\r\n", $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawPutCharResumesRestoringNewlineAfterAStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Debug returns with an unmapped user stack. The handler restores
            // the saved newline pointer before the guest retries its read.
            $code = pack(
                'H*',
                '2c78000441fa002421c8000841fa00102d48ff90700a4eaefdfc702a4e75'
                . '225f204f2e7c004000004ed14e60508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawPutChar stack restore recovery');
            $machine->serial->feed("\x7F");
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame("\r\n", $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawSerialReportsIdleStatusAndAcknowledgesOnlyReceivedBytes(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Initialisation preserves D1 and a pending receive request. A
            // successful read acknowledges it, but a subsequent empty poll
            // retains the idle status, the received frame and the new request.
            $code = pack(
                'H*',
                '2c780004223c1122334444fc001f33fc880000dff09c44fc001f4eaefe08'
                . '4eaefdf00c800000001066740c8111223344666c343900dff01e0802000b'
                . '67604eaefe020c800000004266540c8100000042664c343900dff01e0802'
                . '000b664033fc880000dff09c223c5566778844fc00104eaefe0220404eae'
                . 'fdf0b0fcffff661e0c40001466180c81556639c26610343900dff01e0802'
                . '000b6704702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Raw serial idle status and receive request');
            $machine->serial->feed("\xC2");
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(9600, $machine->serial->baud);
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawPutCharResumesAnOrdinaryByteSaveBeforeTransmitting(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A non-newline character still saves the low word on the user
            // stack. The handler repairs that instruction, never a later RTS.
            $code = pack(
                'H*',
                '2c78000441fa003a21c80008487a001a2a4f2e7c004000007c00203c1234'
                . '00c144fc001f4eeefdfc0c8600000001660c0c80ffffffff6604702a4e75'
                . '70ff4e750c6f3f000006660852864e65508f4e734afc',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawPutChar ordinary stack save recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame("\xC1", $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawPutCharUsesTheLiveDebugVectorAndCarriageReturnFrame(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The alternate Debug hook observes the CR subroutine's live
            // frame, changes the saved LF and publishes D6 on return.
            $code = pack(
                'H*',
                '2a7800044dfa004e4dee007241fa00243d7c4ef9ff8e2d48ff907c00700a'
                . '4eadfdfc0c860000002a6604702a4e7570ff4e750c6f000a0004661841fa'
                . 'ffe6b1d76710b1ef0006660a3f7c002100047c2a4e754afc',
            ) . str_repeat("\0", 114);
            $guest = $machine->startHunk(self::codeHunk($code), 'RawPutChar live Debug frame');
            $machine->serial->feed("\x7F");
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame("\r!", $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawSerialReportsTheReadRegistersAndConditionCodes(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Initialise with all condition codes set, then read a high-bit
            // byte and transmit while a NUL is pending. Finish with an empty read.
            $code = pack(
                'H*',
                '2c780004203c1122334444fc001f4eaefe084eaefdf00c801122001066'
                . '44223c556677884eaefe020c800000004266320c8100000042662a7058'
                . '44fc00104eaefdfc6a1e641c4a8066184a8166144eaefe02660e6b0c0c'
                . '80ffffffff6604702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'raw serial return registers');
            $machine->serial->feed("\xC2\x00");
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame('X', $machine->serial->drain());
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtCallbackCanEditTheStackCursorAndSavedRegister(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // On the literal byte, the callback skips the first argument and edits
            // the caller's saved D2. The conversion then formats the second argument.
            $code = pack(
                'H*',
                '2c780004284e41fa008643fa008645fa003447fa00824bfa0008740b4eaefdf641fa0074'
                . 'b0886618bdcc66140c820000000c660c0c93613400006604702a4e7570ff4e750c000061'
                . '663abbef00406638b9d6673420780004b1d6662c41fa0031b1cc662441fa002cb1ef0004'
                . '661a0caf0000000b001c661054af00042f7c0000000c001c16c04e7516fc00ff4e756125'
                . '75000002000400000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt editable stack cursor');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtPaddingExposesTheScratchBufferAndCursor(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first padding callback finds the cursor below an internal
            // return address and substitutes a digit in the formatter's buffer.
            $code = pack(
                'H*',
                '2c78000441fa005643fa005645fa002247fa00504bfa00504eaefdf60c93202039006608'
                . '4a156704702a4e7570ff4e750c000020661c41fa002e4a10661443fa0022b3ef0008660e'
                . '10bc00011d7c0039fff016c04e7516fc00ff4e75253375000004000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt padding frame');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtWrapsItsStringLengthAtTheScanLimit(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // %.1s prints one byte from the 65535-byte tail. The full string
            // has no NUL in the first 65536 bytes, so its scanned length is zero.
            $code = pack(
                'H*',
                '2c78000443fa004c41fa005c234800045488228841fa002e45fa002647'
                . 'fa003c4eaefdf641fa00340c905b5a5d5b660c0c685d0000046604702a'
                . '4e7570ff4e7516c04e755b252e31735d5b252e31735d00',
            ) . str_repeat("\0", 21) . str_repeat('Z', 65537) . "\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt string scan limit');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtUsesTheLiveCallbackAndFormatCursors(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The first padding callback replaces PutChProc and points A4 at
            // a new format tail. The caller still gets its original A2 and A4.
            $code = pack(
                'H*',
                '2c78000441fa006843fa006c45fa004a47fa0066287c112233444eaefd'
                . 'f641fa00580c903030375a662a4a28000466240c2800040005661cb9fc'
                . '11223344661443fa0016b5c9660c43fa002eb0896604702a4e7570ff4e'
                . '7516c045fa000849fa00144e7516c043fa001552114e75253033645800'
                . '5a000007000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt live callback cursors');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtExposesLiveStringAndArgumentCursors(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The first character exposes the argument, scan and output cursors.
            // The callback changes A1 and the following literal sees that value.
            $code = pack(
                'H*',
                '2c78000441fa007243fa007649fa006e228c45fa002247fa006c4eaefdf643fa0064b089'
                . '664e41fa005c0c90486921006642702a4e752f0c0c000048661a49fa0044b3cc662649fa'
                . '0037b1cc661e49fa002dbbcc6616224c0c000021660841fa001db3c8660616c0285f4e75'
                . '16fc00ff285f4e7570ff4e7525732100486900000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt live string and argument cursors');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtFollowsTheOutputSourceAfterPadding(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The padding callback points A5 at two replacement digits.
            $code = pack(
                'H*',
                '2c78000441fa004043fa004245fa002647fa003c4bfa00364eaefdf641fa002ebbc8661e'
                . '41fa00280c90203839006612702a4e750c00002066044bfa000e16c04e7570ff4e752533'
                . '64003839000c00000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt live output source');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtFollowsTheLivePaddingAndFieldCounts(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // PutChProc shortens the padding through D6, then shortens the
            // string through D5. RawDoFmt restores both caller registers.
            $code = pack(
                'H*',
                '2c78000441fa006e43fa007249fa006b228c45fa002e47fa00687a377c424eaefdf60c85'
                . '0000003766460c8600000042663e41fa004c0c90206121006632702a4e750c0000206610'
                . '0c460002661c0c45000266167c00600e0c00006166080c45000166067a0016c04e7516fc'
                . '00ff4e7570ff4e7525357321006162000000000000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt live padding and field counts');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtFollowsTheLivePaddingByteAndJustification(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // PutChProc changes D2 after the first pad byte. During the field
            // it enables left justification in D3 and sets the new pad count.
            $code = pack(
                'H*',
                '2c78000441fa006243fa006649fa005f228c45fa002447fa005c4eaefdf641fa00540c90'
                . '205f6162663a0ca82021000000046630702a4e750c000020660c0c020020661a143c005f'
                . '60100c000061660a4a43660a08c300007c0116c04e7516fc00ff4e7570ff4e7525347321'
                . '006162000000000000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt live padding byte and justification');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtExposesTheDecimalAndSignPaddingRegisters(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Precision limits -5 to its sign. The sign callback sees the
            // decremented count and zero flag, and its D7 survives the call.
            $code = pack(
                'H*',
                '2c78000441fa007043fa007445fa003047fa006e726378377e4d4eaefdf60c8400000037'
                . '664c0c870000002a664441fa00500c902d3030006638702a4e7566280c800000002d6620'
                . '4a81661c0c02002066160c8400000035660e4a45660a7e2a45fa000216c04e7545fafffa'
                . '16fc00ff4e7570ff4e752530332e31640000fffb00000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt decimal sign padding registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtUsesTheLiveFrameForEachConversion(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The literal callback redirects the next conversion's scratch
            // buffer through A6. The final callback restores the original frame.
            $code = pack(
                'H*',
                '2c78000441fa005e43fa005e45fa002447fa00584eaefdf641fa00500c9058390000663c'
                . '41fa00480c5039006632702a4e752e0e4dfa004845fa000616c04e7541fa002dbbc86608'
                . '45fa001016c04e7545fa000816fc00ff4e752c4716c04e7570ff4e755825640000090000'
                . '000000000000000000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt live conversion frame');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtDeliversAnEscapedPercentWithLiveDataAndFlags(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The callback receives the full D0 after parsing %% and tests
            // the negative and carry flags before any instruction overwrites them.
            $code = pack(
                'H*',
                '2c78000441fa004243fa004245fa000e203c112233444eaefdf64e756a10640e0c800000'
                . '0025660645fa000e4e7542af000445fa00044e75202f000467082f7c0000002a00044e75'
                . '2525000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt escaped percent registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'NUL used as a conversion code')]
    #[TestWith([1], 'bus fault on the first format byte')]
    public function testRawDoFmtResumesTheLiveFormatStream(int $fault): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A NUL consumed as a conversion code reaches the callback, then
            // parsing continues at the next byte. The bus handler can also
            // repair A4 and resume a faulting format-stream fetch.
            $code = pack('n', 0x7A00 | $fault) . pack(
                'H*',
                '2c78000441fa005421c8000845fa004847fa005643fa005241fa004a7e00'
                . '4a056706207c004000004eaefdf64a05660e4a87661e0c93005100006616'
                . '60100c8700000001660c0c93510000006604702a4e7570ff4e7516c04e75'
                . '528749fa0008508f4e732500510000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt format-stream recovery');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'conversion specification at the RAM boundary')]
    #[TestWith([1], 'word argument in unmapped RAM')]
    public function testRawDoFmtResumesFaultingConversionReads(int $argument): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair the live format or data cursor, then check both the
            // converted value and the returned data pointer.
            $code = pack('n', 0x7E00 | $argument) . pack(
                'H*',
                '2c78000441fa005421c8000845fa004847fa006843fa00624a07660c207c'
                . '001fffff10bc0025600a41fa004a227c004000004eaefdf60c5339006616'
                . '43fa003a5489b089660c0c87000000026504702a4e7570ff4e7516c04e75'
                . '0c07000264f24a07660649fa000f600443fa000c5487508f4e7325640000'
                . '00090000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt conversion reads');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'C string scan')]
    #[TestWith([1], 'BCPL byte count')]
    #[TestWith([2], 'numeric scratch store')]
    #[TestWith([3], 'formatted byte after a callback')]
    public function testRawDoFmtResumesFaultingFieldAccesses(int $field): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The callback or argument supplies a bad cursor. A guest
            // handler repairs the live register and expects one fault total.
            $code = pack('n', 0x7E00 | $field) . pack(
                'H*',
                '2c78000441fa00a221c8000845fa007647fa00ec43fa00e041fa00c64a07'
                . '67280c070001660c41fa00bc22bc0010000060160c070002660a41fa00ae'
                . '32bc0009600649fa00a8228c4eaefdf60c8700000008652c0c07000a6710'
                . '0c07000b67140c9339390000661860120c934c390000660e60080c93395a'
                . '00006604702a4e7570ff4e7516c00c070002660e41fa006c208e2c7c0040'
                . '00004e750c07000366062a7c004000004e750c07000864d24a07660841fa'
                . '00382a4860200c07000166064bfa002e60140c070002660a2c7a002c4bee'
                . 'fff060044bfa001c5087508f4e7325730000256200004c25640039390000'
                . '033939005a00004000000000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'RawDoFmt field access recovery');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestRawDoFmtDeliversBytesAndReadsLaterArgumentsAfterCallbacks(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The output callback advances A3 and changes the final word argument. The guest
            // checks the full output, its terminating NUL, the original A3 and the next data pointer.
            $program = pack(
                'H*',
                '000003f3000000000000000300000000000000020000003500000008'
                . '00000020000003e9000000352c78000443f90000000041f90000001c'
                . '2008e4882340000c41fa004845fa003247f900000000284b4eaefdf6'
                . 'b7cc661c43f900000018b089661241fa005a1218b21b66084a0166f6'
                . '70004e7570ff4e7516c00c000078660833fc002a000000164e75783d'
                . '2530386c7820753d257520643d2530356420733d252e337320623d25'
                . '62205b2535735d5b25635d202525202535717c256400783d30303030'
                . '3132333420753d3432393439363732393520643d2d3030303520733d'
                . '61626320623d4243205b5d5b5d202520717c34320061626364004e71'
                . '000003f7000400010006000c0032005c0001000200220000000003f2'
                . '000003ea0000000800001234fffffffb000000cd0000000000000000'
                . '000000010000000003424300000003f70001000000080000000003f2'
                . '000003eb00000020000003f2',
            );
            $guest = $machine->startHunk($program, 'format a guest data stream');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocEntryRecoversAMemberAfterAllocatingTheHeader(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3, memorySize: 0x9000);
            // Leave room for the MemList header alone. Its first entry needs the handler.
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000002f00000006'
                . '000003e90000002f2c780004203c0000010072004eaeff3a4a806766'
                . '2a4049f90000000041fa006029480012294d000e224c4eaefcfa7202'
                . '48414eaeff2804800000001872004eaeff3a4a80673441fa005a4eae'
                . 'ff226b2a24400c6a0001000e6620bbea0010661a0caa000000800014'
                . '6610204a4eaeff1c224c4eaefcf470004e7570ff4e750c9000000080'
                . '66180ca8000000010004660e203c000001004eaeff2e70ff4e757000'
                . '4e750000000000000000000000000000000100000001000000804e71'
                . '000003f70001000100180000000003f2000003eb00000006000003f2',
            );
            $guest = $machine->startHunk($program, 'recover a MemList member');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testRomResidentDiscoveryRunsBothBootPhasesWithPhpExec(): void
    {
        $exec = new Exec();
        try {
            // The first signature is invalid. The two valid initialisers set a marker
            // in order, and the ROM's exec.library entry remains available for lookup.
            $rom = pack(
                'H*',
                '4afc000000000000000000004afc00f8000c00f800380201090a00f8002e'
                . '0000000000f8002611fc00281fa84e75726f6d2e6561726c79004afc00f8'
                . '003800f800620101090900f800580000000000f8005254381fa84e75726f'
                . '6d2e636f6c6400004afc00f8006200f800920228090800f8008400000000'
                . '00f8007c11fc00641fa84e75657865632e6c6962726172790000',
            );
            $machine = $this->machine($exec, romImages: [
                0xF80000 => $rom,
                0xFF800000 => "\x11\x12\x34",
                0xFF800003 => "\x56\x78\xFF",
            ]);
            $probe = self::codeHunk(pack('n*', 0x7000, 0x1038, 0x1FA8, 0x4E75));
            $first = $machine->startHunk($probe, 'first boot');
            $find = self::codeHunk(pack('n*', 0x2C78, 4, 0x43FA, 8, 0x4EAE, 0xFFA0, 0x4E75) . "exec.library\0");
            $tag = $machine->startHunk($find, 'look up the kernel tag');
            $wide = self::codeHunk(pack('n*', 0x2039, 0xFF80, 1, 0x4E75));
            $read = $machine->startHunk($wide, 'read across ROM images');
            $exec->run();

            self::assertSame(42, $machine->exitCode($first));
            self::assertSame(0xF80062, $machine->exitCode($tag));
            self::assertSame(0x12345678, $machine->exitCode($read));

            $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x4EAE, 0xFD2A)), 'boot again');
            $exec->run();
            $again = $machine->startHunk($probe, 'second boot');
            $exec->run();

            self::assertSame(42, $machine->exitCode($again));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdStartPublishesExecTaskAtNormalPriorityAfterSingleTaskInitialisation(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            // The cold-start resident checks the boot task's identity and consumes
            // input from the native peer. The queued Hunk reads the final marker.
            $rom = pack(
                'H*',
                '4afc00f8000000f800340201090000f800220000000000f8001a11fc'
                . '000105004e75626f6f742d6561726c792d70726f626500004afc00f8'
                . '003400f800aa0101090000f8008c0000000000f8004e2f0a246e0114'
                . '4a2a0009662843fa00404eaefedab08a661c4eaefe020c8000000043'
                . '66100c3800010500660811fc002a0501600611fc00010501245f4e75'
                . '626f6f742d636f6c642d70726f626500657865632e6c696272617279'
                . '0000',
            );
            $machine = $this->machine($exec, romImages: [0xF80000 => $rom]);
            $peerSawPriority = null;
            $exec->addTask(new Task('startup input', priority: 10), static function () use ($exec, $machine, &$peerSawPriority): void {
                $peerSawPriority = $exec->findTask('exec.library')?->priority;
                $machine->serial->feed('C');
            });
            $probeCode = pack('n*', 0x7000, 0x1038, 0x0501, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($probeCode), 'cold-start task identity', priority: 20);
            $exec->run();

            self::assertSame(0, $peerSawPriority);
            self::assertSame(42, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdStartExecTaskInheritsDefaultsInstalledBySingleTaskResidents(): void
    {
        $exec = new Exec();
        try {
            // The early resident changes four ExecBase defaults. The cold-start resident
            // reports one mismatch bit for each stale field in the system task's record.
            $rom = pack(
                'H*',
                '4afc00f8000000f800520201090000f8003e0000000000f8001a2d7c'
                . '0010ffff013c3d7c8123014041fa00102d48013041fa000a2d480134'
                . '4e754e734e75626f6f742d64656661756c74732d6561726c79004afc'
                . '00f8005200f800c20101090000f800ae0000000000f8006c7000206e'
                . '01140ca80010ffff00126704000000010c6881230022670400000002'
                . '43faffacb3e8003267040000000443faffa0b3e8002a670400000008'
                . '11c005004e75626f6f742d64656661756c74732d636f6c640000',
            );
            $machine = $this->machine($exec, romImages: [0xF80000 => $rom]);
            $probeCode = pack('n*', 0x7000, 0x1038, 0x0500, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($probeCode), 'read the cold-start defaults');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdStartAllocatesTheExecTaskAndStackThroughTheCurrentAllocEntryVector(): void
    {
        $exec = new Exec();
        try {
            // The early resident patches AllocEntry and checks the requested entry.
            // The cold-start resident checks the resulting MemList and task layout.
            $rom = pack(
                'H*',
                '4afc00f8000000f800720201090000f8005c0000000000f8001a2f0a'
                . '224e307cff2245fa0010200a4eaefe5c21c00504245f4e750c680001'
                . '000e661a0ca800010001001066100ca8000010640014660611fc002a'
                . '05012f3805044e75626f6f742d616c6c6f636174696f6e2d686f6f6b'
                . '00004afc00f8007200f800f20101090000f800de0000000000f8008c'
                . '206e01142268004a220806810000004eb289672e0c690001000e662e'
                . '2028003ab0a9001066240ca9000010640014661a2028003e5080b088'
                . '661011fc002a0500600e11fc00010500600611fc000205004e75626f'
                . '6f742d6d656d6f72792d6c61796f75740000',
            );
            $machine = $this->machine($exec, romImages: [0xF80000 => $rom]);
            $probeCode = pack('n*', 0x7000, 0x3038, 0x0500, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($probeCode), 'read the boot memory layout result');

            $exec->run();

            self::assertSame(0x2A2A, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testBootTaskSelfRemovalFreesItsMemoryThroughTheCurrentFreeEntryVector(): void
    {
        $exec = new Exec();
        try {
            // The resident patches FreeEntry, removes the boot task, and leaves
            // a marker only when the hook receives the system task's MemList.
            $rom = pack(
                'H*',
                '4afc00f8000000f8006a0101090000f800540000000000f8001a224e'
                . '307cff1c45fa0014200a4eaefe5c21c0050493c94eaefee04afc0c68'
                . '0001000e66100ca8000010640014660611fc002a05002f3805044e75'
                . '626f6f742d667265652d656e7472792d686f6f6b0000',
            );
            $machine = $this->machine($exec, romImages: [0xF80000 => $rom]);
            $probeCode = pack('n*', 0x7000, 0x1038, 0x0500, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($probeCode), 'read the boot memory release result');

            $exec->run();

            self::assertSame(42, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdStartRegistersTheExecTaskThroughTheCurrentTaskVectors(): void
    {
        $exec = new Exec();
        try {
            // The early resident patches AddHead, AddTask and Remove to observe the
            // boot task's memory list and its temporary entry in TaskReady.
            $rom = pack(
                'H*',
                '4afc00f8000000f801200201090000f801080000000000f8001a2f0a'
                . '224e307cfee645fa006c200a4eaefe5c21c00504224e307cff0445fa'
                . '00b0200a4eaefe5c21c00508224e307cff1045fa0010200a4eaefe5c'
                . '21c0050c245f4e752f0a4aae011466240c690001000e661c20290010'
                . '068000001052b088660e45e80004b5d0660611fc002a0502245f2f38'
                . '050c4e75b3ee0114663eb4fc00006638b6fc000066322029003eb0a9'
                . '00366628207805044e90226e0114b3ee019666240c290003000f661c'
                . '206900364a90661411fc002a05004e7511fc000105002f3805044e75'
                . '11fc000205004e75b3ee01146614b3ee0196660e0c290002000f6606'
                . '11fc002a05012f3805084e75626f6f742d726567697374726174696f'
                . '6e2d70726f626500',
            );
            $machine = $this->machine($exec, romImages: [0xF80000 => $rom]);
            $probeCode = pack('n*', 0x2038, 0x0500, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($probeCode), 'read the boot task registration result');

            $exec->run();

            self::assertSame(0x2A2A2A00, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdStartCallsPatchedPermitOnTheSystemStackBeforeCoolCapture(): void
    {
        $exec = new Exec();
        try {
            // The Remove hook leaves a register for Permit. Permit checks the running
            // task, user stack and nesting flags, then hands a register to CoolCapture.
            // CoolCapture leaves a final register for the patched InitCode.
            $rom = pack(
                'H*',
                '4afc00f8000000f800e40201090000f800d20000000000f8001a224e41'
                . 'fa00362008307cff044eaefe5c21c0050441fa002c2008224e307cff76'
                . '4eaefe5c21c0050841fa00542d48002e41fa006a2d48ffba4e7578482f'
                . '3805044e75643466320c8400000048662a4a2e01276624206e01140c28'
                . '0002000f6618b1ee019667122268003e5989b3cf660811fc002a050074'
                . '632f3805084e750c38002a050066140c8200000063660cb088660811fc'
                . '002a050176424e750c800000000166124a81660e0c8300000042660611'
                . 'fc002a05024e75626f6f742d7065726d69742d70726f626500',
            );
            $machine = $this->machine($exec, romImages: [0xF80000 => $rom]);
            $probeCode = pack('n*', 0x2038, 0x0500, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($probeCode), 'read the cold-start handoff result');

            $exec->run();

            self::assertSame(0x2A2A2A00, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([-1], 'lower priority')]
    #[TestWith([0], 'equal priority')]
    public function testNestedAddTaskQueuesBehindTheExecTaskDuringBoot(int $priority): void
    {
        $exec = new Exec();
        try {
            // While the system task is in TaskReady, its AddTask hook starts a
            // peer and checks the list order. Reschedule marks any call for the
            // peer, and the peer itself leaves a marker on entry.
            $rom = pack(
                'H*',
                '4afc00f8000000f800d80201090000f800c00000000000f8001a21eefe'
                . 'e8050441fa00162d48fee821eeffd2050841fa00762d48ffd24e75b3ee'
                . '011466622f0c207805044e90203c00000280223c000100014eaeff3a4a'
                . '8067422840197c' . sprintf('%04x', $priority & 0xFF) . '000941ec00602948003a41ec0280294800362948'
                . '003e224c45fa003e97cb207805044e90b08c6614226e0114b3ee019666'
                . '0ab9d1660611fc002a0500285f4e752f3805044e75b3ee0114670611fc'
                . '002a05012f3805084e7511fc002a05024e75626f6f742d6e6573746564'
                . '2d7461736b2d70726f62650000',
            );
            $machine = $this->machine($exec, romImages: [0xF80000 => $rom]);
            $exec->run();
            $probeCode = pack('n*', 0x2038, 0x0500, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($probeCode), 'read the nested boot AddTask result');
            $exec->run();

            self::assertSame(0x2A002A00, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testRequeuingAnEqualPriorityTaskDuringBootMovesItBehindTheSystemTask(): void
    {
        $exec = new Exec();
        try {
            // FindTask projects a native peer that is already ready. The AddTask
            // hook checks that it precedes the system task until SetTaskPri requeues it.
            $rom = pack(
                'H*',
                '4afc00f8000000f800ba0201090000f800940000000000f8001a43fa00'
                . '914eaefeda21c0050821eefee8050441fa00162d48fee821eeffd2050c'
                . '41fa004c2d48ffd24e75207805044e9022780508b2fc00006732b3ee01'
                . '96662c206e0114b1d1662411fc002a050070004eaefed4206e0114b1ee'
                . '0196660e22780508b3d0660611fc002a05024e7511fc002a05012f3805'
                . '0c4e75626f6f742d72656164792d726571756575652d70726f6265006e'
                . '617469766520706565720000',
            );
            $machine = $this->machine($exec, romImages: [0xF80000 => $rom]);
            $exec->addTask(new Task('native peer'), static function (): void {});
            $exec->run();
            $probeCode = pack('n*', 0x2038, 0x0500, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($probeCode), 'read the boot requeue result');
            $exec->run();

            self::assertSame(0x2A002A00, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testColdStartLetsAQueuedHunkRunIfTheBootTaskWaits(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $base = 0xF00000;
            $name = "boot.waits\0\0";
            $entry = $base + 26 + strlen($name);
            // The resident waits on bit 16. The queued binary only signals a waiting boot task.
            $code = pack('n*', 0x7001, 0x4840, 0x4EAE, 0xFEC2, 0x11FC, 42, 0x0500, 0x4E75);
            $rom = pack('nNNCCCCNNN', 0x4AFC, $base, $entry + strlen($code), 1, 1, 9, 0, $base + 26, 0, $entry) . $name . $code;
            $machine = $this->machine($exec, romImages: [$base => $rom]);
            $signalerCode = pack(
                'H*',
                '2c78000443fa00244eaefeda4a80671622400c290004000f660c7001'
                . '48404eaefebc702a4e7570ff4e75657865632e6c6962726172790000',
            );
            $signaler = $machine->startHunk(self::codeHunk($signalerCode), 'signal the waiting boot task', priority: 10);
            $exec->run();
            $probeCode = pack('n*', 0x7000, 0x1038, 0x0500, 0x4E75);
            $probe = $machine->startHunk(self::codeHunk($probeCode), 'read the resumed boot marker');
            $exec->run();

            self::assertSame(42, $machine->exitCode($signaler));
            self::assertSame(42, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testExtendedBranchesUseSignedOffsetsAndReturnPastTheOperand(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, memorySize: 0x8000);
            // Backward BSR.W, forward BSR.W, backward BSR.L and backward BRA.W.
            $code = pack('H*', '600652804e754e7570006100fff66100000c61ffffffffee6000ffec54804e75');
            $guest = $machine->startHunk(self::codeHunk($code), 'extended branches');
            $exec->run();

            self::assertSame(4, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMappedRomRejectsGuestWritesAndRemainsReadable(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, romImages: [0x08000000 => "\x12\x34\x56\x78"]);
            $write = self::codeHunk(pack('n*', 0x23FC, 0xFFFF, 0xFFFF, 0x0800, 0, 0x4E75));
            $writer = $machine->startHunk($write, 'try to write ROM');
            $exec->run();
            self::assertNull($machine->exitCode($writer));
            $alert = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x0202, 0x4E75)), 'read bus fault alert');
            $exec->run();
            self::assertSame(0x80000002 - 0x100000000, $machine->exitCode($alert));
            $read = self::codeHunk(pack('n*', 0x2039, 0x0800, 0, 0x4E75));
            $probe = $machine->startHunk($read, 'read protected ROM');
            $exec->run();

            self::assertSame(0x12345678, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'valid preserved residents')]
    #[TestWith([true], 'invalid kick checksum')]
    #[TestWith([false, true], 'installer exits before another task reboots')]
    #[TestWith([false, false, 1], 'RAM update supersedes the older ROM tag')]
    #[TestWith([false, false, 3], 'newer ROM tag takes precedence')]
    #[TestWith([false, true, 0, true], 'invalid ExecBase checksum discards valid kick data')]
    public function testColdRebootValidatesKickDataAndRunsColdStartResidents(bool $badChecksum, bool $later = false, int $romVersion = 0, bool $badExecBase = false): void
    {
        $exec = new Exec();
        try {
            $romImages = $romVersion === 0 ? [] : [0xF00000 => pack(
                'H*',
                '4afc00f0000000f0002e01' . sprintf('%02x', $romVersion) . '090300f000240000000000f0001a06390028'
                . '000100964e756b69636b2e7465737400',
            )];
            $machine = $this->machine($exec, romImages: $romImages);
            // Install a MemList with a linked table of three residents. A higher version
            // replaces the old tag, and the remaining tags run in descending priority.
            $installer = pack(
                'H*',
                '2c780004227c00010000203c000002004eaeff344a80672c224041fa002c'
                . '7056d0404eaefd902d7c0001000002222d7c0001001802264eaefd9c'
                . ($badChecksum ? '5280' : '4e71')
                . '2d40022a'
                . ($later ? '70004e75' : '4eaefd2a')
                . '70ff4e75000000000000000000000000000000010001'
                . '0000000002000001002c800100200001004600010060000000004afc0001'
                . '002c000100ac0101091400010097000000000001007a4afc000100460001'
                . '00ac010209020001009700000000000100844afc00010060000100ac0101'
                . '0907000100a1000000000001008c13fc0063000100964e75543900010096'
                . '4e7513fc000a000100964e75006b69636b2e74657374006b69636b2e6561'
                . '726c7900',
            );
            $guest = $machine->startHunk(self::codeHunk($installer), 'install kick data');
            $exec->run();
            self::assertSame($later ? 0 : null, $machine->exitCode($guest));
            $claim = self::codeHunk(pack('H*', '2c780004227c00010000203c000002004eaeff344e75'));
            if ($later) {
                $attempt = $machine->startHunk($claim, 'reuse armed kick storage');
                $exec->run();
                self::assertSame(0, $machine->exitCode($attempt));
                $reboot = self::codeHunk(pack('H*', '2c780004' . ($badExecBase ? '3d7c00010022' : '') . '4eaefd2a'));
                $machine->startHunk($reboot, 'restart after install');
                $exec->run();
            }

            $marker = self::codeHunk(pack('n*', 0x7000, 0x1039, 1, 0x0096, 0x4E75));
            $find = self::codeHunk(pack('n*', 0x2C78, 4, 0x43FA, 8, 0x4EAE, 0xFFA0, 0x4E75) . "kick.test\0");
            $markTask = $machine->startHunk($marker, 'read resident marker');
            $findTask = $machine->startHunk($find, 'find restored tag');
            $claimTask = $machine->startHunk($claim, 'claim kick storage');
            $exec->run();

            $mark = $romVersion > 2 ? 50 : 12;
            $tag = $romVersion > 2 ? 0xF00000 : 0x10046;
            $discarded = $badChecksum || $badExecBase;
            self::assertSame($discarded ? 0 : $mark, $machine->exitCode($markTask));
            self::assertSame($discarded ? 0 : $tag, $machine->exitCode($findTask));
            self::assertSame($discarded ? 0x10000 : 0, $machine->exitCode($claimTask));
            if (!$discarded) {
                $reset = pack('H*', '2c78000413fc004d000100964eaefd2a4e75');
                $machine->startHunk(self::codeHunk($reset), 'restart again');
                $exec->run();
                $second = $machine->startHunk($marker, 'read second boot marker');
                $exec->run();
                self::assertSame($mark, $machine->exitCode($second));
            }
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSumKickDataRecoversATagReadAtTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // While the alternate ExecBase's pointers are cleared, repair
            // the tag cursor. The canonical ExecBase must remain untouched.
            $code = pack(
                'H*',
                '2a78000441fa008221c800082c7c0014000047fa00982d7c004000000226'
                . '243c12345678263c87654321283c24681357223c89abcdef4eadfd9c0c80'
                . '00002467664243eb0008b1c9663a0c8189abcdef66320c8212345678662a'
                . '0c838765432166220c8424681357661a4aae022266140cae004000000226'
                . '660a4aad02266604702a4e7570ff4e754aae0222661c4aae022666160c80'
                . 'ffffffff660e0c84004000006606204b508f4e734afc0000246800000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'SumKickData tag read recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSumKickDataIncludesMemListLinksAndFollowsTagTableLinks(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $program = pack(
                'H*',
                '000003f3000000000000000200000000000000010000002700000004'
                . '000003e9000000272c7800044eaefd9c0c80ffffffff666049fa0062'
                . '4bf90000000041f900000008200808c0001f2b4000042d4c02222d4d'
                . '02262d7c00000064022a41fa0050280806846688ac384eaefd9cb084'
                . '6622b9ee0222661cbbee022666160cae00000064022a660c42ae0222'
                . '42ae022670004e7570ff4e750000008c000000000000000000000001'
                . '112233445566770000000000000000000000000000000000000003f7'
                . '000100000074000200010016001c0000000003f2000003ea00000004'
                . '000000c8000000000000012c00000000000003f2',
            );
            $guest = $machine->startHunk($program, 'checksum resident kick data');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSumKickDataWrapsTheMemListCountAndReturnsItsCursor(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A count of $8000 contributes only the four header longwords.
            // A nonzero word after the header distinguishes a widened count.
            $code = pack(
                'H*',
                '2c78000447fa00622d4b022242ae0226223c123456787421782c227c'
                . '102030404eaefd9c24404eaefdf0b4fc7fff66340c400014662e0c81'
                . '1234ffff66264beb0010b1cd661eb3fc102030406616b7ee02226610'
                . '0c020021660a0c04002c6604702a4e7570ff4e75',
            ) . pack('N*', 0, 0, 0, 0x8000, 0x76543210) . str_repeat("\0", 262140);
            $guest = $machine->startHunk(self::codeHunk($code), 'SumKickData word count');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSumKickDataReturnsTheCursorAndFlagsForEmptyAndLinkedTags(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Compare an empty checksum with a linked table that wraps the
            // sum to zero. Both calls leave D1 and A1 alone.
            $code = pack(
                'H*',
                '2c780004227c10203040223c1234567844fc001b4eaefd9c24404eae'
                . 'fdf0b4fcffff66680c400014666245ee022ab1ca665a0c8112345678'
                . '665247fa005449fa0058200c08c0001f274000042d4b022644fc0000'
                . '4eaefd9c24404eaefdf0b4fc000066280c400014662245ec0004b1ca'
                . '661ab3fc1020304066120c8112345678660ab7ee02266604702a4e75'
                . '70ff4e75',
            ) . pack('N*', 1, 0, 0);
            $guest = $machine->startHunk(self::codeHunk($code), 'SumKickData tag cursor');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocMemRecoversTheHandlerWalkAndRetryRequestAtLiveA6(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Repair the active list cursor, then repair the retry request
            // pointer returned by the handler. Both accesses use guest state.
            $code = pack(
                'H*',
                '2a780004226dff3c49fa016e45fa012a41fa014625480010217c0000'
                . '00200004257c00000020001c357c0001000e41ea00042488294a0142'
                . '296d01140114197c00020127297c00400000026841fa005245fa00ce'
                . '2548001241ec026c248841fa007021c800082c4c7e007040d0407201'
                . '4e9141fa00e4b1c066220c8700000002661a4aac027466140c2c0002'
                . '0127660c0c2d00ff01276604702a4e7570ff4e75bdcc66280c2c0003'
                . '012766200c900000008066184aa80008661220bc000000082c0b267c'
                . '0050000070014e7570004e754a8766220caf004000000002662e0c6f'
                . '2012000666260cac004000000274661c45fa002e601e0caf00500000'
                . '0002660c0c6f4cd300066604264660087efc264645fa000e5287508f'
                . '4e734e714e714e71',
            ) . str_repeat("\0", 24 + 32 + 32 + 0x280);
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocMem walks and retries the live handler list');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testLowMemoryHandlersReceiveTheirInterruptRecordsAndRestoreCallerRegisters(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, memorySize: 0x10000);
            // The higher-priority handler checks both entries, removes itself on
            // retry, and lets the lower-priority handler finish the failed request.
            $code = pack(
                'H*',
                '2c78000449fa012a43fa014241fa00ce2348001241fa011e2348000e4e'
                . 'aefcfa43fa011441fa00642348001241fa01042348000e137c00050009'
                . '4eaefcfa247c11223344267c556677882a7c99aabbcc7001484072044e'
                . 'aeff3a662a0c5402016624b5fc11223344661cb7fc556677886614bbfc'
                . '99aabbcc660c0c2e00ff01276604702a4e7570fe4e75b7c86600008241'
                . 'fa00a4b5c8667841fafff0bbc8667041fa0090b3c86668616e6664222b'
                . '0008660cb092665a18bc000170014e750c8000000001664a0c81000000'
                . '016642224a4eaefcf418bc000270ff4e75b7c8663041fa006ab5c86628'
                . '41fafff2bbc8662041fa0042b3c86618611e66144aab0008660eb09266'
                . '0a197c0001000170004e7518bc00ff70004e750c9300010000660e0cab'
                . '00000004000466044a2e01274e75',
            ) . str_repeat("\0", 50);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory-handler call registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0], 'the next handler requests a retry')]
    #[TestWith([1], 'the editing handler requests a retry')]
    #[TestWith([2], 'the handler returns a different request buffer in A3')]
    public function testLowMemoryHandlerCanChangeTheSizeAndFlagsOfAnAllocationRetry(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, memorySize: 0x10000);
            // Replace an impossible Chip request with 24 bytes of public Fast RAM.
            $code = pack(
                'H*',
                '2c78000443fa00c241fa006823480012137c000500094eaefcfa43fa'
                . '00c241fa008e234800124eaefcfa72044eaeff282800704048407202'
                . '4eaeff3a4a80672e284072044eaeff2898800c8400000018661c224c'
                . '70184eaeff2e43fa006c4eaefcf443fa007a4eaefcf4702a4e7570ff'
                . '4e750c9000400000664a0ca800000002000466407000103a006c0c00'
                . '0002671620bc00000018217c0000000500047000103a00524e7547fa'
                . '004e70ff4e750c9000000018660e0ca8000000050004660470ff4e75'
                . '70004e75',
            ) . str_repeat("\0", 44) . chr($mode) . "\0" . pack('N*', 24, 5, 0);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory-handler request edits');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testLowMemoryHandlerCanEditTheSavedCallerRegistersOnItsStack(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, memorySize: 0x10000);
            // The request follows the caller's saved A2, A3 and A5. Change the saved A2.
            $code = pack(
                'H*',
                '2c78000443fa008841fa0052234800124eaefcfa247c11223344267c'
                . '556677882a7c123456787040484072024eaeff3a4a806624b5fc1234'
                . '4321661cb7fc556677886614bbfc12345678660c43fa00404eaefcf4'
                . '702a4e7570ff4e7543ef0010b1c966260caf112233440004661c0caf'
                . '55667788000866120caf12345678000c66082f7c1234432100047000'
                . '4e75',
            ) . str_repeat("\0", 22);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory-handler caller frame');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMemoryHandlerVectorsLinkStaticRamInTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler node is in ordinary RAM outside any allocation.
            // The alternate ExecBase supplies the list and active cursor.
            $code = pack(
                'H*',
                '2a7800044dfa005847ee026849eb0004268c274b0008247c0001000041fa'
                . '003c25480012224a4eadfcfab5d36628b7ea00046622b9d2661e2d4a0274'
                . '224a4eadfcf4b9ee0274660eb9d3660ab7eb00086604702a4e7570ff4e75'
                . '70004e75',
            ) . str_repeat("\0", 0x280);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory-handler list at the live Exec base');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestMemoryHandlerVectorsResumeProtectedListAccesses(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair the node during Enqueue, then repair the last link
            // after RemMemHandler has advanced the active recovery cursor.
            $code = pack(
                'H*',
                '2c78000441fa006a21c8000845fa009e47ee026849eb000441fa008e25'
                . '4800127c00227c004000004eaefcfa0c86000000016638b5d366342d4a'
                . '027424bc00400000224a4eaefcf40c8600000002661cb9d36618b7eb00'
                . '086612b9ee0274660c0c2e00ff01276604702a4e7570ff4e754a2e0127'
                . '66304a86660cb3fc004000006624224a601a0cae00400000027466160c'
                . '9300400000660e2d4c0274268c204c5286508f4e734afc70004e75',
            ) . str_repeat("\0", 22);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory-handler fault at protected list accesses');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMemoryHandlerListChangesRunThePendingScheduleAndExposeListRegisters(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Patched Schedule sees the protected insertion and removal already
            // committed. The caller sees the list-operation scratch registers.
            $code = pack(
                'H*',
                '2c78000449fa00b628aeffd841fa00842d48ffd843fa00ac4eaefcfa26'
                . '6900044bfa00b61b7c00070009224d223c1122334408ee000701244eae'
                . 'fcfa0c2c00010004664ab1cb6646b7c066420c8111223307663a224d20'
                . '3c1122334408ee000701244eaefcf40c2c00020004662045fa0052b1ca'
                . '6618b3cb66140c8011223344660c0c2e00ff01276604702a4e7570fe4e'
                . '7548e7002045fa00404a2c0004660cb5d36612197c00010004600ab5d3'
                . '6706197c00020004245f2f144e75',
            ) . str_repeat("\0", 50);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory-handler registration and removal');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestLowMemoryHandlerCanRecycleAndRemoveItself(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3, memorySize: 0x9000);
            // Fill RAM and check handler priority, NO_EXPUNGE, recursion suppression and the
            // reason passed on retry. The handler frees a block then removes its own Interrupt.
            $program = pack(
                'H*',
                '000003f300000000000000020000000000000001000000530000000c'
                . '000003e9000000532c780004203c0000010072004eaeff3a4a806700'
                . '009a2a4049f90000000041fa009229480012197c0023000947f90000'
                . '001641fa00ac27480012274d000e224b4eaefcfa224c4eaefcfab9ee'
                . '0268665e720248414eaeff2872004eaeff3a4a80674c7040d040223c'
                . '800000014eaeff3a663c4a390000002c66347040d04072014eaeff3a'
                . '6728b08d66240c3900030000002c661a4aae02746614224c4eaefcf4'
                . '41ee026cb1ee0268660470004e7570ff4e754a390000002c66000086'
                . '0c9000000080667c0ca800000001000466724aa80008666c13fc0001'
                . '0000002c70004e75b7c8665c4aa8000866220c3900010000002c664c'
                . '13fc00020000002c7040d04072014eaeff3a663870014e750c390002'
                . '0000002c662a0ca8000000010008662013fc00030000002c203c0000'
                . '01004eaeff2e43f9000000164eaefcf470ff4e7513fc00ff0000002c'
                . '70004e75000003f7000c0001001a002e0074008e00b400d800ee00f8'
                . '011001240134014400000000000003f2000003eb0000000c000003f2',
            );
            $guest = $machine->startHunk($program, 'recover a guest allocation under pressure');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /**
     * @param array<int, int> $chunks offsets and sizes in the caller's free list
     * @param array{int, int, int} $input length, address offset and original free count
     * @param array{int, int, int, int, int} $expected D0, D1, A1 offset, CCR and final free count
     */
    #[TestWith([false, [0 => 24], [9, 0, 24], [0x80000000, 8, 0, 0, 8]], 'allocate splits the first chunk')]
    #[TestWith([false, [0 => 8, 64 => 24], [24, 0, 32], [0x80000040, 0x80000040, 64, 0, 8]], 'allocate takes the second chunk exactly')]
    #[TestWith([false, [0 => 8, 64 => 24], [33, 3, 32], [0, 0x12345678, 3, 0x14, 32]], 'allocate quick failure preserves the cursor')]
    #[TestWith([false, [0 => 16], [17, 3, 17], [0, 0, 0, 4, 17]], 'allocate miss after one chunk')]
    #[TestWith([false, [0 => 16, 64 => 16], [17, 3, 32], [0, 0, -1, 4, 32]], 'allocate miss after two chunks')]
    #[TestWith([false, [], [8, 3, 16], [0, 0, -1, 4, 16]], 'allocate miss on an empty list')]
    #[TestWith([false, [0 => 24], [0, 3, 24], [0, 0x12345678, 3, 0x14, 24]], 'allocate zero length')]
    #[TestWith([false, [0 => 16], [0xFFFFFFFF, 3, 0xFFFFFFFF], [0x80000000, 16, 0, 0, 0xFFFFFFFF]], 'allocation rounding wraps')]
    #[TestWith([true, [0 => 8], [0, 3, 8], [0, 0x12345678, 3, 0x14, 8]], 'deallocate zero length')]
    #[TestWith([true, [0 => 8], [0xFFFFFFFA, 0, 8], [0, 0, 0, 0x14, 8]], 'deallocation rounding wraps')]
    #[TestWith([true, [], [8, 3, 0], [16, 3, 0, 0, 16]], 'deallocate into an empty list')]
    #[TestWith([true, [16 => 16], [8, 3, 16], [16, 0x40000000, 0, 0, 32]], 'deallocate joins the next chunk')]
    #[TestWith([true, [0 => 16], [8, 35, 16], [16, 0x40000000, 32, 0, 32]], 'deallocate inserts a separate tail')]
    #[TestWith([true, [0 => 16, 32 => 16], [8, 19, 32], [16, 0x40000000, 0, 0, 48]], 'deallocate joins both neighbours')]
    #[TestWith([true, [], [8, 3, 0x7FFFFFF8], [16, 3, 0, 0xA, 0x80000008]], 'deallocate free-count signed overflow')]
    #[TestWith([true, [], [8, 3, 0xFFFFFFF0], [16, 3, 0, 0x15, 0]], 'deallocate free-count carry')]
    public function testGuestDirectMemoryVectorsReturnV40Registers(bool $deallocate, array $chunks, array $input, array $expected): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The guest builds a private MemHeader and checks the vector's output.
            // Bit 31 marks storage pointers in D0/D1. Bit 30 marks the head link in D1.
            $links = [];
            foreach ($chunks as $offset => $size) {
                array_push($links, $offset, $size);
            }
            [$length, $address, $free] = $input;
            $code = pack(
                'H*',
                '2c78000449fa01a24bfa00fe47fa011a2b6c0008001c2b4b001441eb00'
                . '802b480018202c000c6b2041f308002b480010216c00100004202c0014'
                . '6b0c43f308002089236c00180004204d202c000443f30800223c123456'
                . '78247c765432102014670e202c001c44fc00104eaeff40600c202c001c'
                . '44fc00104eaeff4648e780004eaefdf02400201f262c00206a0802837f'
                . 'ffffffd68bb0836656262c00240c8340000000660a260d068300000010'
                . '600c4a836a0802837fffffffd68bb2836634262c00286b04d68b600276'
                . '00b3c36628b1cd6624b5fc76543210661cb46c002e661a262c0030b6ad'
                . '001c6614702a4e7570014e7570024e7570034e7570044e7570054e754e'
                . '714e71',
            ) . str_repeat("\0", 160) . pack('N*', ...[(int) $deallocate, $address, $free, ...array_pad($links, 4, -1), $length, ...$expected]);
            $guest = $machine->startHunk(self::codeHunk($code), 'direct memory vector register results');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDirectSystemHeaderCallsShareTheHeapAndReportDoubleFree(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Mix direct MemHeader calls with AllocMem and FreeMem on a donated region.
            // A patched Alert checks the rounded range, saved D7 and scheduling state.
            $code = pack(
                'H*',
                '2c780004203c0000010072004eaeff3a4a80670000e62640204043fa01'
                . '2e203c00000100223c00000203740a4eaefd962a6b0014282b001c204b'
                . '70114eaeff46b08d660000b6b3cd660000b02604048300000018b28366'
                . '0000a27008223c000002004eaeff3a45ed0018b08a6600008c204b43ed'
                . '000370114eaeff400c80000000186676b3cd667241eb0010b288666abb'
                . 'eb001066640cad000000180004665a41fa005c2d48ff962e3c92345678'
                . '204b43ed0003701144fc00104eaeff404eaefdf00c800000001866300c'
                . '87923456786628103a00826722224a70084eaeff2eb8ab001c6614bbeb'
                . '0010660e4a95660ab8ad00046604702a4e7570ff4e7548e780004eaefd'
                . 'f04a80285f6636b8fc001866300c81000000036628b1cb6624b3cd6620'
                . '0c870100000966180caf923456780004660e0c2e00ff0127660641fa00'
                . '1850d07e00003c00104e75666978747572652052414d0000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'direct system MemHeader calls and free alert');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([19, 13, 16, 16, 32, 0, 336], 'split the leading and trailing free space')]
    #[TestWith([0, 128, 0, 128, 256, 0, 224], 'take the entire first chunk')]
    #[TestWith([112, 16, 112, 16, 256, 0, 336], 'take the tail of the first chunk')]
    #[TestWith([19, 353, -1, 360, -32, 16, 352], 'request exceeds total free space')]
    #[TestWith([144, 16, -1, 16, -32, 256, 352], 'occupied space before a free chunk')]
    #[TestWith([472, 16, -1, 16, -32, 256, 352], 'last chunk ends before the request')]
    #[TestWith([0x80000005, 10, -1, 16, 0x7FFFFFFF, 0x80000000, 352], 'address outside every header')]
    #[TestWith([35, 0, 32, 8, 40, 0, 344], 'zero length with a nonzero starting offset')]
    #[TestWith([19, 0xFFFFFFFF, 16, 8, 24, 0, 344], 'rounding wraps the byte count at 32 bits')]
    public function testGuestAllocAbsReturnsTheV40RegistersThroughPermit(
        int $requested,
        int $length,
        int $result,
        int $roundedLength,
        int $expectedA0,
        int $expectedA1,
        int $free,
    ): void {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Carve two free chunks, then check the allocation and cursor registers
            // in Schedule and on return. Table addresses are relative to the region's lower bound.
            $code = pack(
                'H*',
                '2c78000449fa0102203c0000020072014eaeff3a4a8067662640204b'
                . '43fa00de203c00000200720374094eaefd96246b001443ea00807040'
                . 'd0404eaeff344a80673c296effd8001c41fa00942d48ffd8224ad3d4'
                . '202c0004243c12345678263c2468ace03d7c800001244eaeff340c2c'
                . '000100206608610a6604702a4e7570ff4e7548e70804282c00086b04'
                . 'd88a60027800b0846642b2ac000c663c282c00100c847fffffff6706'
                . '2a4adbc460044bee0146b1cd66222a4adbec0014b3cd66180c821234'
                . '567866100c832468ace06608282c0018b8ab001c4cdf20104e750c2e'
                . '00ff0127660a619a6606522c00206006197c00ff00202f2c001c4e75'
                . '666978747572652072616d00',
            ) . pack('N*', $requested, $length, $result, $roundedLength, $expectedA0, $expectedA1, $free, 0, 0);
            $guest = $machine->startHunk(self::codeHunk($code), 'absolute allocation register results');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0], 'unmapped MemList successor test')]
    #[TestWith([1], 'unmapped free chunk size')]
    #[TestWith([2], 'unmapped free-byte count')]
    public function testGuestAllocAbsResumesFaultingReadsBeforeClaimingTheRange(int $mode): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Repair the live operand and check both remaining chunks and the saved caller registers.
            $code = pack(
                'H*',
                '2c780004286e01424bfa019e47fa01ba41ee01462a882b4b00102b'
                . '4b001441eb00302b48001870302b40001c2740000441fa00e621c8'
                . '000841fa01be7c001c107e007a4048454a0667240c06000267082b'
                . '4500102a0d60162a3c001fffe420452095216d00140014216d0018'
                . '00182d4501424eaeff7c43eb000b700b243c11223344263c556677'
                . '88283c123456784eaeff342d4c014245eb0008b5c066760c810000'
                . '0010666e0c870000000166664a2e012766600cad00000020001c66'
                . '56b7ed00106650b3cb664c45eb0018b1ca6644b1d366400cab0000'
                . '0008000466360ca8000000180004662c4a9066280c821122334466'
                . '200c835566778866180c841234567866104eaeff760c2e00ff0127'
                . '6604702a4e7570294e750c5700116600007a0c2e00010127660000'
                . '700c810000001066664a0667480c8000000010665a0c0600026726'
                . '0caf004000040002664a0c6f2829000666420c8300400000663a43'
                . 'fa006826092b490010602a0caf00200000000266240c6fb0a80006'
                . '661c60164a8066160caf004000000002660c0c6f4a900006660452'
                . '8760027eff204d2d4c0142508f4e734e714e71',
            ) . str_repeat("\0", 80) . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'absolute allocation fault recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocAbsRecoversTheNestingAccessesAtTheSuppliedExecBase(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Forbid faults before rounding. Repair the supplied base, then
            // fault Permit and check that both fragments and the debit are visible.
            $code = pack(
                'H*',
                '2a780004266dff3649fa01a645fa016243fa017e2549001025490014'
                . '41e9002025480018257c00000020001c237c00000020000441ea0004'
                . '2488297c005000000142197c0002012741fa004e21c8000843e90009'
                . '207c00123456223c554433227e002c7c0040000070074e93bdcc6624'
                . '0c2d00ff0127661c0c2c0002012766140c8700000003660c41fa010e'
                . 'b1c06604702a4e7570ff4e754a87663a0caf004001270002660000be'
                . '0c6f522e0006660000b4b1fc00123456660000aa0c81554433226600'
                . '00a00c8000000007660000962c4c6000008a0c870000000267360caf'
                . '0050000000026600007c0c6f4a900006660000720c2c000301276600'
                . '00680c2d00ff01276600005e204a2c7c004000006000004c0caf0040'
                . '01270002660000460c6f532e00066600003c0caa00000018001c6600'
                . '003041fa005843e80010b3d0660000220ca800000008000466000016'
                . '0ca90000001000046600000a2c4c5287508f4e7341faff2e2f48000a'
                . '508f4e73',
            ) . str_repeat("\0", 32 + 32 + 0x14E);
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocAbs with a repaired ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocAbsResumesATailWriteWithoutDebitingFreeBytesAgain(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Redirect the first write to the trailing chunk after the free count has changed.
            $code = pack(
                'H*',
                '2c780004286e01424bfa00e641ee01462a882d4d01422b7c001fff'
                . 'f000102b7c001ffff000142b7c0020003000182b7c00000040001c'
                . '267c001ffff04293277c00000040000441fa006a21c800087c0022'
                . '7c001ffff870084eaeff342d4c01420c860000000166460c80001f'
                . 'fff8663eb3cb663a45fa009ab1ca6632b5d3662e0cab0000000800'
                . '0466240caa000000300004661a4a9266160cad00000038001c660c'
                . '0c2e00ff01276604702a4e7570294e750c57000166260caf002000'
                . '000002661c0c6f2091000666140cad00000038001c660a4a2e0127'
                . '6604528660027cff41fa002e2d4c0142508f4e734e714e71',
            ) . str_repeat("\0", 40);
            $guest = $machine->startHunk(self::codeHunk($code), 'absolute allocation split write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocAbsPreservesTheSystemChunkOutsideItsSplit(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Split the first system chunk in RAM, then reserve eight bytes
            // in its interior. The second chunk must retain its address and size.
            $code = pack(
                'H*',
                '2c780004266e0142286b00104bec00202a94282c000498bc000000202b44'
                . '0004288d297c0000002000042a2b001c43ec000870084eaeff3443ec0008'
                . 'b089663245ec0010b5d4662a0cac0000000800046620bbd2661c0caa0000'
                . '001000046612b8ad0004660c5185baab001c6604702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocAbs preserves the system chunk outside its split');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocAbsKeepsTheOriginalSizeForAddMemList(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Donate the entire original 129-byte request even though Exec reserved 136 bytes.
            $code = pack(
                'H*',
                '2c780004286e0142226c001028497000303c00814eaeff34b9c066'
                . '2a204093c97000303c0081720374094eaefd9643ec00284eaefdea'
                . '0c80000000036608b1cc6604702a4e7570294e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'absolute allocation donated at its original size');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocMemClearExposesTheOuterCounterAndAcceptsARepairedLoopCount(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The first write faults after the low counter wraps; recovery reduces the count.
            $code = pack(
                'H*',
                '2c78000441fa00722d48ff3641fa006e21c800082a7c00200000243c11223344'
                . '263c556677887e0070084840720548414eaeff3abbc0663c0c87000000016634'
                . '0c8211223344662c0c8355667788662443fa006e4a99661c4a9966184a996614'
                . '4a996610b1c9660c0c91ffffffff6604702a4e7570294e75200d4e750c570001'
                . '66300caf00200000000266260c6f20c10006661e3c2f00080246001f0c460014'
                . '66100c820005ffff66084a836604528760027eff41fa000a74017600508f4e73'
                . 'ffffffffffffffffffffffffffffffffffffffff',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocMem clear counter recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1 $mode */
    #[TestWith([0], 'successor link')]
    #[TestWith([1], 'puddle flag')]
    public function testGuestAllocPooledResumesARepairedPuddleListRead(int $mode): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Repair the live node cursor in the guest bus-error handler.
            $code = pack(
                'H*',
                '2c78000470007240d24174404eaefd482840204c70084eaefd3c2a0050852a54'
                . '7c001c3a0090207c004000004a066708207c001ffff82095288841fa003621c8'
                . '00087e00204c70084eaefd3c0c8700000001661ab08566160cad00000068001c'
                . '660c0c82000000406604702a4e7570294e750c570011662e4a0666140caf0040'
                . '0000000266200c6f26130006661860120caf002000000002660c0c6f4aa80006'
                . '6604528760027eff288d264d204d7410508f4e73',
            ) . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'pool list recovery');
            $exec->run();
            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledResumesClearWithoutRepeatingEarlierWrites(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // A private puddle returns a block crossing RAM; recovery changes the fill value.
            $code = pack(
                'H*',
                '2c780004700148407240d24174404eaefd482840204c70084eaefd3c26542a7c'
                . '001ffff8274d0010277c00000010001c42952b7c00000010000441fa008021c8'
                . '000845fa00c824bcffffffff257cffffffff00047e00243c11223344263c5566'
                . '77882c0b204c70104eaefd3cbbc066480c870000000166400c82112233446638'
                . '0c83556677886630b7c6662c41fa007eb5c866240c9513579bdf661c4aad0004'
                . '66160c9212345678660e0caa1234567800046604702a4e7570294e750c570001'
                . '66400caf00200000000266360c6f22c30006662e0c800001000066260c810001'
                . '0000661e4a83661a4a9566164aad000466102abc13579bdf263c123456785287'
                . '60027eff43fa0006508f4e730000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocPooled clear fault recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocMemResumesClearAfterPermitWithoutRepeatingEarlierWrites(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The patched reverse allocation returns a block that crosses the RAM boundary.
            $code = pack(
                'H*',
                '2c78000441fa00902d48ff3641fa008c21c8000849fa00da28bcffffffff297c'
                . 'ffffffff00042a7c001ffff82abcffffffff2b7cffffffff00047e00243c1122'
                . '3344263c556677887010720548414eaeff3abbc0663c0c870000000166340c95'
                . '13579bdf662c0c821122334466240c8355667788661c4aad000466160c941234'
                . '5678660e0cac1234567800046604702a4e7570294e75200d4e750c2e00ff0127'
                . '66460c57000166400caf00200000000266364a9566324aad0004662c0c6f20c1'
                . '000666240c8200050000661c0c830002000066144a8166102abc13579bdf223c'
                . '12345678528760027eff204c508f4e730000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocMem clear fault recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2|3 $mode */
    #[TestWith([0], 'unmapped MemList successor')]
    #[TestWith([1], 'unmapped MemHeader free count')]
    #[TestWith([2], 'unmapped reverse allocation chunk size')]
    #[TestWith([3], 'unmapped MemHeader attributes')]
    public function testGuestAllocMemResumesTheProtectedSearch(int $mode): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Repair the live scan operand and verify the allocation and nesting after return.
            $code = pack(
                'H*',
                '2c780004286e014247fa016e4bfa018a41ee01462688274d001027'
                . '4d001441ed0020274800182b7c000000200004277c00000020001c'
                . '377c0001000e41fa00b621c8000841fa01727c001c107e0072017a'
                . '4048454a0667340c06000267242a3c001fffe40c06000366062a3c'
                . '001ffff2204520930c0600036712317c0001000e600a274500102a'
                . '0b08c100122d4501424eaeff7c7008243c11223344263c55667788'
                . '4eaeff3a2d4c01420c8700000001663e0c821122334466360c8355'
                . '667788662e0cab00000018001c66244a2e0127661e0c0600026604'
                . '4bed0018bbc066104eaeff760c2e00ff01276604702a4e7570294e'
                . '750c570011666e0c2e0001012766660c8300000008665e4a066614'
                . '0caf00400000000266500c6f4a900006664860420c06000267240c'
                . 'af00200000000266360c060003670a0c6fb6a80006662860220c6f'
                . '30280006661e60180caf00400004000266120c6fb6a90006660a22'
                . '4d274d0010528760027eff2d4b0142204b508f4e734e714e71',
            ) . str_repeat("\0", 64) . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocMem scan recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocMemPreservesItsRequestAcrossRepairedNestingAccesses(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Forbid sees the live request and saved registers on USP. Repair
            // A6 and the scan cursor, then fault Permit after the allocation.
            $code = pack(
                'H*',
                '2a780004266dff3c49fa01b645fa017243fa018e25490010257c0000'
                . '0020001c237c00000020000441ea00042488357c0001000e297c0050'
                . '00000142197c0002012741fa005c21c800087e002c7c004000007008'
                . '7201243c11223344263c556677884e93bdcc66340c2d00ff0127662c'
                . '0c2c0002012766240c8700000003661c41fa011eb1c066140c821122'
                . '3344660c0c83556677886604702a4e7570ff4e754a8766660caf0040'
                . '01270002660000bc0c6f522e0006660000b2b1fc00400142660000a8'
                . '4e690c91112233446600009c0ca9556677880004660000900ca90000'
                . '0008000c660000840ca90000000100106600007841faff6eb1e90018'
                . '6600006c2c4c41ec01426000005c0c8700000002672c0caf00500000'
                . '0002664e0c6f4a90000666460c2c00030127663e0c2d00ff01276636'
                . '204a2c7c0040000060260caf00400127000266220c6f532e0006661a'
                . '0caa00000018001c661041fa0044b1c066082c4c5287508f4e7341fa'
                . 'ff302f48000a4e6943e900184e61508f4e734e71',
            ) . str_repeat("\0", 32 + 32 + 0x14E);
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocMem request and nesting fault recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 8|32 $length */
    #[TestWith([8], 'split the selected chunk')]
    #[TestWith([32], 'unlink the selected chunk')]
    public function testGuestAllocatePreservesTheLiveSystemChunkSuccessor(int $length): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Split the first free chunk in guest RAM, then allocate from
            // its front and inspect the successor and the remaining sizes.
            $code = pack(
                'H*',
                '2c780004206e0142286800104bec00202a94282c00040484000000202b44'
                . '0004288d297c00000020000443fa00607c001c1120062e28001c4eaeff46'
                . 'b08c6648b3cc66449e86bea8001c663cb8ad00046636246800100c860000'
                . '0020672247f46800b5cb6622bbd2661e0caa00000018000466140c810000'
                . '0018660c702a4e75b5cd6604b28c67f470ff4e75',
            ) . chr($length);
            $guest = $machine->startHunk(self::codeHunk($code), 'Allocate keeps a live system chunk successor');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocateResumesTheFreeCountReadWithTheRepairedHeader(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Vector two repairs A0 and the caller checks the reserved chunk and free count.
            $code = pack(
                'H*',
                '2c78000449fa00724bfa008e294d0010297c00000020001c2b7c00'
                . '000020000441fa003221c80008207c001fffe470087c004eaeff46'
                . '0c86000000016612bbc0660e0cac00000018001c6604702a4e7570'
                . '294e750c57001166160caf002000000002660c0c6fb0a800066604'
                . '528660027cff204c508f4e73',
            ) . str_repeat("\0", 64);
            $guest = $machine->startHunk(self::codeHunk($code), 'Allocate free-count bus fault recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocateKeepsTheLengthRepairedBeforeRounding(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler changes 129 to 133. Both round to 136, and the
            // original request size controls the later AddMemList donation.
            $code = pack(
                'H*',
                '2c780004286e014241fa006221c80008207c001fffe4203c00000081'
                . '7e004eaeff464a8067420c8700000001663a2a40204d43fa0064203c'
                . '00000085720374094eaefd96bbee0142661e43ed00204eaefdea0c80'
                . '00000003660e0cad00000060001c6604702a4e7570ff4e750caf0020'
                . '00000002661a0c6fb0a8000666120c8000000081660a203c00000085'
                . '7e0160027efe204c508f4e7361646a757374656420616c6c6f636174'
                . '696f6e00',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'Allocate keeps a repaired byte count');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'unmapped chunk size')]
    #[TestWith([true], 'unmapped tail after updating the predecessor link')]
    public function testGuestAllocateResumesAChunkSplitWithoutRepeatingEarlierWrites(bool $write): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Repair the live chunk or tail address and inspect the completed split.
            $code = pack(
                'H*',
                '2c78000449fa010a4bfa012641fa009e21c8000841fa01427c001c'
                . '107e00297c00000020001c4a066612297c0040000000102b7c0000'
                . '0020000460142a7c001ffff842952b7c000000200004294d001020'
                . '4c7008247c12345678267c234567894eaeff46bbc066400c870000'
                . '000166380c810000001866300cac00000018001c6626b5fc123456'
                . '78661eb7fc234567896616206c00104a90660e0ca8000000180004'
                . '6604702a4e7570294e750cac00000020001c66524a0666200c5700'
                . '1166480caf004000040002663e0c6fb0a900066636224d294d0010'
                . '602a0c57000166280caf002000000002661e0c6f26d1000666160c'
                . 'ac002000000010660c47fa0052294b0010528760027eff508f4e73'
                . '4e71',
            ) . str_repeat("\0", 72) . chr((int) $write);
            $guest = $machine->startHunk(self::codeHunk($code), 'Allocate chunk split recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestZeroLengthAllocAbsResumesTheHeadChunksFreeCountWrite(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // A zero-byte reservation starts at a chunk boundary. Trace the
            // chunk-size read and fault the following free-count update.
            // V40 leaves the chunk linked to itself when the write completes.
            $code = pack(
                'H*',
                '2c780004286e01424bfa00d641ee01462a882d4d014247fa00e82b4b'
                . '00102b4b001441eb00202b4800182b7c00000020001c277c00000020'
                . '000441fa006021c8002441fa006e21c800082f0d4bfa00484eaeffe2'
                . '2a5f224b7c0070004eaeff342d4c0142b7c0662a0c86000000016622'
                . 'b7ed0010661c0cab00000020000466120cad00000020001c6608b7d3'
                . '6604702a4e7570ff4e75005780004e730caf00000dbc0002660a207c'
                . '0040000002577fff4e730caf0040001c0002661a0c6f91a800066612'
                . '0cad00000020001c66084a8066047c0160027cfe204d508f4e734e71',
            ) . str_repeat("\0", 64);
            $guest = $machine->startHunk(self::codeHunk($code), 'zero-byte absolute allocation with a repaired free-count write');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestZeroLengthAllocAbsSplitsTheFreeChunkUntilANeighbourIsFreed(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // An interior zero-byte reservation creates two chunks with the same
            // total free count. A subsequent free next to the split coalesces them.
            $code = pack(
                'H*',
                '2c780004203c0000010072014eaeff3a4a80670000902640204b43fa'
                . '008c203c00000100720374094eaefd96246b001449ea0020224c7000'
                . '4eaeff34b9c06664b9d266600caa00000020000466560cac000000c0'
                . '0004664c0cab000000e0001c66424bea0018224d70104eaeff344a80'
                . '6632224d70084eaeff34bbc06626224d70084eaeff2e4a92661a0caa'
                . '000000e000046610224d70104eaeff34bbc06604702a4e7570ff4e75'
                . '73706c6974206669787475726500',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'zero-byte absolute allocation');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([534, 0x4E71], 'TypeOfMem')]
    #[TestWith([216, 0x2248], 'AvailMem')]
    public function testGuestMemoryQueriesProtectTheListAtTheLiveExecBase(int $vector, int $repair): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The alternate MemList starts with an unmapped successor. The
            // handler inspects both nesting bytes and repairs the live cursor.
            $code = pack('H*', '2a7800044dfa005c41fa003621c800081d7c00ff01272d7c004000000142227c000080004ead')
                . pack('n', -$vector)
                . pack('H*', '0c2e00ff0127660c0c2d00ff0127660420064e7570ff4e757c014a2e0127670254860c2d00ff01276702588641ee01462d480142')
                . pack('n*', $repair, 0x508F, 0x4E73)
                . str_repeat("\0", 0x14E);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory query at the supplied ExecBase');
            $exec->run();

            self::assertSame(1, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestTypeOfMemExposesTheHeaderCursorAndPermitsScheduling(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Schedule sees a successful lookup. An unsuccessful lookup under an
            // outer Forbid still leaves A0 at the tail and exposes Permit flags.
            $code = pack(
                'H*',
                '2c78000449fa00a4266e01427800382b000e296effd8000441fa006c'
                . '2d48ffd8226b00143d7c800001244eaefdea0c140001664eb084664a'
                . 'b1cb6646b3eb001466404eaeff7c327cffff4eaefdea4eaefdf00c80'
                . '00000004662845ee0146b1ca6620b2fcffff661a4a2e012766144eae'
                . 'ff76327cffff4eaefdea4a806604702a4e7570ff4e75b0846616b1cb'
                . '6612b3eb0014660c0c2e00ff012766045214600418bc00ff2f2c0004'
                . '4e75',
            ) . str_repeat("\0", 8);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory type results and scheduling');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestTypeOfMemFindsALowerPriorityDonatedRegion(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // An AddMemList donation keeps its attributes even when the broad system header precedes it.
            $code = pack(
                'H*',
                '2c780004203c0000010072004eaeff3a4a80672c2840204093c920'
                . '3c00000100720174804eaefd9643ec00204eaefdea0c8000000001'
                . '6608b1cc6604702a4e7570294e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'TypeOfMem after AddMemList at lower priority');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'edited lower bound')]
    #[TestWith([1], 'edited upper bound')]
    public function testGuestTypeOfMemHonoursEditedSystemBoundsOverADonation(int $upper): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Narrow the first header around a lower-priority donation.
            // Restoring the default bounds should restore donation precedence.
            $code = pack('n', 0x7E00 | $upper) . pack(
                'H*',
                '2c780004266e01427201203c000001004eaeff3a4a8067682840204093c9'
                . '203c00000100720174f04eaefd964a07660a2c2b0014274c0014600c2c2b'
                . '001845ec0100274a001843ec00284eaefdea4a0766062746001460042746'
                . '0018b1cb66200c8000000005661843ec00284eaefdeab1cc660c0c800000'
                . '00016604702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'memory type over explicitly edited system bounds');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestTypeOfMemUsesTheMemoryListAtTheSuppliedBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Call the saved vector with a private ExecBase and check both range endpoints.
            $code = pack(
                'H*',
                '2c780004266efdec45fa00564dfa007241ee014624882d4a0142357c'
                . '4321000e257c000080000014257c000080800018227c000080004e93'
                . '0c8000004321661cb1ca6618227c000080804e934a80660c45ee0146'
                . 'b1ca6604702a4e7570294e75',
            ) . str_repeat("\0", 32 + 0x14E);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory type lookup at the supplied ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0], 'unmapped successor read under nested Forbid')]
    #[TestWith([1], 'unmapped lower bound inside the selected header')]
    #[TestWith([2], 'unmapped upper bound after comparing the lower bound')]
    public function testGuestTypeOfMemResumesFaultingHeaderReads(int $mode): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Vector two checks the faulting read and repairs the live header and query.
            // The caller verifies the result, retained cursors and restored task nesting.
            $code = pack(
                'H*',
                '2c780004286e01427800382c000e242c0014224252822c38000841fa'
                . '008421c800087e0041fa00ec72001210660c4eaeff7c7a0176404843'
                . '60227a00263c001ffff00c010002660251832043208c0c0100026608'
                . '2142001453a800142d43014270ff4eaefdea21c600082d4c01420c87'
                . '000000016626b0846622b1cc661eb3c2661a4a85670a4a2e01276610'
                . '4eaeff760c2e00ff01276604702a4e7570294e750c570011665eba2e'
                . '012766584a806654b1c366504a8567140caf00400000000266420c6f'
                . '4a900006663a60340c01000267140caf00200004000266280c6fb3e8'
                . '00066620601a0caf00200000000266140c6fb3e80006660c082f0002'
                . '00096704528760027eff2d4c0142204c2242508f4e73',
            ) . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory type bus fault recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2|3 $mode */
    #[TestWith([0], 'unmapped header successor test')]
    #[TestWith([1], 'unmapped free-byte count')]
    #[TestWith([2], 'unmapped upper bound in MEMF_TOTAL')]
    #[TestWith([3], 'unmapped chunk size in MEMF_LARGEST')]
    public function testGuestAvailMemResumesFaultingReads(int $mode): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The handler checks the live aggregate, raw frame and saved caller stack.
            // It repairs the operand so the caller can verify the result and nesting.
            $code = pack(
                'H*',
                '2c780004286e01422c2c001c2a38000841fa00e221c8000841fa01'
                . 'fc780018107e007200704048404a04675c0c0400016608203c001f'
                . 'ffe4602c0c0400026616720848417c20dcac00189cac0014203c00'
                . '1fffe8601041fa01762008720248412c3c00001234204020944268'
                . '000e0c0400036614217c0040000000102146001c45fa016c254600'
                . '040c040001661041fa01662080217c00000321001c20082d400142'
                . '243c11223344263c556677884eaeff7c4eaeff2821c500082d4c01'
                . '42b086662e0c870000000166260c8211223344661e0c8355667788'
                . '66164a2e012766104eaeff760c2e00ff01276604702a4e7570294e'
                . '750c570011660000a80c2e000101276600009e0c040001660c0c82'
                . '000003216600008e60064a82660000864e6d0c9511223344670460'
                . '0000784a0466180caf004000000002660000680c6f4a9100066600'
                . '005e60560c04000367340caf0020000000026600004a0c04000267'
                . '0c0c6fd4a900066600003a60320c6fd0a900066600002e0c800000'
                . '002066000024601c0caf004000040002660000160c6f2028000666'
                . '00000c4a8366000006528760027eff2d4c01420c0400036604204a'
                . '6018224c0c04000267102c2c001c0c040001660606860000032150'
                . '8f4e73',
            ) . str_repeat("\0", 72) . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'available memory bus fault recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'edited lower bound excludes the donation')]
    #[TestWith([1], 'edited upper bound excludes the donation')]
    public function testGuestAvailMemTotalsEditedSystemBoundsWithoutDeductingADonation(int $upper): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Check the FAST-only and aggregate totals after editing
            // the system bounds and again after restoring the defaults.
            $code = pack('n', 0x7E00 | $upper) . pack(
                'H*',
                '2c780004266e01422a2b00189aab00140685000000207201203c00000100'
                . '4eaeff3a4a80677e2840204093c9203c00000100720174f04eaefd964a07'
                . '660e2c2b001445ec0100274a001460082c2b0018274c0018282b001898ab'
                . '0014068400000020223c000800044eaeff28b0846634068400000100223c'
                . '000800014eaeff28b08466204a07660627460014600427460018223c0008'
                . '00014eaeff28b0856604702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'memory totals for edited system bounds');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAvailMemScansVisibleHeadersAndAlertsOnAnIncorrectFreeCount(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // A donated region has an inconsistent chunk sum. Check the three
            // query modes, the recoverable alert, and the following Schedule.
            $code = pack(
                'H*',
                '2c78000449fa01b4203c0000010072014eaeff3a4a80670000f62640'
                . '204b43fa018e203c00000100720374094eaefd96246b0010257c0000'
                . '00a00004277c000000c8001c296effd8000441fa01262d48ffd841fa'
                . '00be2d48ff967c017203207c123456784eaeff2848e780004eaefdf0'
                . '28004cdf00010c80000000c8660000900c840000001066000086b1fc'
                . '12345678667c7c02223c000800034eaeff280c800000010066684bee'
                . '0146b3cd66607c03223c000a0003243c22334455263c667788992e3c'
                . '112233444eaeff280c140001663c0c2c0001000166340c80000000a0'
                . '662c0c822233445566240c8366778899661c0c87112233446614b3cd'
                . '6610b1ca660c0c2e00ff01276604702a4e7520064e750c870100000c'
                . '66524a2e0127664cb3cb6648b1ca66444a8066400c81000a00036638'
                . '0c82000000a066300c83000000a066280caf112233440004661e0caf'
                . '22334455000866140caf66778899000c660a52143d7c800001244e75'
                . '18bc00ff4e750c2e00ff0127662841ee0146b3c8204a661e0c800000'
                . '000166160c82000000a0660e0c83000000a06606522c00016006197c'
                . '00ff00012f2c00044e75666978747572652072616d',
            ) . str_repeat("\0", 9);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory query and consistency alert');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAvailMemFollowsTheHeaderReturnedByTheConsistencyAlert(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Alert changes the largest result and moves A1 to the second
            // header. Its successor is the tail, so the second header is skipped.
            $code = pack(
                'H*',
                '2c78000445ee014247fa00b449fa00d041fa00ec27480010217c0000'
                . '00500004277c00000078001c377c0001000e41fa00d629480010217c'
                . '000000900004297c00000090001c397c0001000e2a12282a000843ea'
                . '0004248b254c0008268c274a00042889294b00042a6eff9641fa0038'
                . '2d48ff967c00223c000200014eaeff282d4dff962485254400080c86'
                . '0000000166280c8000000060662041ea0004b3c86618702a4e75b3cb'
                . '660e0c870100000c66065286224c74604e7570ff4e75',
            ) . str_repeat("\0", 80);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory query follows the live header cursor');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0, 512, 0x12345609], 'donated block becomes the head of the list')]
    #[TestWith([0xFF01, 191, 0x123456FF], 'available RAM is inserted after the system header')]
    public function testGuestAddMemListPublishesItsInsertionRegistersBeforeScheduling(int $base, int $size, int $priority): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, memorySize: 0x10000);
            // Schedule sees the fully linked header, its first chunk and the insertion registers.
            $code = pack(
                'H*',
                '2c78000447fa01202c2b00084a936612202b000472004eaeff3a4a8067'
                . '7e2840600228532e0c0687000000270287fffffff8280cd8ab00040284'
                . 'fffffff82a040285ffffff001a0645ee01424a066e022452276effd800'
                . '0c41fa00a62d48ffd83d7c80000124204c43fa00b0202b0004223cabcd'
                . '020324064eaefd966122661c0c2b0001001066147008223c000002004e'
                . 'aeff3ab0876604702a4e7570ff4e75b08a665ab1ca6656b3cc6652b285'
                . '664eb486664ab9d26646b5ec000466400c2c000a00086638bc2c000966'
                . '320c6c0203000e662abeac00106624beac0014661eb8ac001866182604'
                . '9687b6ac001c660e2f0a24474a926604b6aa0004245f4e750c2e00ff01'
                . '27660c2f0361946604522b0010261f2f2b000c4e756669787475726520'
                . '52414d00',
            ) . pack('N*', $base, $size, $priority, 0, 0);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory list insertion before scheduling');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAddMemListRecoversTheHeaderWriteAndLinksTheLiveMemoryList(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Recover the first header store and the initial Enqueue scan,
            // then check the aligned chunk and the alternate list's links.
            $code = pack(
                'H*',
                '2a780004266d01424dfa00f645ee014241ea000424bc00400000254a00081d7c00ff0127287c001ff101'
                . '41fa00ac21c80008207c0040000043fa00b6203c000000bf223cabcd0203243c123456ff7e004eb81596'
                . '0c87000000026676b7ed01426670b9d2666cb9ea00086666b5ec0004666041ea0004b1d466580c2e00ff'
                . '012766500c6c0aff000866480c6c0203000e66400cac001ff128001066360cac001ff1280014662c0cac'
                . '001ff1c0001866220cac00000098001c6618206c00104a9066100ca800000098000466062c4d702a4e75'
                . '2c4d70ff4e7552870c87000000016604204c600641ea00042488508f4e73646f6e617465642072656769'
                . '6f6e',
            ) . str_repeat("\0", 338);
            $guest = $machine->startHunk(self::codeHunk($code), 'AddMemList header write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCanDonateRAMAndAllocateFromItsTypedRegion(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Donate an allocated Fast block as a higher-priority Chip region, inspect its
            // MemHeader, and allocate and free through the system and header-level vectors.
            $program = pack(
                'H*',
                '000003f3000000000000000100000000000000000000004c000003e9'
                . '0000004c2c78000472034eaeff284a806600010c203c000004007205'
                . '4eaeff3a4a80670000fa2a40204d43fa00f6203c0000040072037409'
                . '4eaefd96bbee0142660000dc0c6d0a090008660000d20c6d0003000e'
                . '660000c849ed0020b9ed0010660000bcb9ed0014660000b4223c0008'
                . '00034eaeff280c8000000400660000a0700b72004eaeff3ab08c6600'
                . '0092224c4eaefdea0c80000000036600008243ed00305289700c4eae'
                . 'ff3441ed0030b088666c204d70074eaeff4647ed0040b08b665c204d'
                . '224b70074eaeff40223c000600034eaeff280c80000003c066407008'
                . '223c000500034eaeff3a45ed03f8b08a662c224a70084eaeff2e43ed'
                . '0030700d4eaeff2e224c700b4eaeff2e72034eaeff280c80000003e0'
                . '660470004e7570ff4e756669787475726520636869702052414d0000'
                . '000003f2',
            );
            $guest = $machine->startHunk($program, 'donate a guest memory region');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0, 0], 'system double free')]
    #[TestWith([0, 8], 'system overlap')]
    #[TestWith([1, 0], 'private double free')]
    #[TestWith([1, 8], 'private overlap')]
    public function testGuestDoubleAndOverlappingFreesDispatchTheV40Alerts(int $privateHeader, int $overlapOffset): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // A patched Alert checks the code and Forbid nesting. The free list must
            // be unchanged after rejection, and an unaligned whole-block free must work.
            // Each AllocMem call sets D1 because the previous call returns a chunk result there.
            $code = pack('n*', 0x2C78, 4, 0x7C00 | $privateHeader, 0x7A00 | $overlapOffset) . pack(
                'H*',
                '47fa010641fa00d22d48ff967e394a866618286e0142'
                . '701072004eaeff3a2a40701072004eaeff3a604649fa00e041fa00fc20085e80'
                . '0280fffffff82040294800102948001443e8003029490018297c00000030'
                . '001c217c000000300004204c70104eaeff462a40204c70104eaeff46260d'
                . '6752068300000010b0836648224d70106146282c001c224dd3c57010613a'
                . 'b8ac001c66300c870000003966280c2e00ff012766200c930000002a6618'
                . '43ed001370096114068400000010b8ac001c6604702a4e7570ff4e754a86'
                . '66044eeeff2e204c4eeeff404a85660a0c8701000009661c60080c878100'
                . '0005661272009206b22e0127660826bc0000002a4e7526bcffffffff4e75',
            ) . str_repeat("\0", 92);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory free alerts and rounding');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'double free')]
    #[TestWith([8], 'overlap')]
    public function testGuestFreePooledReportsConflictsInsideASmallPuddle(int $overlapOffset): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $code = pack('n*', 0x2C78, 4, 0x7A00 | $overlapOffset) . pack(
                'H*',
                '45fa009441fa005e2d48ff967e397000724074204eaefd48'
                . '4a8067442840204c70104eaefd3c4a8067362a40204c70104eaefd3c4a80'
                . '6728204c224d70104eaefd36204c224dd3c570104eaefd360c8700000039'
                . '660a204c4eaefd4220124e7570ff4e7541fa00300c2e00ff0127661e4a85660a0c87'
                . '01000009661260080c8781000005660820bc0000002a4e7520bcffffffff'
                . '4e7500000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'conflicting small pool free');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param 0|1|2 $mode */
    #[TestWith([0], 'Deallocate walks an unmapped chunk link')]
    #[TestWith([1], 'Deallocate merges an unmapped successor after linking the new chunk')]
    #[TestWith([2], 'FreeMem resumes the merge while Forbid remains in effect')]
    public function testGuestDeallocateResumesFaultingReadsAndCoalescesOnce(int $mode): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Repair the live free-list cursor or the merge source and verify the resulting chunk.
            $code = pack(
                'H*',
                '2c780004266e014249fa01464bfa016241fa00ca21c8000841fa01'
                . '7e7c001c107e00297c004000000010297c00000018001c227c0050'
                . '00004a06671c2a7c001ffff8224d297c00200000001041fa014221'
                . '7c000000180004204c7008263c12345678247c012345670c060002'
                . '662841ee01462888294d0014297c0020002000182d4c01424eaeff'
                . '2e2d4b01420c2e00ff0127664460044eaeff400c87000000016636'
                . 'b3cd6632bbec0010662c4a9566280cad000000200004661e0cac00'
                . '000020001c66140c8312345678660cb5fc012345676604702a4e75'
                . '70294e750c57001166640c06000266064a2e012766584a06662a0c'
                . 'af004000000002664a0c6f261200066642224d45ec001041ed0008'
                . '2488217c000000180004204c60260caf00200000000266200c6f22'
                . '9200066618bbec001066120cad000000080004660845fa00505287'
                . '60027eff508f4e734e714e71',
            ) . str_repeat("\0", 72) . chr($mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'deallocation bus fault recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0, 32, false], 'whole allocation')]
    #[TestWith([8, 8, false], 'interior subrange')]
    #[TestWith([0, 48, true], 'retired raw message port')]
    #[TestWith([0, 32, false, true], 'release observer frees a second block')]
    #[TestWith([0, 48, false, true, true], 'release observer runs after both blocks are retired')]
    public function testGuestDeallocateReleasesAnotherTasksSharedSystemAllocation(
        int $offset,
        int $size,
        bool $port,
        bool $nestedRelease = false,
        bool $joined = false,
    ): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            $memory = new \ReflectionProperty(Machine::class, 'memory')->getValue($machine);
            self::assertInstanceOf(Memory::class, $memory);
            $allocations = new \ReflectionProperty(Machine::class, 'allocations')->getValue($machine);
            self::assertInstanceOf(GuestAllocations::class, $allocations);
            $ports = new \ReflectionProperty(Machine::class, 'ports')->getValue($machine);
            self::assertInstanceOf(GuestPorts::class, $ports);
            $length = $port ? $size : 32;
            $allocate = pack('n*', 0x2C78, 4, 0x7000 | $length, 0x223C, 1, 1, 0x4EAE, -198, 0x21C0, 0x600);
            if ($port) {
                $allocate .= pack('n*', 0x2240, 0x137C, 2, 14, 0x4EAE, -354, 0x2278, 0x600, 0x4EAE, -360);
            }
            if ($joined) {
                $allocate .= pack('n*', 0x7010, 0x7201, 0x4EAE, -198, 0x21C0, 0x608);
            }
            $allocate .= pack('n*', 0x7001, 0x4EAE, -318, 0x702A, 0x4E75);
            $owner = $machine->startHunk(self::codeHunk($allocate), 'shared allocation owner');
            $exec->run();
            $address = $memory->readLong(0x600);
            $freed = $address + $offset;
            if ($joined) {
                self::assertSame($address + $length, $memory->readLong(0x608));
            }
            if ($port) {
                self::assertInstanceOf(MsgPort::class, $ports->resolve($address));
            }
            $releases = [];
            $spare = $nestedRelease ? $memory->reserve(16) : 0;
            $header = $memory->readLong($memory->readLong(4) + 0x142);
            $freeBytes = 0;
            $observe = static function () use ($memory, $allocations, $owner, $address, $freed, $size, $spare, $header, &$releases, &$freeBytes): void {
                $releases[] = [
                    $memory->blockContaining($freed, $size),
                    $allocations->accessibleSize($owner, $address),
                    $allocations->accessibleSize($owner, $freed + $size),
                ];
                self::assertSame($memory->available(largest: false), $memory->readLong($header + 28));
                if ($spare !== 0) {
                    $memory->release($spare);
                }
                $freeBytes = $memory->available(largest: false);
            };
            $memory->observeRelease($freed, $joined ? $length : $size, $observe);
            $expectedRelease = $offset === 0 ? [[null, 0, 0]] : [[null, 8, 16]];

            // Return the shared range to the system header, immediately
            // allocate it again, then keep the new allocation alive.
            $release = pack(
                'n*',
                0x2C78, 4, 0x206E, 0x142, 0x2678, 0x600, 0x47EB, $offset,
                0x224B, 0x7000 | $size, 0x4EAE, -192, 0x21E8, 28, 0x604,
                0x224B, 0x7000 | $size, 0x4EAE, -204, 0xB7C0, 0x660A,
                0x7002, 0x4EAE, -318, 0x702A, 0x4E75, 0x70FF, 0x4E75,
            );
            $recipient = $machine->startHunk(self::codeHunk($release), 'shared allocation recipient');
            $exec->run();
            self::assertSame($expectedRelease, $releases);
            self::assertSame($freeBytes, $memory->readLong(0x604));
            self::assertSame($freed, $memory->blockContaining($freed, $size));
            if ($port) {
                self::assertNull($ports->resolve($address));
            }

            $exec->signal($owner, 1);
            $exec->run();
            self::assertSame(42, $machine->exitCode($owner));
            self::assertSame($freed, $memory->blockContaining($freed, $size));
            if ($offset !== 0) {
                self::assertNull($memory->blockContaining($address, 1));
                self::assertNull($memory->blockContaining($freed + $size, 1));
            }

            $exec->signal($recipient, 2);
            $exec->run();
            self::assertSame(42, $machine->exitCode($recipient));
            self::assertNull($memory->blockContaining($freed, $size));
            self::assertSame($expectedRelease, $releases);
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'Deallocate resumes a system heap walk')]
    #[TestWith([true], 'FreeMem resumes a system heap walk under Forbid')]
    public function testGuestSystemDeallocationResumesBeforeReleasingOwnership(bool $freeMem): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Redirect the live free to an owned block, then reserve that exact range again.
            $code = pack(
                'H*',
                '2c780004286e0142701072004eaeff3a4a806700009e2a402a2c00'
                . '10282c00182678000841fa009021c8000841fa00e674001410297c'
                . '004000000010227c00500000204c70107e00263c12345678247c23'
                . '4567894a02670e297c0060000000184eaeff2e60044eaeff4021cb'
                . '0008294400180c870000000166380c83123456786630b5fc234567'
                . '8966280c2e00ff01276620b3cd661c068600000010bcac001c6610'
                . '224d70104eaeff34bbc06604702a4e7570294e750c570011663a0c'
                . 'af00400000000266300c6f2612000666280c80000000106620b5fc'
                . '0040000066184a0267084a2e0127660e60080c2e00ff0127660452'
                . '8760027eff2c2c001c2944001845ec00100c920040000066022485'
                . '224d508f4e73',
            ) . chr((int) $freeMem);
            $guest = $machine->startHunk(self::codeHunk($code), 'system deallocation bus fault recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, false], 'Deallocate predecessor link')]
    #[TestWith([true, false], 'FreeMem predecessor link')]
    #[TestWith([false, true], 'Deallocate free count')]
    #[TestWith([true, true], 'FreeMem free count')]
    public function testGuestSystemDeallocationResumesAPublicationWrite(bool $freeMem, bool $freeCount): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Fault the next write after the successor was copied or after the
            // new chunk was linked. Repair its destination in the bus handler.
            $faultHandler = $freeCount
                ? '32000267104bfaffc2bbef0002660402577fff4e73207c003fffe460f2'
                    . '0caf00400000000266260c6fd1a80006661eb7ec001066180cab000000080004660e'
                    . 'b893660abcac001c66047e0160027efe204c508f4e73'
                : '18000267104bfaffc2bbef0002660402577fff4e73247c0040000060f2'
                    . '0c57000166200caf00400000000266160c6f24890006660eb893660abcac001c6604'
                    . '7e0160027efe45ec0010508f4e73';
            $code = pack(
                'H*',
                '2c780004286e0142266c0010224b70104eaeff34b7c0665e4beb0010'
                . 'bbec0010665441fa005c21c8002441fa007621c800084bfa00464eae'
                . 'ffe2282c00102c2c001c204c224b70087e004eae',
            ) . pack('n', $freeMem ? -210 : -192) . pack(
                'H*',
                '0c8700000001'
                . '6620b7ec0010661a0cab0000000800046610b893660c5086bcac001c'
                . '6604702a4e7570ff4e75005780004e730caf00000e'
                . $faultHandler,
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'resume system Deallocate publication');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSystemDeallocationResumesTheMergeBeforePublishingTheRange(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The handler sees the grown predecessor and repairs the missing successor.
            $code = pack(
                'H*',
                '2c7800044bfa007e4eaeffe2286e0142282c00182a44518d224d70'
                . '084eaeff34bbc0665c246c001020126704244060f8264a2a2b0004'
                . '2c2c001c41fa004a21c800082684204c224d70087e004eaeff400c'
                . '87000000016628b3cb66244a9366205085baab000466185086bcac'
                . '001c6610224d70084eaeff34bbc06604702a4e7570294e754e730c'
                . '5700116626b8af000266200c6f229200066618b8936614bcac001c'
                . '660e24055082b4ab00046604528760027eff45fa0006508f4e73',
            ) . str_repeat("\0", 8);
            $guest = $machine->startHunk(self::codeHunk($code), 'system heap successor recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'FreePooled saves the internal return and the caller A3')]
    #[TestWith([1], 'FreeMem saves the internal return and holds Forbid')]
    #[TestWith([2], 'direct Deallocate exposes the caller return')]
    public function testGuestRepeatedFreeAlertExposesTheDeallocateReturnFrame(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Alert checks the caller return address and changes the saved D7.
            // The pooled call also restores A3 from the stack word edited by the patch.
            $code = pack('n', 0x7E00 | $mode) . pack(
                'H*',
                '2c780004280741fa00de2d48ff964a8466347000724074204eaefd484a'
                . '80670000c22840204c70104eaefd3c4a80670000b22a00245442aa0020'
                . '204c224570104eaefd36601c701072004eaeff3a4a80670000902a0024'
                . '6e0142224570104eaeff2e2c0f267c223344552e3c9234567822455689'
                . '70094a84660c204c4bfa00064eaefd36601c0c8400000001660a4bfa00'
                . '064eaeff2e600a204a4bfa00064eaeff40bc8f663c0c87123456786634'
                . '123a00f00c010001662a4a8466120c80ffffffc0661eb7fc778899aa66'
                . '1660100c8000000010660cb7fc223344556604702a4e7570ff4e750c87'
                . '01000009660000b00caf923456780004660000a40c8000000010660000'
                . '9a0c810000000366000090b1ca6600008ab3c5660000844a84662abbef'
                . '001066780caf22334455000c666e41ef0014bc8866660c2e00ff012766'
                . '5e2f7c778899aa000c601c0c84000000016624bbef000c664641ef0010'
                . 'bc88663e4a2e012766384aaf00086732082f0000000b662a6016bbef00'
                . '08662241ef000cbc88661a0c2e00ff012766122f7c12345678000441fa'
                . '000a10bc0001204a4e75',
            ) . str_repeat("\0", 4);
            $guest = $machine->startHunk(self::codeHunk($code), 'repeated-free alert frame');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreeMemCarriesAlertRegistersAfterRepeatedFree(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // An adjacent allocated block keeps the released chunk separate.
            // The patched Alert checks the saved D7 and returns new D3 and D6.
            $code = pack(
                'H*',
                '2c780004701072014eaeff3a4a8067602640701072014eaeff3a4a806752224b70104eae'
                . 'ff2e41fa00302d48ff967c047e057606224b70104eaeff2e0c860000002a662c0c830000'
                . '002c66240c8700000005661c702a4e750c8701000009660e0caf00000005000466047c2a'
                . '762c4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'FreeMem live Alert registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0, 0], 'Deallocate overlaps the preceding chunk')]
    #[TestWith([1, 0], 'FreeMem overlaps the preceding chunk')]
    #[TestWith([2, 0], 'FreePooled overlaps the preceding chunk')]
    #[TestWith([0, 1], 'Deallocate overlaps the following chunk')]
    #[TestWith([1, 1], 'FreeMem overlaps the following chunk')]
    #[TestWith([2, 1], 'FreePooled overlaps the following chunk')]
    public function testGuestOverlappingFreeAlertExposesTheScanAndSavedRegisters(int $mode, int $overlapsNext): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Return sixteen bytes starting eight bytes before or after a free chunk.
            // The patched Alert checks the scan, any updated chunk links and the stack.
            $code = pack('n*', 0x7800 | $mode, 0x7C00 | $overlapsNext) . pack(
                'H*',
                '2c78000441fa00f62d48ff9647fa01d64a84674e0c840000000167467000724074204eae'
                . 'fd484a80670000ce2a40204d70104eaefd3c4a80670000be2a00204d70104eaefd3c4a80'
                . '670000ae4a8667022a002855204d224570104eaefd36204d604849fa018243fa01b52a09'
                . '0285fffffff822452945001041e9fff02948001441e9002029480018297c00000010001c'
                . '4291237c0000001000044a84670a41ee0142224c4eaeff10204c263c12345678247c2345'
                . '6789701022454a8666045089600251894a84660a4bfa00064eaeff40601a0c8400000001'
                . '660a4bfa00064eaeff2e60084bfa00064eaefd36baac00106606700010134e7570ff4e75'
                . '6a0000e4670000e0690000dc650000d87400d582660000d00c8781000005660000c60c80'
                . '00000010660000bcb1cc660000b64a86661eb5c5660000ac2405068200000010b6826600'
                . '009e5182b3c2660000966032240c068200000010b5c26600008624055082b682667c0482'
                . '00000010b3c26672b3d2666eba91666a0ca9000000100004666043ec0010b28966580caf'
                . '123456780004664e0caf23456789000866444a846608bbef000c663a6030bbef000c6732'
                . '0c8400000001660ebbef001066244a2e0127661e6014b7cc661843fa0018b3ef0010660e'
                . 'bbef0014660843fa000812bc002a4e75',
            ) . str_repeat("\0", 90);
            $guest = $machine->startHunk(self::codeHunk($code), 'fatal free alert frame');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreeMemAndFreeVecAcceptNullAndSetTheZeroFlag(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack(
                'H*',
                '2c780004207c1234567893c97008720944fc00104eaeff2e611a661470'
                . '08720944fc00104eaefd4e610a6604702a4e7570ff4e7524404eaefdf0'
                . '0c800000001466164a816612b1fc12345678660ab2fc00006604b4fc00'
                . '084e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'null memory frees');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'unmapped successor read')]
    #[TestWith([true], 'unmapped lower bound with a redirected free')]
    public function testGuestFreeMemResumesTheHeaderLookupBeforeFreeing(bool $bounds): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // The handler repairs the header and can redirect the address to the second busy block.
            $code = pack(
                'H*',
                '2c780004286e014247fa01264bfa014241ee01462688274d001441'
                . 'ed00202748001841ed00102748001070102740001c2140000441fa'
                . '009821c8000841fa0132780018107e007a4048454a04670a2a3c00'
                . '1ffff02045208b2d4501424eaeff7c224d70084eaeff2e2d4c0142'
                . 'b1cb665a0c870000000166524a2e0127664c0cab00000018001c66'
                . '424a046712508d0cad00000018000466324a95662e60120cad0000'
                . '00080004662241ed0010b1d5661abbeb00106614b3cd66104eaeff'
                . '760c2e00ff01276604702a4e7570294e750c570011664a0c2e0001'
                . '012766420c8000000008663ab1c56636bbc166324a0466140caf00'
                . '400000000266240c6f4a900006661c60160caf0020000400026610'
                . '0c6fb3e80006660843ed0008528760027eff2d4c0142204b508f4e'
                . '734e714e714e71',
            ) . str_repeat("\0", 64) . chr((int) $bounds);
            $guest = $machine->startHunk(self::codeHunk($code), 'FreeMem resumes the protected lookup');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreeMemRecoversTheNestingAccessesAtTheSuppliedExecBase(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Repair the base and cursor at Forbid. During the scan fault,
            // check both counters and invalidate A6 again to fault Permit.
            $code = pack(
                'H*',
                '2a780004266dff3049fa013645fa010243fa011e2549001441e90010'
                . '2548001841ea00042488297c005000000142197c0002012741fa0046'
                . '21c800087e002c7c0040000070084e93bdcc662c0c2d00ff01276624'
                . '0c2c00020127661c0c870000000366140caa00000008001c660ab3ea'
                . '00106604702a4e7570ff4e754a8766220caf00400127000266760c6f'
                . '522e0006666eb1fc0040014266662c4c41ec014260580c8700000002'
                . '672c0caf005000000002664c0c6f4a90000666440c2c00030127663c'
                . '0c2d00ff01276634204a2c7c0040000060240caf0040012700026620'
                . '0c6f532e000666180caa00000008001c660eb3ea001066082c4c5287'
                . '508f4e7341faff762f48000a508f4e734e714e71',
            ) . str_repeat("\0", 32 + 16 + 0x14E);
            $guest = $machine->startHunk(self::codeHunk($code), 'FreeMem with a repaired ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreeMemUsesTheFirstVisibleHeaderAndPublishesTheResultAtPermit(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Link a guest-owned MemHeader ahead of the system heap in MemList.
            // Schedule sees the coalesced chunks and the results from Deallocate.
            $code = pack(
                'H*',
                '2c78000447fa010249fa011e274c0010274c001445ec0040274a00187a'
                . '202745001c45ec0020288a7810294400042544000441ee0142224b4eae'
                . 'ff1045fa00c224aeffd841fa00882d48ffd841fa00a42d48ff422d48ff'
                . '787c0143ec00133d7c8000012470084eaeff2e6132662c163a00940c03'
                . '0001662243ec000370004eaeff2e45ec0003b3ca6610b28a660cb1cb66'
                . '084a806604702a4e7570ff4e75b1cb662ab3cc66260c8000000010661e'
                . '45eb0010b28a66164a9466120cac00000030000466080cab0000003000'
                . '1c4e7548e7c0e00c2e00ff0127660c61c2660845fa002452126002610a'
                . '4cdf07032f3a00124e7541fa001050d04e754e714e714e71',
            ) . str_repeat("\0", 104);
            $guest = $machine->startHunk(self::codeHunk($code), 'free a block through a guest-owned MemHeader');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreeMemProcessesPendingSchedulingBeforeTheBadAddressAlert(): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Schedule and Alert see the failed MemList search. Alert runs after
            // Permit has processed scheduling and can inspect the saved D7.
            $code = pack(
                'H*',
                '2c78000447fa00b826aeffd841fa006e2d48ffd841fa007c2d48ff962e'
                . '3c92345678227c040000003d7c8000012470084eaeff2e4eaefdf00c80'
                . '0000001866140c8792345678660c0c2b000200046604702a4e7570ff4e'
                . '750c2e00ff0127661a0c800000000866120c8104000000660ab3c16606'
                . '45ee0146b1ca4e7548e7c0e061d66606177c000100044cdf07032f134e'
                . '750c870100000f661c0caf923456780004661261b2660e0c2b00010004'
                . '6606177c000200047e00003c00104e750000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'bad address alert after Permit');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreeMemCanReleaseAnUnalignedSubrangeAndLaterFreeTheJoinedBlocks(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Return the middle of a block, reclaim it with AllocAbs, then free
            // all three adjacent allocations with one FreeMem call.
            $code = pack(
                'H*',
                '2c78000472004eaeff282800702872004eaeff3a4a8067522a402abc1234'
                . '56782b7cfedcba98002043ed000b700c4eaeff2e43ed00082a0970104eae'
                . 'ff34b08566280c951234567866200cadfedcba9800206616224d70284eae'
                . 'ff2e72004eaeff28b0846604702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'split and reunite a system allocation');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreeOutsideAMemoryHeaderRaisesThePatchedBadFreeAlert(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // FreeMem and small FreePooled requests each report AN_BadFreeAddr
            // without taking a Forbid around Alert or clobbering the caller's D7.
            $code = pack(
                'H*',
                '2c78000449fa008041fa00602d48ff967e49227c0400000070084eaeff2e'
                . '0c870000004966400c940000000166387000724074204eaefd484a80672a'
                . '2a40204d227c0400000070084eaefd360c870000004966120c9400000002'
                . '660a204d4eaefd42702a4e7570ff4e750c870100000f660c0c2e00ff0127'
                . '660452944e7528bcffffffff4e7500000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'bad address alerts from memory helpers');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param array{int, int, int, int, int, int} $request puddle, threshold, saved size, allocator CCR, outcome and final CCR */
    #[TestWith([[15, 5, 16, 0, 0, 0x10]], 'the allocator can update saved arguments')]
    #[TestWith([[15, 5, 16, 0, 1, 0x14]], 'allocation failure exposes the saved arguments')]
    #[TestWith([[0xFFFFFFFE, 16, 0, 0x10, 0, 0x10]], 'the puddle size rounds through zero')]
    #[TestWith([[5, 15, 0, 0, 2, 0x14]], 'an excessive threshold bypasses allocation')]
    public function testGuestCreatePoolExposesItsSavedArgumentsToAllocMem(array $request): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AllocMem checks the rounded request and changes both saved arguments.
            $code = pack(
                'H*',
                '2c78000447fa014e49fa012e4bfa014241fa00b02d48ff3c2c0f203c11'
                . '2233042213242b0004207c10203040227c2468ace044fc00104eaefd48'
                . '24404eaefdf0bc8f667ab4ab00046674b0ab0014666e0cab0000000200'
                . '1067480c150001665e0c810000004066564aab0010662ab5cc664cb1cc'
                . '664845ec0018b3ca66400cac02000401000c6636b2ac00106630b4ac00'
                . '14662a702a4e75b1fc02000401661e600e4a156618b2936614b0fc0000'
                . '660eb4fc00006608b3fc2468ace067d670ff4e7548e780004eaefdf0b0'
                . 'ab000c6660201f0c800000001866584a816654b0fc0000664eb4ab0004'
                . '664841ef0010bc886640202b0008b0af000466360caf11223304000866'
                . '2c2f7c0000004000042f7c0200040100081abc00014aab00106608200c'
                . '003c00104e757000003c00104e75588f50d570004e75',
            ) . str_repeat("\0", 28) . pack('N*', ...$request);
            $guest = $machine->startHunk(self::codeHunk($code), 'pool creation frame');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPoolLifecycleUsesTheLiveAllocatorAndCleanupVectors(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // AllocMem edits the threshold and both cleanup callbacks verify
            // that their caller return addresses lead back to guest code.
            $code = pack(
                'H*',
                '2a7800044dfa03dc49fa052847fa053c41ee014243e800042089214800081d7c00ff01273d7c4ef9ff3a'
                . '41fa008a2d48ff3c3d7c4ef9fd4e41fa00b02d48fd503d7c4ef9ff2e41fa00c22d48ff307c00203c1020'
                . '3040720d74054eb81548b9c0664e0c860000000166460cac10203040000c663c0cac0000001000106632'
                . '0cac000000070014662845ec0004b5d46620288b268a204c4eb815420c8600000003660e0c8000000049'
                . '66062c4d702a4e752c4d70ff4e750c970000080067280caf000000100004661e0caf1020304000086614'
                . '0c8000000018660c4a8166087c017407200c4e7570004e750c9700000800673ab3cb663641ec0004b1ca'
                . '662e0c860000000166267c024e7541faff8eb1d7661ab3cc66160c8000000018660e0c86000000026606'
                . '7c0370494e757cff4e75',
            ) . str_repeat("\0", 1058);
            $guest = $machine->startHunk(self::codeHunk($code), 'pool lifecycle at live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCreatePoolPreservesExtendWhenTheThresholdIsTooLarge(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack(
                'H*',
                '2c78000476005383207c112233447201740270004eaefd487800d9844a80'
                . '66120c8400000001660ab0fc00006604702a4e7570294e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool invalid threshold flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCreatePoolResumesAHeaderWriteAfterEarlierFields(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The final postincrement store faults after the earlier fields are visible.
            $code = pack(
                'H*',
                '2c78000441fa00742d48ff3c41fa007421c8000849fa008e7e00203c102030407240d28174204eaefd48'
                . '0c87000000016644b9c06640267c001fffec0c93001ffff066324aab0004662c0cab001fffec00086622'
                . '0cab10203040000c66180cab000000800010660e0cac0000002000146604702a4e7570ff4e75203c001f'
                . 'ffec4e750caf002000000002660c0c6f22c2000666047e0160027eff204c43ec0014508f4e73',
            ) . str_repeat("\0", 24);
            $guest = $machine->startHunk(self::codeHunk($code), 'pool creation header recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCreatePoolWritesTheTailPredecessorBeforeTheHeadAndTail(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first list write faults. The handler checks that neither
            // of the other links changed, then supplies a writable header.
            $code = pack(
                'H*',
                '2c78000441fa00682d48ff3c41fa006a21c8000849fa009a267c001ffff826bc11223344277c55667788'
                . '00047e00203c30304050722074104eaefd480c87000000016626b9c0662245ec0004b5d4661ab9ec0008'
                . '66144aac0004660e0cac30304050000c6604702a4e7570ff4e75227c10203040200b4e750caf00200000'
                . '000266260c6f21480006661eb3fc1020304066160c9311223344660e0cab55667788000466047e016002'
                . '7eff204c508f4e73',
            ) . str_repeat("\0", 24);
            $guest = $machine->startHunk(self::codeHunk($code), 'pool creation initializes the tail predecessor first');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCreatePoolResumesAStackPushAfterTheUserStackIsRepaired(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler restores USP so the faulting flags push can resume.
            $code = pack(
                'H*',
                '2c78000441fa003021c800087e0070007240d28174204eba00164a80670c'
                . '0c87000000016604702a4e7570294e752a4f9fcf4ef80ab80caffffffffc'
                . '000266100c6f2f00000666084e657e01508f4e737eff4e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool creation stack recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCreatePoolExposesFirstArgumentMoveFlagsAtItsStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The faulting argument push has already set the bus-error frame's condition flags.
            $code = pack(
                'H*',
                '2c78000441fa003421c800087e0070007240d2817420780053844eba0016'
                . '4a80670c0c87000000016604702a4e7570294e752a4f9fcf4ef80ab80c6f'
                . '2f00000666163a2f00080245001f0c45001466084e657e01508f4e737eff'
                . '4e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool threshold comparison flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestCreatePoolRetainsTheFirstStackWriteWhenTheSecondFaults(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first push stays visible while the handler redirects the second push.
            $code = pack(
                'H*',
                '2c78000441fa004221c800087e00203c112233047240d28174204eba0022'
                . '4a8067180c8700000001661020400ca811223304000c6604702a4e757029'
                . '4e752a4f3e7c00044ef80ab80caffffffffc000266240c6f2f010006661c'
                . '0cb811223304000066122b780000fffc41edfffc4e607e01508f4e737eff'
                . '4e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool creation second stack push');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'null pool returns zero and sets Z')]
    #[TestWith([1], 'FreeVec changes the next node before DeletePool visits it')]
    public function testGuestDeletePoolFollowsTheLiveChainAndRestoresItsFrame(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FreeVec checks the saved registers and next-node cursor, then skips
            // the third node by relinking the second. FreeMem sees the restored frame.
            $code = pack('n', 0x7E00 | $mode) . pack(
                'H*',
                '2c7800044a07662291c8700944fc00104eaefd4224404eaefdf00c8000'
                . '000014667eb4fc0000667860724bfa01327000724074204eaefd484a80'
                . '6764264049fa0112268c41ec0004288843ec0008208941eb0004228841'
                . 'fa004c2d48fd5041fa00c02d48ff302c0f243c11223344247c55667788'
                . '204b4eaefd42bc8f66220c550002661c0c6d0001000266140c8289abcd'
                . 'ef660cb5fc556677886604702a4e7570ff4e7541ef0010bc88660000a0'
                . '52550c5500016646b08b66000092b3cc6600008c41ec0004b5c8660000'
                . '82b488667c0caf11223344000466720caf55667788000866682f7c89ab'
                . 'cdef000441eb000429480004203c123456784e750c550002664a0c8012'
                . '345678664241ec0004b3c8663a41eb0004b5c86632b488662e4e7541ef'
                . '0004bc8866240c8000000018661c0c8289abcdef6614b5fc5566778866'
                . '0cb3cb66083b7c000100024e7550ed00024e75',
            ) . str_repeat("\0", 16);
            $guest = $machine->startHunk(self::codeHunk($code), 'pool deletion frame and live cursor');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDeletePoolResumesItsRegisterSaveAfterAStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs USP before the saved-register MOVEM resumes.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd48284041fa002621c800087e00204c'
                . '4eba00120c87000000016604702a4e7570294e752a4f9fcf4ef80abe0c6f'
                . '48e7000666084e657e01508f4e737eff4e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool deletion stack recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDeletePoolRetainsTheFirstRegisterWriteWhenTheSecondFaults(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first MOVEM write survives a fault on the next register.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd48284041fa004e21c800087e00247c'
                . '11223344243c55667788204c4eba002c0c8700000001661eb5fc11223344'
                . '66160c8255667788660e0cb81122334400006604702a4e7570294e752a4f'
                . '3e7c00044ef80abe0c6f48e7000666120cb811223344000066084e657e01'
                . '508f4e737eff4e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool deletion partial stack save');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestDeletePoolResumesAFaultingBackingLinkRead(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler restores the node cursor before DeletePool reads its successor.
            $code = pack(
                'H*',
                '2c78000470007240d24174204eaefd482840204c70284eaefd3c4a806724'
                . '2a5428bc0040000041fa001e21c800087e00204c4eaefd420c8700000001'
                . '6604702a4e7570294e750caf004000000002660c0c6f2412000666045287'
                . '60027eff288d244d508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool deletion link recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreePooledUsesTheRequestThresholdForALargeBlock(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Changing the backing flag must not turn a large free into a puddle free.
            $code = pack(
                'H*',
                '2c78000470007240d24174204eaefd482840204c70284eaefd3c4a80674e2240'
                . '237c00000a0afffc2a494bedfff4260d50830283fffffff82b430014d6bc0000'
                . '00802b4300182b7c00000080001c2b7c000000010020204c70284eaefd362254'
                . '45ec0004b5c96604702a4e7570294e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'large pooled free threshold');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreePooledReleasesALargeBlockWithADifferentLargeRequestSize(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both sizes select the large-block path; the release uses the pointer.
            $code = pack(
                'H*',
                '2c78000470007240d24174204eaefd482840204c70284eaefd3c4a806718'
                . '2240204c70294eaefd36225445ec0004b5c96604702a4e7570294e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'large pooled free request size');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreePooledSearchesTheCurrentPoolListForASmallBlock(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Removing the backing puddle from the visible list makes the free fail.
            $code = pack(
                'H*',
                '2c78000441fa00422d48ff9670007240d24174204eaefd482840204c7010'
                . '4eaefd3c4a80671e2a4045ec0004288a204c224d70104eaefd36203a0022'
                . '4a806704702a4e7570294e750c870100000f66f447fa000a26bc00000001'
                . '4e7500000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'small pooled free live list');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreePooledCanReleaseAndReuseASmallSubrange(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $code = pack(
                'H*',
                '2c78000470007240d24174204eaefd482840204c70104eaefd3c4a80671c'
                . '2a40204c224d70084eaefd36204c70084eaefd3cb08d6604702a4e757029'
                . '4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'small pooled subrange');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledResumesAThresholdReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler redirects the pool pointer for the faulting threshold read.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd48284041fa002821c800087e00207c'
                . '0040000070104eaefd3c4a80670c0c87000000016604702a4e7570294e75'
                . '0caf004000140002660a0c6fb4aa000666027e01244c508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled allocation threshold recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledResumesItsRegisterSaveAfterAStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs USP before the saved-register MOVEM resumes.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd48284041fa006421c800087e00247c'
                . '11223344267c55667788243c12345678263c89abcdef204c70084eba0036'
                . '4a80672c0c87000000016624b5fc11223344661cb7fc5566778866140c82'
                . '12345678660c0c8389abcdef6604702a4e7570294e752a4f9fcf4ef80ac4'
                . '0c6f48e7000666084e657e01508f4e737eff4e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool allocation stack recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledResumesItsRegisterRestoreAfterAStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A replacement backing allocator redirects USP before the saved register restore.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd48284041fa00662d48fd5641fa006a'
                . '21c800087e00247c11223344267c55667788243c12345678263c89abcdef'
                . '2c0f204c70084eaefd3c4a80662c0c87000000016624b5fc11223344661c'
                . 'b7fc5566778866140c8212345678660c0c8389abcdef6604702a4e757029'
                . '4e752a5f2e7c0040000070004ed50c6f4cdf0006660e204641e8ffec4e60'
                . '7e01508f4e737eff204641e8ffec4e60508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled allocation restore recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledRetainsAnEarlierRegisterWriteWhenTheSaveFaults(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first MOVEM write survives a fault on the next register.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd48284041fa007021c800087e00247c'
                . '11223344267c55667788243c12345678263c89abcdef204c70084eba0040'
                . '4a8067360c8700000001662eb5fc112233446626b7fc55667788661e0c82'
                . '1234567866160c8389abcdef660e0cb85566778800006604702a4e757029'
                . '4e752a4f3e7c00044ef80ac40c6f48e7000666120cb85566778800006608'
                . '4e657e01508f4e737eff4e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool allocation partial stack save');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledUsesRegistersRepairedDuringItsFrameSave(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // After the fault, live A0 and D1 select the pool and large backing request.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd48284041fa00422d48fd5641fa004a'
                . '21c800087c007e00207c0040000070084eba001e4a8067140c8600000001'
                . '660c0c87000000016604702a4e7570294e752a4f9fcf4ef80ac40c800000'
                . '002c66027c014eb80aac4e750c6f48e70006660c4e65204c72207e01508f'
                . '4e737eff4e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool allocation live frame repair');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledResumesAFlagsReadBeforeBackingAllocation(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The threshold wraps into mapped RAM, but the subsequent flags read faults.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd48284041fa002a21c800087e00307c'
                . 'fff0203c000020004eaefd3c4a80670c0c87000000016604702a4e757029'
                . '4e750caffffffffc0002660a0c6f222a000666027e01244c508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled allocation flags recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledUsesAValidGuestOwnedPoolHeader(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A guest can construct the pool header in allocated RAM.
            $code = pack(
                'H*',
                '2c780004701872004eaeff3a284043ec0004288942ac0004294c000842ac'
                . '000c297c000000400010297c000000200014204c70084eaefd3c4a806704'
                . '702a4e7570294e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest-owned pool header');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0x1FFFF4, 0x222A], 'flags')]
    #[TestWith([0x1FFFF0, 0x202A], 'puddle size')]
    public function testGuestAllocPooledResumesAPoolHeaderReadAfterBackingAllocation(int $badPool, int $opcode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // After linking, the handler redirects A2 to a header whose field read faults.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd48284041fa002c2d48fd5641fa0030'
                . '21c800087e00204c70084eaefd3c4a80670c0c87000000026604702a4e75'
                . '70294e754eb80aac28bc004000004e750caf00400004000266180c6f2149'
                . '0006663241ec0004247c',
            ) . pack('N', $badPool) . pack('H*', '7e01508f4e730caf00200000000266180c6f')
                . pack('n', $opcode) . pack('H*', '000666100c87000000016608244c7e02508f4e73'
                    . '7eff244c41ec0004508f4e73');
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled post-allocation header recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAllocPooledPublishesSmallPuddleAttributesBeforeReadingTheSize(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A replacement AllocVec selects a pool whose size lies outside
            // RAM. At the fault, the attributes and aligned A0/D1 are live.
            $code = pack(
                'H*',
                '2c7800047001724074204eaefd4828404a806754267c001ffff041eb00042688274b0008277c00000203'
                . '000c2a6efd5641fa003a2d48fd5641fa003c21c800087e00204c70084eaefd3c2d4dfd564a8067160c87'
                . '00000001660e26540c6b0203000e6604702a4e7570ff4e754e95247c001ffff04e757e010caf00200000'
                . '000266140c6f202a0006660c0c6b0203000e6604b1c167027eff45ec0004268a274c0004288b294b0008'
                . '244c508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool attributes before size recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreePooledResumesAThresholdReadAfterABusFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler redirects the pool pointer for the faulting threshold read.
            $code = pack(
                'H*',
                '2c78000470007240d24174204eaefd482840204c70104eaefd3c4a806726'
                . '2a4041fa002621c800087e00207c00400000224d70104eaefd360c870000'
                . '00016604702a4e7570294e750c570011660e0caf00400014000266045287'
                . '60027eff204c508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled free threshold recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreePooledResumesItsA3SaveAfterAStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs USP before the small-block A3 save resumes.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd482840204c70084eaefd3c4a806730'
                . '244041fa003821c800087e00267c11223344204c224a70084eba001a0c87'
                . '00000001660cb7fc112233446604702a4e7570294e752a4f9fcf4ef80aca'
                . '0c6f2f0b000666084e657e01508f4e737eff4e65508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled free stack recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreePooledResumesItsBadAddressA3RestoreAfterAStackFault(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The first handler redirects the list read and breaks USP; the second repairs the A3 restore.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd482840204c70084eaefd3c4a806748'
                . '41fa004a21c8000841fa00722d48ff9628bc004000007e007c00267c1122'
                . '33442a4f204c224070084eaefd360c870000000266140c8600000003660c'
                . 'b7fc112233446604702a4e7570294e750c6f22130006670c0c6f265f0006'
                . '67147eff601847fa001e207c004000004e607e01600841edfff84e607e02'
                . '508f4e737c034e7500000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled bad free restore recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreePooledResumesASmallPuddleLinkRead(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler restores the list and cursor after the link read faults.
            $code = pack(
                'H*',
                '2c78000470007240d24174204eaefd482840204c70104eaefd3c4a80672a'
                . '24402a5428bc0040000041fa002221c800087e00204c224a70104eaefd36'
                . '0c87000000016604702a4e7570294e750c57001166160caf004000000002'
                . '660c0c6f221300066604528760027eff288d264d508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled free list recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreePooledResumesALargeBlockUnlinkWrite(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs the predecessor before the unlink write resumes.
            $code = pack(
                'H*',
                '2c78000470007240d24174204eaefd482840204c70284eaefd3c4a806742'
                . '2a40244d45eafff4257c00400000000441fa003421c800087e00204c224d'
                . '70284eaefd360c8700000001660e225445ec0004b5c96608702a4e752007'
                . '4e75702b4e7570294e750caf004000000002660c0c6f2288000666085287'
                . '60067efd60027efc224c508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled free unlink recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreePooledResumesABubblePredecessorRead(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler repairs the predecessor before the bubble read resumes.
            $code = pack(
                'H*',
                '2c78000470007240d24174204eaefd482840204c70104eaefd3c4a806742'
                . '2a402454257c00400000000441fa003821c800087e00204c224d70104eae'
                . 'fd360c870000000166122254b5c96610226a0004b9c96608702a4e752007'
                . '4e75702b4e7570294e750caf004000040002660c0c6f2229000666085287'
                . '60067efd60027efc224c2454254c0004508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled free bubble recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledLinksASmallBackingBeforeInitialisingItsHeader(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A fault on the final pool link sees the new node before its header is initialised.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd48284041fa002c2d48fd5641fa0030'
                . '21c800087e00204c70084eaefd3c4a80670c0c87000000016604702a4e75'
                . '70294e754eb80aac28bc004000004e750caf00400004000266280c6f2149'
                . '000666104a6b000866027e0141ec0004508f4e730c6f234b0006660843ec'
                . '0004508f4e737eff41ec000443ec0004508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool link before small header');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledSmallBackingResumesAHeaderWrite(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The handler redirects the header write after the node has been linked.
            $code = pack(
                'H*',
                '2c78000470007240d28174204eaefd48284041fa002c2d48fd5641fa0032'
                . '21c800087e00204c70084eaefd3c4a80670c0c87000000016604702a4e75'
                . '70294e754eb80aac2a40203c001ffff84e750caf00200000000266200c6f'
                . '1740000666187e01264d41ec00042688274c0004288b294b0008508f4e73'
                . '7eff508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool small backing recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'tail predecessor read')]
    #[TestWith([1], 'final predecessor link write')]
    public function testGuestAllocPooledGrowthResumesATailLinkAccess(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair the tail cursor when reading it, or check the published
            // tail and node links before fixing the final neighbour write.
            // Both faults also expose the original caller's return slot.
            $code = pack(
                'H*',
                '2c7800047000724074204eaefd4828404a8067682a6efd5641fa00662d48fd5641fa006c21c800083c3a'
                . '00ca6708297c0040000000087e00243c11223344204c70284eaefd3c2d4dfd560c8700000001662a0c82'
                . '112233446622224047e9fff4b7d46618b7ec0008661245ec0004b5d3660ab9eb00046604702a4e7570ff'
                . '4e754e954a466606247c001ffff84e757e014e6b41faffb2b1eb001067027eff4a46661c0caf00200000'
                . '000266080c6f2028000667027eff244c41ec000460320caf00400000000266200c6f208900066618b3ec'
                . '0008661241ec0004b1d1660a0ca900400000000467027eff234c0004204c508f4e73',
            ) . pack('n', $mode);
            $guest = $machine->startHunk(self::codeHunk($code), 'pool growth tail link recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledGrowthPublishesItsLinkBeforeARecoverableFlagWrite(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A replacement AllocVec returns a node whose flag write faults at the RAM boundary.
            $code = pack(
                'H*',
                '2c78000470007240d24174204eaefd48284041fa00562d48fd5641fa005621c8'
                . '00084bfa00742abcffffffff7e00243c11223344204c70284eaefd3c43ed0004'
                . 'b3c066220c8211223344661a0c870000000166124a95660e2254b3fc001ffff8'
                . '6604702a4e7570294e75203c001ffff84e750c57000166180caf002000000002'
                . '660e2254b3fc001ffff86604528760027eff224d508f4e73ffffffff',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool growth flag write recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestAllocPooledGrowthUsesThePoolChangedByAllocVec(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A replacement AllocVec selects a second pool before returning its allocation.
            $code = pack(
                'H*',
                '2c78000470007240d24174204eaefd482a4070007240d24174204eaefd482840'
                . '41fa0062208c41fa005820aefd5641fa00442d48fd56243c11223344204d7028'
                . '4eaefd3c4a8067280c82112233446620b1cd671c225545ed0004b5c966122254'
                . '45ec0004b5c96708b3c06704702a4e7570294e75247a000e207a00064e904e75'
                . '0000000000000000',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'pool growth uses live A2');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param array{int, int, int, int, int, int} $request length, flags, backing size, result offset, result D1 and large flag */
    #[TestWith([[9, 0, 100, 36, 48, 0]], 'small puddle allocation')]
    #[TestWith([[9, 0x10000, 100, 36, 0x1FFFF, 0]], 'small puddle allocation with MEMF_CLEAR')]
    #[TestWith([[32, 0, 44, 12, 0, 1]], 'large block allocation at the threshold')]
    public function testGuestAllocPooledPublishesTheBackingAllocationFrame(array $request): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AllocVec inspects the active request and the caller's saved registers.
            $code = pack(
                'H*',
                '2c78000447fa017e202b0004724074204eaefd484a806700008a28404b'
                . 'fa00fe41fa00842d48fd562c0f2013204c227c10203040247c22334455'
                . '243c11223344263c556677884eaefd3cbc8f66540c8211223344664c0c'
                . '83556677886644b5fc22334455663c0c2d000100646634b2ab0010662e'
                . '2a2b000c45f55800b08a66224aab00146706b1cc6618600eb1ca66124a'
                . 'ab0004670445ea0010b3ca6604702a4e7570ff4e7541ef0018bc886662'
                . '41fa00d4b0a800086658b2a800046652b490664eb5cc664ab3fc102030'
                . '4066420caf11223344000466380caf556677880008662e0caf22334455'
                . '000c66244aa80014660c4a83661a41ec0004b7c860060c835566778866'
                . '0a1b7c00010064200d4e7570004e754e714e714e714e71',
            ) . str_repeat("\0", 104) . pack('N*', ...$request);
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled allocation frame and return registers');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'the small puddle stays linked')]
    #[TestWith([1], 'the small puddle satisfies the V40 release check')]
    #[TestWith([2], 'a bad small address exposes the alert frame')]
    #[TestWith([3], 'large blocks are unlinked before FreeVec')]
    #[TestWith([4], 'a null address leaves the block untouched')]
    public function testGuestFreePooledExposesItsRegistersAndPuddleRelease(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Test the flags on return and the register state at the FreeVec and Alert vectors.
            $code = pack('n', 0x7E00 | $mode) . pack(
                'H*',
                '2c7800047000724074204eaefd484a80670000e828404bfa013641fa00'
                . 'e22d48fd5041fa01022d48ff96204c70090c070003660270204eaefd3c'
                . '4a80670000bc2640245442aa00200c0700016608257c00000040002020'
                . '4c224b70090c070003660270200c0700026606227c040000000c070004'
                . '660293c92c0f2a3c923456782f072e0544fc00104eaefd3626404eaefd'
                . 'f00c879234567866602e1fbc8f665a4a0767300c07000467161815b807'
                . '664a0c07000266400c4000184e71663c60360c4000144e7166324a8166'
                . '2eb6fc0009662860224a1566220c4000194e71661ab6fcffc066144a81'
                . '6610b3ca660cb1ca6608b5d46604702a4e7570ff4e75b08a6648b3ca66'
                . '44280c5884b1c4663cb89466384a8166061abc00014e75b28b662a1abc'
                . '00034e750c870100000f661c0caf9234567800046612b1cc660e4a8166'
                . '0a1abc0002003c00104e7550d54e75',
            ) . str_repeat("\0", 4);
            $guest = $machine->startHunk(self::codeHunk($code), 'pooled free registers and backing release');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testPooledBackingAllocationsAndReleasesUseTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // Allocate and free both backing types, then return from the
            // bad-address alert with the caller's D7 restored.
            $code = pack(
                'H*',
                '2a7800044dfa043049fa057c41fa05962a0841fa0600280841ec00042888294c0008297c00000001000c'
                . '297c000000400010297c00000018001441ee014243e800042089214800081d7c00ff01273d7c4ef9fd54'
                . '41fa00a62d48fd563d7c4ef9fd4e41fa00d62d48fd503d7c4ef9ff9441fa00f82d48ff967c00204c7020'
                . '4eb8153c220406810000000cb08166682640204c70084eb8153c4a80675a24402045217c000000400020'
                . '204c224a70084eb81536204c224b70204eb815360c8600000004663241ec0004b1d4662a204c227c0040'
                . '000070082e3c123456784eb815360c8600000005660e0c871234567866062c4d702a4e752c4d70ff4e75'
                . '0c970000080067320c8100000001662a52860c800000002c660c0c8600000001661820044e750c800000'
                . '0064660c0c8600000002660420054e7570004e75b3c5661441faff72b1d7663a0c860000000266325286'
                . '4e75b3c4662a41faff64b1d766220c8600000003661a52864e750c870100000f660e0caf123456780004'
                . '660452864e757cff4e75',
            ) . str_repeat("\0", 1216);
            $guest = $machine->startHunk(self::codeHunk($code), 'pool backing at live ExecBase');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPoolsUseThePatchedMemoryAndVectorAllocators(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The patched vectors supply the header and three backing blocks. The
            // second small request reuses the first puddle. FreePooled and DeletePool
            // return the correct nodes to FreeVec, then DeletePool frees the header.
            // A5 carries the fixture state while Exec uses A3 as the puddle cursor.
            $code = pack(
                'H*',
                '2c7800044bfa016241fa016220085e800280fffffff8284041fa00842d48'
                . 'ff3c41fa009a2d48fd5641fa01182d48ff3041fa00de2d48fd50203c0001'
                . '0001724074204eaefd48b08c6650204c70084eaefd3c2800204c70084eae'
                . 'fd3c90840c80000000086634204c70204eaefd3c45ec00a0b08a6624204c'
                . '70284eaefd3c43ec00d8b0896614204c224a70204eaefd36204c4eaefd42'
                . '20154e7570ff4e750c8000000018660000b84a81660000b24a95660000ac'
                . '70012a80200c4e750c81000100016600009a22150c810000000167200c81'
                . '0000000267260c81000000036600007e0c8000000034667441ec00cc601a'
                . '0c8000000064666641ec0024600c0c800000002c665841ec009452952008'
                . '4e7522150c810000000467160c810000000567140c8100000006663441ec'
                . '00cc600a41ec0094600441ec0024b3c8662052954e75b3cc66180c800000'
                . '001866100c950000000766082abc0000002a4e752abcfffffffe70004e75',
            ) . str_repeat("\0", 292);
            $guest = $machine->startHunk(self::codeHunk($code), 'pool allocation hooks');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAnotherGuestCanGrowAndDeleteAPoolAfterItsCreatorExits(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            $create = pack(
                'H*',
                '2c780004203c00010001724074204eaefd484a8067262840204c70084eae'
                . 'fd3c4a80671821c00504204c70204eaefd3c4a80670821cc050070004e75'
                . '70ff4e75',
            );
            $creator = $machine->startHunk(self::codeHunk($create), 'transfer an allocated pool');
            $exec->run();
            self::assertSame(0, $machine->exitCode($creator));

            $delete = pack(
                'H*',
                '2c78000428780500204c70084eaefd3c4a80672e90b805040c8000000008'
                . '6622204c70284eaefd3c4a806716204c4eaefd42224c70184eaeff34b08c'
                . '6604702a4e7570ff4e75',
            );
            $user = $machine->startHunk(self::codeHunk($delete), 'reuse and delete a transferred pool');
            $exec->run();
            self::assertSame(42, $machine->exitCode($user));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPoolsReuseClearedBlocksAndDrainAllPuddles(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Exercise the exact threshold boundary, a failed large allocation and the free-space
            // count after deleting a pool that still has live allocations.
            $program = pack(
                'H*',
                '000003f30000000000000001000000000000000000000030000003e9'
                . '000000302c78000472004eaeff2828007000722074404eaefd484a80'
                . '660000a2203c00010001724074204eaefd484a806700008e2a40204d'
                . '70074eaefd3c4a80677e284028bcffffffff204d70074eaefd3c45ec'
                . '0008b08a6666204d224c70074eaefd36204d70074eaefd3cb08c6650'
                . '4a94664c204d70204eaefd3c4a806740264043ebfff4b3ed00086634'
                . '4aa90008662e204d224b70204eaefd36204d203c010000004eaefd3c'
                . '4a806614204d4eaefd4272004eaeff28b084660470004e7570ff4e75'
                . '000003f2',
            );
            $guest = $machine->startHunk($program, 'allocate from a guest memory pool');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    /** @param array{int, int, int, int, int} $request length, adjusted length, entry CCR, exit CCR and failure flag */
    #[TestWith([[0, 0, 0, 0x14, 0]], 'zero length leaves the stack untouched')]
    #[TestWith([[8, 12, 0, 0, 0]], 'the patched allocator can update the saved size')]
    #[TestWith([[0xFFFFFFFB, 0xFFFFFFFF, 8, 0, 0]], 'the largest adjusted size before wrap')]
    #[TestWith([[0xFFFFFFFC, 0, 0x14, 0x10, 0]], 'size wraps to zero and still calls the allocator')]
    #[TestWith([[0xFFFFFFFF, 3, 0x10, 0x10, 0]], 'size wraps to three and still calls the allocator')]
    #[TestWith([[0xFFFFFFFF, 3, 0x10, 0x14, 1]], 'the allocator can decline a wrapped request')]
    public function testGuestAllocVecExposesTheWrappedSizeAndFrameToAllocMem(array $request): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The patched AllocMem checks D0 and CCR, then changes the size on the caller's stack.
            $code = pack(
                'H*',
                '2c78000447fa00ee49fa00e24bfa00da41fa00882d48ff3c2a0f223c11'
                . '223344207c10203040201344fc00104eaefd5424404eaefdf0b06b000e'
                . '665aba8f66560c8111223344664e4a9367340c950000000166424aab00'
                . '10661643ec0004b3ca6634b1c966300c941234567866286022b1fc2244'
                . '6688661eb4fc0000661860124a956612b1fc10203040660ab4fc000066'
                . '04702a4e7570ff4e7548e780004eaefdf0b06b000a6636201fb0ab0004'
                . '6630b0af0004662a0c811122334466222f7c12345678000470012a804a'
                . 'ab00106604200c4e75207c2244668870004e75588f70ff2a8070004e75',
            ) . str_repeat("\0", 12) . pack('N*', ...$request);
            $guest = $machine->startHunk(self::codeHunk($code), 'vector allocation size and saved frame');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAllocVecFollowsTheStackAndRegistersReturnedByAllocMem(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // AllocMem moves both return slots to a new stack and substitutes
            // the size word there. D6 carries back to the original caller.
            $code = pack(
                'H*',
                '2c78000449fa006c2a6eff3c41fa00362d48ff3c2a0f701872007c05'
                . '4eaefd542d4dff3c280f2e4543efffe0b889663e43ec0004b0896636'
                . '0c9411223344662e20064e750caf0000001c0004661c47efffe02697'
                . '277c112233440004276f000800082e4b200c7c2a4e7570004e7570ff'
                . '4e75',
            ) . str_repeat("\0", 32);
            $guest = $machine->startHunk(self::codeHunk($code), 'live AllocMem stack during AllocVec');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestVecHelpersResumeSizeWordAccessesAndUseTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both hooks are on the alternate ExecBase. Repair the size
            // word write and read, then check the adjusted size and pointer.
            $code = pack(
                'H*',
                '2a7800042c7c0014000041fa009821c8000841fa00603d7c4ef9ff3a2d48'
                . 'ff3c41fa006a3d7c4ef9ff2e2d48ff3047fa00a07e00700c72004eadfd54'
                . '41eb0004b1c0662c0c870000000166240c9300000010661c227c00400004'
                . '4eadfd4e0c800000002a660a0c870000000266024e7570ff4e750c800000'
                . '001066f40caf00000010000466ea704048404e75b3cb66e00c8000000010'
                . '66d80c810040000466d0702a4e754a876616b1fc00400000661e4e6c0c94'
                . '000000106614204b600ab3fc004000006608224b5287508f4e734afc',
            ) . str_repeat("\0", 16);
            $guest = $machine->startHunk(self::codeHunk($code), 'Vec size word recovery');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAllocVecAndFreeVecUseThePatchedMemoryVectors(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The allocator supplies a block. FreeMem must see that original address
            // and the size stored by AllocVec. Both zero calls bypass the hooks.
            $code = pack(
                'H*',
                '2c78000449fa009247fa008a41fa004a2d48ff3c41fa00582d48ff307000'
                . '72014eaefd544a80662c93c94eaefd4e4a936622700d72014eaefd542240'
                . '41ec0004b3c866100c940000001166084eaefd4e20134e7570ff4e750c80'
                . '00000011662a0c810000000166225293200c4e75b3cc66180c8000000011'
                . '66100c9300000001660826bc0000002a4e7526bcfffffffe70004e75',
            ) . str_repeat("\0", 28);
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocVec and FreeVec hooks');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'all members allocated')]
    #[TestWith([1], 'MemList allocation fails')]
    #[TestWith([2], 'member allocation fails with a positive requirement mask')]
    #[TestWith([3], 'member allocation fails with MEMF_NO_EXPUNGE')]
    public function testGuestAllocEntryExposesItsFrameAndReturnsFailureFlags(int $mode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Patched vectors check the live counters, entry cursors and saved registers.
            // The first allocation changes the saved D2. The caller checks its restored value.
            $code = pack('n', 0x7E00 | $mode) . pack(
                'H*',
                '2c7800044bfa02e041fa00e22d48ff3c41fa02022d48ff3041fa026c0c'
                . '070003660608e8000700202c0f243c12345678263c3456789a347c2020'
                . '367c3030387c40404eaeff2222404eaefdf02a09bc8f660000960c8289'
                . 'abcdef6600008c0c833456789a66000082b4fc2020667ab6fc30306674'
                . 'b8fc4040666e4a6d000466680c07000167340c550003665c4a0767420c'
                . '6d0003000266500c070002660a0c4000144e71664260080c4000184e71'
                . '66380c85800000076630602a0c4000144e7166260c8580000000661e0c'
                . '550001661860124a80661241fa01d6ba88660a4a6d00026604702a4e75'
                . '70ff4e7543ef001cbc896600011852550c55000167620caf89abcdef00'
                . '046600010443fa01a2b9c9660000fa43fa01700c550002660000b20c80'
                . '00000009660000e40c8100000005660000da4a82660000d40c83000000'
                . '03660000ca43e90010b5c9660000c043ec0010b7c9660000b643fa017c'
                . '20094e750c8000000028660000a40c81000100006600009a0caf123456'
                . '7800046600008e0caf3456789a0008660000820caf00002020000c6676'
                . '0caf000030300010666c0caf0000404000146662b5c8665e0c83000000'
                . '0366562f7c89abcdef00040c070001674043fa00e82009003c00104e75'
                . '0c800000000d66340c8200000002662c0c8300000001662443e90020b5'
                . 'c9661c43ec0020b7c966144a07660843fa00d820094e757000003c0010'
                . '4e7550ed000470004e7541ef001cbc8866f00c830000000166e8526d00'
                . '020c6d00010002661c4a8066d8b2fc000066d20c820000000166ca41ec'
                . '0018b7c866c260320c6d0002000266160c800000000966b04a8266ac41'
                . 'ec0010b7c866a460140c8000000028669ab3cc66960c820000ffff668e'
                . '7000003c00104e75000000000000000000000000000000030000000500'
                . '0000090000000200000000000000070000000d',
            ) . str_repeat("\0", 64);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory entry allocation frame and flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestEntryVectorsResumeTheCountReadAndCallTheLiveAllocator(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both count reads fault. The handler repairs the live cursors and
            // leaves the wrappers using only the supplied A6's memory vectors.
            $code = pack(
                'H*',
                '2a7800044dfa01e841fa007a3d7c4ef9ff3a2d48ff3c41fa009e3d7c4ef9'
                . 'ff2e2d48ff3041fa00b221c8000849fa00b67c007e00207c004000004ead'
                . 'ff2249fa00bcb08c663a0c6c0001000e66320cac000000070014662841fa'
                . '00bab1ec0010661e207c004000004eadff1c0c8600000002660c0c870000'
                . '00046604702a4e7570ff4e7552870c800000001866100c810001000066ea'
                . '41fa006420084e750c800000000766da0c810000000166d241fa00642008'
                . '4e7552870c80000000186606b3cc66bc4e750c800000000766b241fa0044'
                . 'b3c866aa4e755286244c47ec0010508f4e73',
            ) . str_repeat("\0", 14)
                . pack('nNN', 1, 1, 7)
                . str_repeat("\0", 244);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory entry count recovery and live Exec base');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestFreeEntryExposesItsFrameAndRemainingMemberCount(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FreeMem sees the member countdown and the caller's saved registers.
            // The zero-length member is skipped, then the MemList itself is freed.
            $code = pack(
                'H*',
                '2c7800044bfa015c41fa00622d48ff3041fa010845fa012c214a001045'
                . 'ea0010214a00202c0f243c12345678347c2020367c30304eaeff1cbc8f'
                . '662c0c8289abcdef6624b4fc2020661eb6fc303066180c55000366124a'
                . '6d0002660c0c80000000556604702a4e7570ff4e7541ef0014bc886600'
                . '00a041fa00a2b5c86600009652550c55000166420caf12345678000466'
                . '0000820caf00002020000866760caf00003030000c666c0c8212340002'
                . '66640c8000000009665c41ea0010b7c866542f7c89abcdef00044e750c'
                . 'af89abcdef000466400c550002661a0c821234000066320c800000000d'
                . '662a41ea0020b7c866224e750c821234ffff66180c80000000286610b3'
                . 'ca660c41ea0028b7c8660470554e7550ed00024e750000000000000000'
                . '0000000000000003000000000000000900000000000000000000000000'
                . '00000d',
            ) . str_repeat("\0", 36);
            $guest = $machine->startHunk(self::codeHunk($code), 'memory entry free frame and countdown');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'FreeEntry releases members in order')]
    #[TestWith([1], 'AllocEntry rolls back in reverse order')]
    public function testAllocEntryAndFreeEntryUseThePatchedMemoryVectors(int $failLastAllocation): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The hooks check every size, flag and address. The second member has zero
            // length, and the final allocation can be refused to exercise rollback.
            // The hooks keep their fixture cursor in A5 while Exec uses A3 for the member cursor.
            $code = pack('n*', 0x2C78, 4, 0x7C00 | $failLastAllocation) . pack(
                'H*',
                '47fa010a49fa01924bfa010e268d2b4c000841ec00302b48'
                . '001441ec00402b48002041ec00582b48002c41fa011c27480004216d0014'
                . '0004216d0020000c216d002c0014214c001c4a86672242ad002c70182080'
                . '216d0020000442a8000842a8000c700c21400010216d001400142a4b41fa006c'
                . '2d48ff3c41fa00742d48ff3041fa00e64eaeff224a86670a0c8080010005'
                . '66466028b08c66400c6c0004000e66380cac0000000c0014662e4aac0018'
                . '66284aac001c6622204c4eaeff1c4aab0008661641fa0082b1d3660e41e8'
                . '0020b1eb00046604702a4e7570ff4e752055b098661cb298661820182a88'
                . '4e75206d0004b098660ab3d866062b4800044e752b7cfffffffe00087000'
                . '4e75',
            ) . str_repeat("\0", 12)
                . pack('N*', 48, 0x10000, 0, 12, 0x10001, 0, 24, 0x10003, 0, 16, 0x10005, 0)
                . pack('N*', 12, 0, 24, 0, 16, 0, 48, 0)
                . str_repeat("\0", 14)
                . pack('nN*', 4, 0x10001, 12, 0x20001, 0, 0x10003, 24, 0x10005, 16)
                . str_repeat("\0", 104);
            $guest = $machine->startHunk(self::codeHunk($code), 'AllocEntry and FreeEntry hooks');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testCreateIORequestExposesTheSavedAllocatorFrame(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AllocMem checks the live size and reply port alongside the saved
            // D2 and D3. Its edits to the saved registers survive the return.
            $code = pack(
                'H*',
                '2c78000441fa00582d48ff3c49fa00a24bfa0012207c123456787030741376174eaefd72'
                . 'b08c6632b1cc662e0c820000001566260c8300000019661e0c2c0007000866160cac1234'
                . '5678000e660c0c6c003000126604702a4e7570ff4e750c800000003066460c8100010001'
                . '663e0c820000003066360c8312345678662e0caf00000013000466240caf000000170008'
                . '661abbef000c66142f7c0000001500042f7c000000190008200c4e7570004e75',
            ) . str_repeat("\0", 48);
            $guest = $machine->startHunk(self::codeHunk($code), 'CreateIORequest allocator stack');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testCreateIORequestUsesTheLiveSizeAndReplyPortAfterAllocation(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AllocMem supplies a buffer and changes the live size and reply
            // port. The header uses those values and the caller gets D2/D3 back.
            $code = pack(
                'H*',
                '2c78000441fa00542d48ff3c49fa00564bfa0082207c102030407030'
                . '741376174eaefd72b9c0662eb9c8662a0c820000001366220c830000'
                . '0017661abbec000e66140c6c00200012660c0c2c000700086604702a'
                . '4e7570ff4e757420260d200c4e754e71',
            ) . str_repeat("\0", 84);
            $guest = $machine->startHunk(self::codeHunk($code), 'CreateIORequest live allocator fields');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testDeleteIORequestSetsWordFlagsWithoutSignExtendingTheSize(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // FreeMem sees D0=$8001 with N set from the length word, and
            // receives the address of the request with its links poisoned.
            $code = pack(
                'H*',
                '2c78000441fa001c2d48ff3047fa004c377c80010012204b44fc00104eae'
                . 'fd6c4e7524404eaefdf00c80000000186626b5fc00008001661eb1cb661a'
                . 'b3cb66160c93ffffffff660e0cabffffffff00146604702a4e7570ff4e75',
            ) . str_repeat("\0", 32);
            $guest = $machine->startHunk(self::codeHunk($code), 'DeleteIORequest length flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'request')]
    #[TestWith([1], 'port')]
    public function testGuestPortAndRequestCreationResumesTheTypeStore(int $port): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AllocMem supplies an unmapped pointer. The guest fault handler
            // repairs A0 and, for the port, the saved pointer on the user stack.
            $code = pack('n', 0x7A00 | $port) . pack(
                'H*',
                '2c78000441fa008a21c8000841fa00762d48ff3c41fa00762d48feb849fa'
                . '008241fa007e7c007e0070304a05661c4eaefd720c2c000700086646b9ec'
                . '000e66400c6c003000126638601e4eaefd660c2c00040008662a0c2c000c'
                . '000f662241ec0014b1ec001c6618b08c66140c8600000001660c0c870000'
                . '00016604702a4e7570ff4e755286704048404e75700c4e755287204c4a05'
                . '67044e69228c508f4e73',
            ) . str_repeat("\0", 48);
            $guest = $machine->startHunk(self::codeHunk($code), 'constructor store recovery');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testDeleteMsgPortResumesTheFaultingSignalBitLoad(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The guest fault handler repairs both A0 and the saved port
            // pointer. FreeMem must see that record after invalidation.
            $code = pack(
                'H*',
                '2c78000441fa005421c8000841fa002a2d48ff304eaefd664a8067182840'
                . '7e00207c004000004eaefd600c870000000166024e7570ff4e75b3cc66f8'
                . '0c800000002266f00c94ffffffff66e80cacffffffff001466de702a4e75'
                . '5287204c4e69228c508f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'DeleteMsgPort signal recovery');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testDeleteIORequestResumesTheFaultingInvalidationStore(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair A0 in the bus fault handler. FreeMem must receive the
            // repaired pointer after both request fields have been invalidated.
            $code = pack(
                'H*',
                '2c78000441fa005421c8000841fa002a2d48ff3049fa004c397c00300012'
                . '7e00207c004000004eaefd6c0c870000000166024e7570ff4e75b3cc66f8'
                . '0c800000003066f00c94ffffffff66e80cacffffffff001466de702a4e75'
                . '5287204c508f4e73',
            ) . str_repeat("\0", 48);
            $guest = $machine->startHunk(self::codeHunk($code), 'DeleteIORequest invalidation recovery');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testCreateAndDeleteIORequestUseThePatchedMemoryVectors(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // FreeMem sees the request size and address after DeleteIORequest invalidates it.
            $code = pack(
                'H*',
                '2c78000449fa00ae47fa00a641fa00542d48ff3c41fa00622d48ff3091c8'
                . '70304eaefd724a80663691c84eaefd6c4a93662c204b70304eaefd72b08c'
                . '66200c2c000700086618b7ec000e66120c6c00300012660a204c4eaefd6c'
                . '20134e7570ff4e750c8000000030663c0c810001000166345293200c4e75'
                . 'b3cc662a0c800000003066220c91ffffffff661a0ca9ffffffff00146610'
                . '0c9300000001660826bc0000002a4e7526bcfffffffe70004e75',
            ) . str_repeat("\0", 52);
            $guest = $machine->startHunk(self::codeHunk($code), 'CreateIORequest and DeleteIORequest hooks');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'zero size passed to the patched allocator')]
    #[TestWith([20], 'message header size')]
    #[TestWith([48], 'ordinary request size')]
    #[TestWith([0x10030], 'full long size with a 16-bit stored length')]
    public function testCreateIORequestPassesTheFullSizeToAllocMem(int $size): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The allocator checks the inputs and supplies a buffer large enough
            // for the header. Check the stored length and restored D2 and D3.
            $code = pack(
                'H*',
                '2c78000441fa00522d48ff3c41fa0078203a0070742a762b4eaefd72'
                . '0c820000002a665a0c830000002b665243fa007ab3c0664ab3c86646'
                . '0c2900070008663e41fa0044b1e9000e6634203a0036b0690012662a'
                . '702a4e75b0ba002866200c81000100016618b480661441fa001ab1c3'
                . '660c4e714e7141fa003020084e7570004e75',
            ) . pack('N', $size) . str_repeat("\0", 66);
            $guest = $machine->startHunk(self::codeHunk($code), 'CreateIORequest allocation size');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0], 'port created and deleted')]
    #[TestWith([1], 'no signal rolls back the port allocation')]
    public function testCreateAndDeleteMsgPortUseThePatchedMemoryAndSignalVectors(int $noSignal): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // The hooks verify the allocation, signal calls and contents seen by
            // FreeMem on deletion or when no signal was available.
            $code = pack('n*', 0x2C78, 4, 0x7C00 | $noSignal) . pack(
                'H*',
                '49fa010647fa00fe41fa00582d48ff3c41fa009c2d48ff30'
                . '41fa00642d48feb841fa00782d48feb24eaefd664a866626b08c662a0c2c'
                . '0004000866220c2c0014000f661a222e0114b2ac00106610204c4eaefd60'
                . '60044a80660420134e7570ff4e750c8000000022660000900c8100010001'
                . '6600008670012680200c4e750c80ffffffff66740c9300000001666c5293'
                . '70144a86670270ff4e750c800000001466580c9300000002665052934e75'
                . 'b3cc66480c800000002266404a86661c0c930000000366340c94ffffffff'
                . '662c0cacffffffff0014662260180c930000000266180c2c000400086610'
                . '0c2c00ff000f660826bc0000002a4e7526bcfffffffe70004e75',
            ) . str_repeat("\0", 38);
            $guest = $machine->startHunk(self::codeHunk($code), 'CreateMsgPort and DeleteMsgPort hooks');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testMsgPortSignalCallbacksCanEditTheSavedPortPointer(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AllocSignal redirects initialization to a second record. FreeSignal
            // then redirects the guest writes and FreeMem call to the first record.
            $code = pack(
                'H*',
                '2c78000441fa00662d48ff3c41fa00622d48feb841fa006e2d48feb241fa00802d48ff30'
                . '47fa00aa49fa00c84bfa00064eaefd66b08c6630b1cc662c45ec0014b3ca66240c2c0004'
                . '0008661c0c2c0009000f6614204c4bfa00064eaefd600c800000002a66024e7570ff4e75'
                . '200b4e75b7ef00046656bbef000866502f4c000470094e75b9ef00046642bbef0008663c'
                . '0c800000000966342f4b00044e75b7ef00046628bbef00086622b3cb661e0c8000000022'
                . '66160c93ffffffff660e0cabffffffff00146604702a4e7570ff4e75',
            ) . str_repeat("\0", 68);
            $guest = $machine->startHunk(self::codeHunk($code), 'message port saved pointer');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPortAndRequestLifecycleUsesTheLiveExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Enter the stock vectors with a different A6. Its hooks count each
            // call in D6 and its task pointer identifies the port's signal target.
            $code = pack(
                'H*',
                '2a7800044dfa023843fa009e3d7c4ef9ff3a2d49ff3c43fa00be3d7c4ef9'
                . 'ff2e2d49ff3043fa00b63d7c4ef9feb62d49feb843fa00ae3d7c4ef9feb0'
                . '2d49feb243fa03662d49011447fa032e49fa03087a014eadfd66b08c664a'
                . '43fa034cb3ec00106640204c4eadfd600cacffffffff00146630204c7030'
                . '7a024eadfd72b08b6622b9eb000e661c204b4eadfd6c0cabffffffff0014'
                . '660c0c86000000066604702a4e7570ff4e7552860c810001000166200c85'
                . '00000001660c0c80000000226610200c4e750c80000000306604200b4e75'
                . '70004e75528670004e755286700c4e750c800000000c66e852864e75',
            ) . str_repeat("\0", 790);
            $guest = $machine->startHunk(self::codeHunk($code), 'live Exec base for the port and request lifecycle');

            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testAllocEntryRollsBackOnFailureAndFreeEntryReleasesAllBlocks(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $binary = pack(
                'H*',
                '000003f30000000000000001000000000000000000000022000003e90000'
                . '00222c78000472004eaeff28280041fa003a4eaeff224a806f2c20400c68'
                . '0002000e66224eaeff1c41fa00404eaeff220c8080000002660e72004eae'
                . 'ff28b084660470004e7570ff4e7500000000000000000000000000000002'
                . '000000010000001000000005000000180000000000000000000000000000'
                . '000200000001000000100000000200000018000003f2',
            );
            $guest = $machine->startHunk($binary, 'allocate a list of blocks');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testTaskTrapHandlerReceivesTheVectorNumberAndReturnsThroughRte(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // TRAP #4 enters tc_TrapCode with vector 36 followed by the user frame.
            $code = pack(
                'H*',
                '2c780004266e011441fa00202748003270044eaefeaa0c80000000046608'
                . '72004e4466024e7570ff4e750c9700000024660c082f000500046604702a'
                . '600270fe588f4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'task trap');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testRelocatedCpuTrapVectorCanChainToTheTaskHandler(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A relocated TRAP #6 vector runs first and tail-chains to the stock entry.
            $code = pack(
                'H*',
                '2c780004266e011441fa002c274800324bfa000a4eaeffe24e464e7541fa'
                . '003243fa000c214900984e7b88014e7370632f3800984e750c9700000026'
                . '660c0c80000000636604702a600270ff588f4e73',
            ) . str_repeat("\0", 160);
            $guest = $machine->startHunk(self::codeHunk($code), 'relocated trap');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testTaskTrapHandlerReceivesCpuFaultsWithTheirResumeAddresses(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Divide by zero, ILLEGAL, user MOVE to USP, TRAPV and both emulator lines.
            // The handler advances the saved PC only for faults that point at the instruction.
            $code = pack(
                'H*',
                '2c780004266e011441fa0020274800327e00700180fc00004afc4e60727f'
                . '52014e76a000f00020074e75201fde800c8000000005670c0c8000000007'
                . '670454af00024e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'task CPU faults');
            $exec->run();

            self::assertSame(45, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestBusFaultsReachTheRelocatedVectorAndTaskHandlerWithExtendedFrames(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3);
            // An unmapped data read and instruction fetch enter the relocated vector.
            // It checks the raw frame and chains to Exec, which adds vector number two.
            $code = pack(
                'H*',
                '2c780004266e011441fa00a4274800324bfa00384eaeffe27c002e0f20'
                . '39004000000c8600000001661cbe8f6618207cff0000044ed00c860000'
                . '00026608be8f660470004e7570ff4e7541fa00aa43fa000c214900084e'
                . '7b88014e7352860c860000000166240c570011663a0caf004000000002'
                . '66300c6f20390006662841faff9cb1ef000a661e601e0c57001266160c'
                . 'afff0000040002660c0cafff000004000a660260027cff2f3800084e75'
                . '0c97000000026632302f000c0800000d66280c860000000166100caf00'
                . '4000000006661641faff4e60140cafff0000040006660641faff526004'
                . '41faff5c2f48000e4fef000c4e73',
            ) . str_repeat("\0", 12);
            $guest = $machine->startHunk(self::codeHunk($code), 'guest bus fault frames');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false], 'unmapped exception vector')]
    #[TestWith([true], 'unmapped first handler instruction')]
    public function testGuestCanRecoverFromABusFaultDuringExceptionEntry(bool $handlerFetch): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3, memorySize: $handlerFetch ? 0x9000 : 0x8000);
            // Vector 4 either lies past RAM or points to an unmapped handler. Vector 2
            // inspects both frames, then resumes through two RTEs and signals a peer.
            $code = pack(
                'H*',
                '2c7800044bfa00304eaeffe27c004afc0c860000002a661a43fa00aa4e'
                . 'aefeda4a80670e2240701048404eaefebc70004e7570ff4e75307c7ff0'
                . '43fa001a21490008103a00966708217c0040000000104e7b88014e7370'
                . '00103a00800640001db0576642223c000080000c40001e660472404841'
                . 'b2af0002662c0caf00008000000a6622302f00080800000d6718302f00'
                . '0e0800000d660e41faff74b1ef001066047c2a60027cff41fa000a2f48'
                . '000a508f4e7370004e7b080141faff542f4800024e736e617469766520'
                . '657863657074696f6e207065657200',
            ) . chr((int) $handlerFetch);
            $guest = $machine->startHunk(self::codeHunk($code), 'fault entering a CPU exception');
            $received = false;
            $exec->addTask(new Task('native exception peer', priority: 1), static function () use ($exec, $guest, &$received): void {
                $exec->wait(1 << 20);
                self::assertSame(TaskState::Ready, $guest->state);
                $received = true;
            });

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertTrue($received);
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([false, false], 'unmapped interrupt vector')]
    #[TestWith([false, true], 'unmapped first interrupt handler instruction')]
    #[TestWith([true, false], 'unmapped trace vector')]
    #[TestWith([true, true], 'unmapped first trace handler instruction')]
    public function testGuestCanRecoverFromABusFaultDuringInterruptOrTraceEntry(bool $trace, bool $handlerFetch): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 3, memorySize: $handlerFetch ? 0x9000 : 0x8000);
            // Each exception targets the vector at $8000. The recovering handler
            // checks both frames, acknowledges the software interrupt and clears trace.
            $code = pack(
                'H*',
                '2c7800047c00103a012c670c4bfa00484eaeffe24e7160184bfa003c4e'
                . 'aeffe233fcc00400dff09a33fc800400dff09c0c860000002a661a43fa'
                . '00e44eaefeda4a80670e2240701048404eaefebc70004e7570ff4e7530'
                . '7c7f9c103a00d86708307c7fdc0057800043fa001c21490008103a00c3'
                . '670a23fc00400000000080004e7b88014e737000103a00ab0640001db0'
                . '576668223c000080000c40001e660472404841b2af000266520caf0000'
                . '8000000a6648302f000e0240ff00123a0076671a0c408000663441faff'
                . '4c302f00080240ff000c402000662260164a40661c41faff4e302f0008'
                . '0240ff000c402100660ab1ef001066047c2a60027cff33fc000400dff0'
                . '9c41fa000a2f48000a508f4e7370004e7b080102577fff4e736e617469'
                . '766520657863657074696f6e207065657200',
            ) . chr((int) $trace) . chr((int) $handlerFetch);
            $guest = $machine->startHunk(self::codeHunk($code), 'interrupt or trace entry fault');
            $received = false;
            $exec->addTask(new Task('native exception peer', priority: 1), static function () use ($exec, $guest, &$received): void {
                $exec->wait(1 << 20);
                self::assertSame(TaskState::Ready, $guest->state);
                $received = true;
            });

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
            self::assertTrue($received);
        } finally {
            $exec->shutdown();
        }
    }

    public function testStockTraceVectorCallsTheTaskTrapHandler(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Trace one instruction with the stock vector. The task trap checks the
            // vector number, clears the saved trace bit and returns through RTE.
            $code = pack(
                'H*',
                '2c780004206e011443fa001c214900327eff4bfa000c4eaeffe24e712007'
                . '4e75005780004e730c9f0000000966027e2a089700074e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'stock trace vector');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testInterruptNestsOnATraceFrameBeforeTheFirstTraceHandlerInstruction(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The traced INTREQ write raises an interrupt. Its frame must point to
            // the first trace handler instruction, which sees the IRQ's result in D7.
            $code = pack(
                'H*',
                '2c7800047eff33fcc00400dff09a4bfa00124eaeffe233fc800400df'
                . 'f09c20074e7541fa001421c8002441fa001c21c80064005780004e73'
                . '0c870000001566027e2a089700074e7341faffeeb1ef000266027e15'
                . '33fc000400dff09c4e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'interrupt preempts trace handler');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith(['4e40', 32, 0], 'TRAP')]
    #[TestWith(['4e76', 7, 0], 'TRAPV with overflow set')]
    #[TestWith(['4181', 6, 0], 'CHK with a negative operand')]
    #[TestWith(['80c2', 5, 0], 'DIVU with zero divisor')]
    #[TestWith(['4e40', 32, 1], 'bus fault reading the TRAP vector')]
    #[TestWith(['4e40', 32, 2], 'bus fault fetching the first TRAP handler instruction')]
    public function testTraceFollowsInstructionTrapEntry(string $opcode, int $vector, int $faultMode): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, memorySize: $faultMode === 1 ? 0x8000 : 0x9000);
            // Trace must see two short frames and execute before the trap handler.
            // A fault entering the trap instead delivers vector 2 and drops the trace.
            $code = pack(
                'H*',
                '2c7800047eff70ff720574004bfa000c4eaeffe2' . $opcode . '20074e7593c9'
                . '1c3a00d46710327c7f804e7b980141fa00762348000841fa002c2348'
                . '00247600363a00b2d3c341fa00500c060001670e0c0600026606207c'
                . '004000002288005780024e737efe38170244ff000c442000662441fa'
                . '0024b1ef0002661a382f00060244ff000c448000660c41faff8eb1ef'
                . '000866027e154e730c07001566027e2a089700074e730caf00008000'
                . '000a66320c0700ff662c38170c06000166120c440015661e0caf0000'
                . '80000002661460100c440016660c0caf00400000000266027e1591c8'
                . '4e7b880141faffae2f48000a508f4e73',
            ) . pack('nC', 4 * $vector, $faultMode);
            $guest = $machine->startHunk(self::codeHunk($code), 'trace after instruction trap entry');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testTrapTraceAndInterruptHandlersUnwindInReverseEntryOrder(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // The trace handler requests an interrupt before returning to the
            // TRAPV handler. The IRQ checks all three saved PCs before returning.
            $code = pack(
                'H*',
                '2c78000433fcc00800dff09a7e004bfa000c4eaeffe24e7620074e7541fa'
                . '005e21c8001c41fa004221c8002441fa000c21c80068005780024e734a87'
                . '662041fa0030b1ef0002661641fa0032b1ef0008660c41faffc4b1ef000e'
                . '66027e0133fc000800dff09c4e7333fc800800dff09c0c87000000016602'
                . '7e024e730c870000000266027e2a089700074e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'interrupt during traced instruction trap');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testChkPreservesItsConditionCodeInTheTaskTrapFrame(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // CHK on a negative value passes vector six and leaves N set after RTE.
            $code = pack('H*', '2c780004266e011441fa00162748003270ff41bc00056a0420074e7570ff4e752e1f4e73');
            $guest = $machine->startHunk(self::codeHunk($code), 'CHK exception');
            $exec->run();

            self::assertSame(6, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith(['4e4970ff4e75', 41], 'unhandled user trap')]
    #[TestWith(['2c780004266e011441fa0016274800324bfa000a4eaeffe270634e754e494e73588f4e73', 41], 'supervisor trap with a user handler')]
    #[TestWith(['2c780004266e011441fa001a274800324bfa000a4eaeffe270014e753039004000004e7341fafffc2f48000e4fef000c4e73', 2], 'supervisor bus fault with a user handler')]
    #[TestWith(['2c7800044bfa000c4eaeffe24afc70ff4e75704048404e7b08014e73', 2], 'unreadable bus fault vector')]
    #[TestWith(['21fc00400000000820390040000070ff4e75', 2], 'unmapped bus fault handler')]
    #[TestWith(['2c7800044bfa000a4eaeffe270ff4e752e7c004000004afc', 2], 'unwritable supervisor stack')]
    public function testDefaultTaskTrapReportsItsCpuVectorAcrossRestart(string $code, int $vector): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            $guest = $machine->startHunk(self::codeHunk(pack('H*', $code)), 'unhandled task trap');
            $exec->run();

            self::assertNull($machine->exitCode($guest));
            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x0202, 0x4E75)), 'read trap alert');
            $exec->run();
            self::assertSame(0x80000000 + $vector - 0x100000000, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestPrivilegedInstructionEntersThePrivilegeViolationVector(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // A user-mode MOVEC must fault with its own PC in the frame. The handler skips it.
            $code = pack(
                'H*',
                '41fa000e21c8002070074e7b08014e7541fafff8b1ef00026608702a'
                . '58af00024e7370ff58af00024e73',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest privilege violation');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testDefaultTaskExceptionUsesTheFatalAlertHandler(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Enable bit 5 with SetExcept and post it with SetSignal.
            $code = pack('n*', 0x2C78, 4, 0x7020, 0x7220, 0x4EAE, 0xFEC8, 0x7020, 0x7220, 0x4EAE, 0xFECE, 0x70FF, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'default task exception');

            $exec->run();

            self::assertNull($machine->exitCode($guest));
            $probe = $machine->startHunk(self::codeHunk(pack('n*', 0x2C78, 4, 0x202E, 0x0202, 0x4E75)), 'read exception alert');
            $exec->run();
            self::assertSame(GuestExec::TASK_EXCEPTION_RETURN_PC - 0x80000000, $machine->exitCode($probe));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSignalAndTrapVectorsUseV40RegisterBitSelection(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Explicit requests select a D0 bit index modulo 32. The trap allocator
            // uses the top half of D1 for bits beyond its stored 16-bit mask.
            $code = pack(
                'H*',
                '2c780004266e0114203c1234563e4eaefeb60c801234563e660000fe0c'
                . '81bfffffff660000f4203c1234563e4eaefeb60c80ffffffff660000e0'
                . '203cabcdef3e4eaefeb0082b00060012660000cc701f4eaefeb60c8000'
                . '00001f660000bc203c123456ff4eaefeb0082b00070012670000a8203c'
                . '123456ff4eaefeb60c800000001e66000094223caabbbeef203c111100'
                . '224eaefeaa0c8011110022667a0c81aabb800466720c6b80040022666a'
                . '7200203c123400144eaefeaa0c801234001466560c8100108004664e0c'
                . '6b8004002266464eaefeaa0c80ffffffff663a70144eaefea40c810000'
                . '8004662c70224eaefea40c6b80000022661e203c123456ff4eaefeaa0c'
                . '800000000e660c0c6bc0000022660470004e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest signal and trap bit selection');

            $exec->run();

            self::assertSame(0, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testSignalAllocationAndReleaseSetTheV40ConditionCodes(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Check success, a duplicate allocation, release, and the low-byte
            // $FF no-op. Set flags before each call to expose stale results.
            $code = pack(
                'H*',
                '2c780004266e0114701844fc001b4eaefeb624404eaefdf00c4000144e71'
                . '660000aeb4fc0018660000a6b3cb660000a00c81feffffff660000967018'
                . '44fc001b4eaefeb624404eaefdf00c4000184e716600007cb4fcffff6600'
                . '0074b2ab00126600006c701844fc001b4eaefeb04eaefdf00c4000104e71'
                . '66000054b3cb6600004eb2ab001266000046203c343434ff7217327c002a'
                . '44fc001b4eaefeb024404eaefdf00c4000144e7166000022b5fc343434ff'
                . '66000018b2fc002a660000100c810000001766000006702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'signal allocation flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([1], 'crosses instruction batches')]
    #[TestWith([256], 'same instruction batch')]
    public function testGuestStoresToTheSignalAllocationMaskAffectAllocSignal(int $batch): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: $batch);
            // Mark bit 24 allocated directly, ask for it, then clear it and
            // repeat the call. PHP Exec must see both stores to tc_SigAlloc.
            $code = pack(
                'H*',
                '2c780004266e011400ab01000000001270184eaefeb60c80ffffffff6624'
                . '202b001208000018671a02abfeffffff001270184eaefeb60c8000000018'
                . '6604702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest signal allocation mask');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestSignalAllocationAndFreeResumeUsingTheRepairedExecBase(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Both calls fault reading ThisTask. The handler points A6 at
            // a separate ExecBase whose task owns the masks under test.
            $code = pack(
                'H*',
                '2a78000441fa009821c8000849fa009847fa01ac294b0114277c0100'
                . '00000016277c01000010001a277c01000000001e7e002c7c00400000'
                . '70184eadfeb6665ab3cb66560c8000000018664e0c81feffffff6646'
                . '0cab010000000012663c4aab001666360cab00000010001a662c4aab'
                . '001e66262c7c004000004eadfeb0661ab3cb66164a8166124aab0012'
                . '660c0c87000000026604702a4e7570ff4e7552872c4c508f4e73',
            ) . str_repeat("\0", 314);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover guest signal allocation and free');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestStoresToTheReceivedWaitAndExceptionMasksReachExec(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            // AllocSignal clears its bit from the received and wait masks.
            // Wait then consumes a second signal received through a RAM store.
            $code = pack(
                'H*',
                '2c780004266e0114277c01000000001a277c030000000016277c04000000'
                . '001e70184eaefeb60c8000000018663e4aab001a66380cab020000000016'
                . '662e0cab04000000001e6624277c02000000001a203c020000004eaefec2'
                . '0c8002000000660a4aab001a6604702a4e7570ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'guest signal wait masks');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestStoresToAMappedTaskReachNativeExecCalls(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec, instructionsPerBatch: 1);
            $peer = $exec->addTask(new Task('native mask peer', priority: -5), static function () use ($exec): void {
                self::assertSame((1 << 25) | (1 << 26), $exec->wait(-1));
                self::assertSame(-1, $exec->running()->sigWait);
                self::assertSame(-1, $exec->allocSignal(24));
            });
            $exec->run();
            self::assertSame(TaskState::Waiting, $peer->state);
            // FindTask projects the PHP task into guest RAM. Write the
            // allocation and received masks while it is blocked in Wait.
            $code = pack('H*', '2c78000443fa00244eaefeda4a806716204000a801000000001200a802000000001a702a4e7570ff4e75')
                . "native mask peer\0";
            $guest = $machine->startHunk(self::codeHunk($code), 'native peer signal masks');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
            self::assertSame(TaskState::Waiting, $peer->state);
            $exec->signal($peer, 1 << 26);
            $exec->run();
            self::assertSame(TaskState::Removed, $peer->state);
        } finally {
            $exec->shutdown();
        }
    }

    public function testTrapAllocationAndReleaseSetFlagsFromTheAllocationWord(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Release trap 15, allocate it automatically, then request it a
            // second time. Flags describe the stored word even if D1 is wider.
            $code = pack(
                'H*',
                '2c780004266e0114223c01234567700f44fc001b4eaefea424404eaefdf0'
                . '0c4000144e716670b4fc000f666ab3cb66660c8101230000665e4a6b0022'
                . '665870ff44fc001b4eaefeaa24404eaefdf00c4000184e716640b4fc000f'
                . '663a0c810123800066320c6b80000022662a700f44fc001b4eaefeaa2440'
                . '4eaefdf00c4000184e716612b4fcffff660c0c81012380006604702a4e75'
                . '70ff4e75',
            );
            $guest = $machine->startHunk(self::codeHunk($code), 'trap allocation flags');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testTrapAllocationAndReleaseUseTheLiveExtendedTaskRecord(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Select a guest-supplied ETask and check that alloc/free address
            // its trap mask. Restore the original task fields before exit.
            $code = pack(
                'H*',
                '2c780004266e01142e2b00221c2b000e49fa0062274c0022002b0008'
                . '000e397c80020028223c1234567870ff4eaefeaa0c800000000e6630'
                . 'b1cc662c0c811234c00266240c6cc0020028661cb9eb002266167001'
                . '4eaefea4b1cc660c0c6cc00000286604702a600270ff1746000e2747'
                . '00224e75',
            ) . str_repeat("\0", 86);
            $guest = $machine->startHunk(self::codeHunk($code), 'live ETask trap allocation');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testGuestTrapAllocationAndFreeResumeUsingTheRepairedTaskAndExtension(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // Repair ThisTask's base on both calls. During allocation, repair
            // the extended trap word address after the task lookup succeeds.
            $code = pack(
                'H*',
                '2a78000441fa008021c8000849fa009047fa01a445fa01c8294b0114'
                . '177c0008000e277c004000000022357c800000287e002c7c00400000'
                . '223c1234567870ff4eadfeaa0c800000000e66360c811234c000662e'
                . 'b1ca662ab3cb66260c6ac0000028661e2c7c004000004eadfea40c6a'
                . '80000028660c0c87000000036604702a4e7570ff4e7552870c870000'
                . '000267042c4c6006274a0022204a508f4e73',
            ) . str_repeat("\0", 362);
            $guest = $machine->startHunk(self::codeHunk($code), 'Recover guest trap allocation and free');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testFreeTrapMakesTheHighestUnreservedTrapAvailableAgain(): void
    {
        $exec = new Exec();
        try {
            $machine = $this->machine($exec);
            // AllocTrap(-1), FreeTrap(result), AllocTrap(-1), RTS.
            $code = pack('n*', 0x2C78, 4, 0x70FF, 0x4EAE, 0xFEAA, 0x4EAE, 0xFEA4, 0x70FF, 0x4EAE, 0xFEAA, 0x4E75);
            $guest = $machine->startHunk(self::codeHunk($code), 'allocate a trap number');

            $exec->run();

            self::assertSame(14, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    #[TestWith([0x188, 390], 'FindPort')]
    #[TestWith([0x214, 594], 'FindSemaphore')]
    public function testGuestPublicLookupReadsTheLiveListAndRetriesAFaultingName(int $list, int $vector): void
    {
        $exec = new Exec(quantum: PHP_INT_MAX);
        try {
            $machine = $this->machine($exec);
            // Find the only node in an alternate list. Its name pointer faults.
            // The handler verifies task nesting and lets the comparison retry.
            $code = pack(
                'H*',
                '2c78000441fa009438183a1047f65000266b000249fa00884bfa02a645f4'
                . '400041ea0004248d254d00082a882b4a00042b7c00400000000a197c00ff'
                . '0127197c00ff012641fa003221c800082c4c43fa00427e004e93b08d661a'
                . '0c070001661445fa0030b3ca660c0c2e00ff01276604702a4e7570ff4e75'
                . '0caf00400000000266084a2e012766027e0141fa0006508f4e73',
            ) . "lookup\0\0" . pack('n*', $list, -$vector) . str_repeat("\0", 0x222 + 14);
            $guest = $machine->startHunk(self::codeHunk($code), 'Public lookup with a repaired name');
            $exec->run();

            self::assertSame(42, $machine->exitCode($guest));
        } finally {
            $exec->shutdown();
        }
    }

    public function testFindPortReturnsZeroIfThereIsNoMemoryForItsHandle(): void
    {
        $exec = new Exec();
        try {
            $exec->ports->addPort(new MsgPort('php.echo', action: PortAction::Ignore));
            // MOVEA.L $4.W,A6 / LEA name(PC),A1 / FindPort() / RTS / name.
            $code = pack('n*', 0x2C78, 4, 0x43FA, 8, 0x4EAE, 0xFE7A, 0x4E75) . "php.echo\0";
            $image = self::codeHunk($code);
            $roomy = $this->machine($exec);
            $found = $roomy->startHunk($image, 'roomy');
            $exec->run();
            self::assertGreaterThan(0, $roomy->exitCode($found));

            $full = $this->machine($exec, memorySize: 0x4080);
            $missing = $full->startHunk($image, 'full');
            $exec->run();
            self::assertSame(0, $full->exitCode($missing));
        } finally {
            $exec->shutdown();
        }
    }

    private static function codeHunk(string $code): string
    {
        $words = intdiv(strlen($code) + 3, 4);

        return pack('N*', 1011, 0, 1, 0, 0, $words, 1001, $words)
            . str_pad($code, $words * 4, "\0")
            . pack('N', 1010);
    }

    /** @param array<int, string> $romImages */
    private function machine(
        Exec $exec,
        int $instructionsPerBatch = 256,
        int $memorySize = 2 * 1024 * 1024,
        bool $quickInterrupts = false,
        int $gayleId = 0,
        array $romImages = [],
    ): Machine {
        $root = getenv('PHPEXEC_68K_ROOT');
        $root = $root === false ? __DIR__ . '/../../68PHPhousand' : $root;
        if (!is_file($root . '/src/bootstrap.php')) {
            self::markTestSkipped('Set PHPEXEC_68K_ROOT to a 68PHPhousand checkout.');
        }

        return new Machine($exec, $root, $memorySize, $instructionsPerBatch, quickInterrupts: $quickInterrupts, gayleId: $gayleId, romImages: $romImages);
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use ABadCafe\G8PHPhousand\Device\Memory\IInstructionSource;
use ABadCafe\G8PHPhousand\Processor\Base;
use ABadCafe\G8PHPhousand\Processor\InstructionCache;
use ABadCafe\G8PHPhousand\Processor\IRegister;
use ABadCafe\G8PHPhousand\Processor\Opcode\IMove;
use ABadCafe\G8PHPhousand\Processor\Opcode\IFlow;
use ABadCafe\G8PHPhousand\Processor\Opcode\ISpecial;
use ABadCafe\G8PHPhousand\Processor\Sign;
use ABadCafe\G8PHPhousand\Processor\TTranslation;

/** @internal Shared execution engine with bounded execution. */
final class Interpreter extends Base
{
    use TTranslation;

    protected const DEFAULT_CACHE_CONTROL = IRegister::CACR_ENABLE;

    private readonly InterpreterAccess $access;
    private ?int $exceptionReturnFrame = null;
    private ?int $exceptionVector = null;
    private ?string $busFaultPrefix = null;
    private bool $failedOpcodeFetch = false;
    private bool $checkingBounds = false;
    private ?int $boundsResumePc = null;

    private const array REGISTERS = [
        ...IRegister::DATA_NAMES,
        ...IRegister::ADDR_NAMES,
        IRegister::PC_NAME,
        IRegister::SR_NAME,
        IRegister::CCR_NAME,
        IRegister::USP_NAME,
        IRegister::SSP_NAME,
    ];

    public function __construct(InterpreterBus $memory, bool $privilegedStatusReads = false)
    {
        $this->access = interface_exists(IInstructionSource::class)
            ? new class ($memory) extends InterpreterAccess implements IInstructionSource {}
        : new InterpreterAccess($memory);
        parent::__construct($this->access);
        $this->configureTranslationCache($memory);
        // The generated BRA.W and BSR.W handlers use an unsigned displacement.
        // Extended BSR also needs to stack the address after its operand.
        $this->aExactHandler[IFlow::OP_BRA] = function (): void {
            $this->branchExtension(2, link: false);
        };
        $this->aExactHandler[IFlow::OP_BSR] = function (): void {
            $this->branchExtension(2, link: true);
        };
        $this->aExactHandler[IFlow::OP_BSR | 0xFF] = function (): void {
            $this->branchExtension(4, link: true);
        };
        $orToStatus = $this->aExactHandler[0x007C] ?? throw new \LogicException('The CPU has no ORI-to-SR handler');
        $this->aExactHandler[0x007C] = function (int $opcode) use ($orToStatus): void {
            if (($this->getRegister('sr') & GuestSupervisor::SUPERVISOR) === 0) {
                $this->processPrivilegeViolation();

                return;
            }
            $orToStatus($opcode);
        };
        $this->aExactHandler[0x40C0] = function () use ($privilegedStatusReads): void {
            $status = $this->readStatusWord($privilegedStatusReads);
            if ($status !== null) {
                $this->writeStatusToD0($status);
            }
        };
        foreach ([0x40D7 => 0, 0x40E7 => 2] as $opcode => $predecrement) {
            $this->aExactHandler[$opcode] = function () use ($privilegedStatusReads, $predecrement): void {
                $status = $this->readStatusWord($privilegedStatusReads);
                if ($status !== null) {
                    $stack = ($this->getRegister('a7') - $predecrement) & 0xFFFFFFFF;
                    $this->access->memory->writeWord($stack, $status);
                    $this->setRegister('a7', $stack);
                }
            };
        }
        // The upstream MOVE from CCR handler currently uses an invalid mask reference.
        $this->aExactHandler[IMove::OP_MOVE_CCR] = function (): void {
            $this->writeStatusToD0($this->getRegister('ccr'));
        };
        $this->aExactHandler[0x205F] = function (): void {
            // MOVEA.L (SP)+,A0 must leave the stack unchanged on a failed read.
            $stack = $this->getRegister('a7');
            $this->setRegister('a0', $this->access->memory->readLong($stack));
            $this->setRegister('a7', ($stack + 4) & 0xFFFFFFFF);
        };
    }

    private function writeStatusToD0(int $status): void
    {
        $this->setRegister('d0', ($this->getRegister('d0') & 0xFFFF0000) | ($status & IRegister::SR_CCR_MASK));
    }

    private function readStatusWord(bool $privilegedRead): ?int
    {
        $status = $this->getRegister('sr');
        if ($privilegedRead && ($status & GuestSupervisor::SUPERVISOR) === 0) {
            $this->processPrivilegeViolation();

            return null;
        }

        return (($status << 8) | $this->getRegister('ccr')) & IRegister::SR_CCR_MASK;
    }

    public function resetMemory(InterpreterBus $memory): void
    {
        $this->access->memory->setTranslationExit(null);
        $this->access->memory = $memory;
        $this->configureTranslationCache($memory);
        $this->setRegister(IRegister::VBR_NAME, 0);
        $this->setRegister(IRegister::CAAR_NAME, 0);
        $this->setRegister(IRegister::CACR_NAME, self::DEFAULT_CACHE_CONTROL | IRegister::CACR_CLEAR_ALL);
    }

    private function configureTranslationCache(InterpreterBus $memory): void
    {
        if (!class_exists(InstructionCache::class)) {
            return;
        }

        $mapped = [[0, $memory->ramSize(), false]];
        foreach ($memory->romImages() as $address => $bytes) {
            $mapped[] = [$address, $address + strlen($bytes), true];
        }
        $executableRanges = [
            [0, GuestExec::PUT_MSG_START],
            [GuestExec::GET_MSG_END, GuestExec::ADD_PORT_START],
            [GuestExec::ADD_PORT_END, GuestExec::ADD_SEMAPHORE_START],
            [GuestExec::ADD_SEMAPHORE_END, GuestExec::INIT_SEMAPHORE_BIND],
            [GuestExec::INIT_SEMAPHORE_BIND + 2, GuestExec::FIND_PUBLIC_START],
            [GuestExec::MAKE_LIBRARY_CALL_END, GuestExec::LOW_STUB_START],
            [GuestExec::END_STUBS, GuestExec::EXTRA_STUB_START],
            [GuestExec::EXTRA_STUB_END, GuestExec::CLOSE_DEVICE_START],
            [GuestExec::MODULE_CALL_END, GuestExec::RAW_PUT_SELECT_START],
            [GuestExec::RAW_PUT_SELECT_END, GuestExec::SEND_IO_START],
            [GuestExec::SEND_IO_END, GuestExec::WAIT_PORT_START],
            [GuestExec::UPPER_STUB_END, GuestExec::STACK_SWAP_START],
            [GuestExec::GET_MSG_LINKS_END, GuestExec::WAIT_LINK],
            [GuestExec::WAIT_LINK_END, GuestExec::OPEN_LIBRARY_START],
            [GuestExec::OPEN_LIBRARY_END, GuestExec::SIGNAL_ALLOC_START],
            [GuestExec::WAIT_PARK_END, GuestInterrupts::CUSTOM_BASE],
            [GuestInterrupts::CUSTOM_BASE + 0x200, 0x100000000],
        ];
        $ranges = [];
        foreach ($mapped as [$start, $end, $immutable]) {
            foreach ($executableRanges as [$lower, $upper]) {
                $first = (max($start, $lower) + 1) & ~1;
                $last = min($end, $upper) & ~1;
                if ($first < $last) {
                    $ranges[] = [$first, $last - $first, $immutable];
                }
            }
        }
        // The attachment method is available on revisions that supply the cache class.
        new \ReflectionMethod($this, 'setInstructionCache')->invoke($this, new InstructionCache($ranges));
        $cpu = \WeakReference::create($this);
        $memory->setTranslationExit(static function () use ($cpu): void {
            $cpu->get()?->invalidateTranslations(null);
        });
    }

    private function branchExtension(int $width, bool $link): void
    {
        $operand = $this->getPC();
        $memory = $this->access->memory;
        $displacement = $width === 2 ? Sign::extWord($memory->readWord($operand)) : Sign::extLong($memory->readLong($operand));
        if ($link) {
            $stack = ($this->getRegister('a7') - 4) & 0xFFFFFFFF;
            $memory->writeLong($stack, ($operand + $width) & 0xFFFFFFFF);
            $this->setRegister('a7', $stack);
        }
        $this->setPC(($operand + $displacement) & 0xFFFFFFFF);
    }

    public function getName(): string
    {
        return 'PHPExec 68k';
    }

    /** @param array<string, int> $registers */
    public function restore(array $registers): void
    {
        foreach (self::REGISTERS as $name) {
            $this->setRegister($name, $registers[$name] ?? 0);
        }
    }

    /** @return array<string, int> */
    public function snapshot(): array
    {
        $registers = [];
        foreach (self::REGISTERS as $name) {
            $registers[$name] = $this->getRegister($name);
        }

        return $registers;
    }

    /** @param (\Closure(int, int, int): bool)|null $hasReachedReturn */
    public function runBatch(int $limit, ?\Closure $hasReachedReturn = null): bool
    {
        $this->exceptionReturnFrame = null;
        $this->exceptionVector = null;
        $this->busFaultPrefix = null;
        $this->failedOpcodeFetch = false;
        $retired = 0;
        while ($retired < $limit) {
            $pc = $this->getPC();
            if ($this->access->memory->isHostCallPc($pc)) {
                return false;
            }
            if ($hasReachedReturn !== null && $hasReachedReturn($pc, $this->getRegister('a7'), $this->getRegister('sr'))) {
                return false;
            }
            // A patched reschedule can return to a live stack address inside a span.
            $translationBudget = $hasReachedReturn === null ? $limit : $retired + 1;
            if (!$this->translate($retired, $translationBudget)) {
                if ($this->step()) {
                    return true;
                }
                ++$retired;
            }
            if ($this->exceptionVector() !== null || $this->exceptionReturnFrame() !== null || $this->access->memory->interruptPending($this->getRegister('sr'))) {
                return false;
            }
        }

        return false;
    }

    private function translate(int &$retired, int $limit): bool
    {
        $status = $this->getRegister('sr');
        if (($this->getRegister('cacr') & IRegister::CACR_ENABLE) === 0 || ($status & GuestSupervisor::TRACE) !== 0) {
            return false;
        }
        $opcode = 0;
        try {
            $translated = $this->executeTranslation($retired, $limit, $opcode);
        } catch (BusFault $fault) {
            // Translated bus operations publish the faulting opcode and its operand PC.
            $this->recordBusFault($fault, ($this->getPC() - 2) & 0xFFFFFFFF, $status, $opcode);

            return true;
        }
        if ($translated && $this->getPC() > 0xFFFFFFFF) {
            $this->setPC($this->getPC());
        }

        return $translated;
    }

    public function step(): bool
    {
        $this->exceptionReturnFrame = null;
        $this->exceptionVector = null;
        $this->busFaultPrefix = null;
        $this->failedOpcodeFetch = false;
        $pc = $this->getPC();
        $status = $this->getRegister('sr');
        $tracing = ($status & GuestSupervisor::TRACE) !== 0;
        try {
            $opcode = $this->access->memory->readWord($pc);
        } catch (BusFault $fault) {
            $this->failedOpcodeFetch = true;
            $this->recordBusFault($fault, $pc, $status);

            return false;
        }
        $handler = $this->aExactHandler[$opcode] ?? null;
        if ($opcode === ISpecial::OP_ILLEGAL || ($handler === null && $opcode >= 0xF000)) {
            $this->exceptionVector = $opcode === ISpecial::OP_ILLEGAL ? 4 : 11;

            return false;
        }
        if ($handler === null && ($opcode & 0xF000) === 0xA000) {
            $this->exceptionVector = 10;

            return false;
        }
        if ($handler === null) {
            throw new \DomainException(sprintf('Unsupported 68k opcode $%04X at $%08X', $opcode, $pc));
        }

        $this->setPC($pc + 2);
        if ($opcode === ISpecial::OP_TRAPV && ($this->getRegister('ccr') & IRegister::CCR_OVERFLOW) !== 0) {
            $this->exceptionVector = 7;

            return $tracing;
        }
        $supervisorReturn = $opcode === 0x4E73 && ($status & GuestSupervisor::SUPERVISOR) !== 0;
        $frame = $supervisorReturn ? $this->getRegister('a7') : null;
        $this->checkingBounds = ($opcode & 0xF1C0) === ISpecial::OP_CHK_W;
        $this->boundsResumePc = null;
        try {
            $handler($opcode);
        } catch (BusFault $fault) {
            $this->recordBusFault($fault, $pc, $status, $opcode);

            return false;
        } catch (\DivisionByZeroError) {
            $this->exceptionVector = 5;
        } catch (\Exception $error) {
            throw new \DomainException(sprintf('68k instruction $%04X at $%08X: %s', $opcode, $pc, $error->getMessage()), previous: $error);
        } finally {
            $this->checkingBounds = false;
        }
        $this->finishBoundsFault($status);
        if ($this->exceptionVector() === 8) {
            $this->setPC($pc);
        }
        if ($supervisorReturn && ($this->getRegister('sr') & GuestSupervisor::SUPERVISOR) === 0) {
            $this->setRegister('ssp', $this->getRegister('a7'));
            $this->setRegister('a7', $this->getRegister('usp'));
        }
        $this->exceptionReturnFrame = $frame;

        return $tracing && ($this->exceptionVector === null || GuestSupervisor::isInstructionTrap($this->exceptionVector));
    }

    public function exceptionReturnFrame(): ?int
    {
        return $this->exceptionReturnFrame;
    }

    public function exceptionVector(): ?int
    {
        return $this->exceptionVector;
    }

    public function busFaultPrefix(): ?string
    {
        return $this->busFaultPrefix;
    }

    public function failedOpcodeFetch(): bool
    {
        return $this->failedOpcodeFetch;
    }

    private function recordBusFault(BusFault $fault, int $pc, int $status, ?int $opcode = null): void
    {
        // The bus interface shares one read operation for data and instruction extensions.
        $program = !$fault->writing && ($opcode === null || $fault->address === $this->getPC());
        $function = $program ? 2 : 1;
        $mode = ($status & GuestSupervisor::SUPERVISOR) !== 0 ? 4 : 0;
        $access = $fault->writing ? 0 : 0x10;
        $this->busFaultPrefix = pack('nNn', $access | $mode | $function, $fault->address, $opcode ?? 0);
        $this->exceptionVector = BusFault::VECTOR;
        $this->setRegister('sr', $status);
        $this->setPC($pc);
    }

    protected function prepareUserTrap(int $iTrapNumber): void
    {
        $this->exceptionVector = 32 + $iTrapNumber;
    }

    protected function processPrivilegeViolation(): false
    {
        $this->exceptionVector = 8;

        return false;
    }

    protected function beginStackFrame(int $iProgramCounter): void
    {
        if ($this->checkingBounds) {
            $this->boundsResumePc = $iProgramCounter;
        } else {
            parent::beginStackFrame($iProgramCounter);
        }
    }

    private function finishBoundsFault(int $status): void
    {
        if ($this->boundsResumePc === null) {
            return;
        }
        // The CPU has evaluated the operands and set the condition code. Exec owns frame entry.
        $this->setPC($this->boundsResumePc);
        if (($status & GuestSupervisor::SUPERVISOR) === 0) {
            $this->setRegister('a7', $this->getRegister('usp'));
        }
        $this->setRegister('sr', $status);
        $this->exceptionVector = 6;
    }
}

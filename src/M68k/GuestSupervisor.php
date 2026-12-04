<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Stack and status changes for the guest CPU's supervisor calls. */
final class GuestSupervisor
{
    public const int SUPERVISOR = 0x20; // S bit in the interpreter's high SR byte
    public const int TRACE = 0x80; // T bit in the interpreter's high SR byte
    public const int BUS_FAULT_PREFIX_SIZE = 8;
    private const int STACK_SIZE = 4096;

    private ?int $stack = null;

    /** @var array<int, int> Stack spans to retire from Supervisor frames. */
    private array $frameSizes = [];

    public function __construct(private readonly Memory $memory) {}

    public static function isInstructionTrap(int $vector): bool
    {
        return ($vector >= 32 && $vector <= 47) || in_array($vector, [5, 6, 7], true);
    }

    /** @param array<string, int> $registers */
    public function call(
        array &$registers,
        int $returnPc,
        ?int $defaultStack = null,
        bool $extendedFrame = false,
    ): void {
        $sp = $registers['a7'] ?? 0;
        $status = $registers['sr'] ?? 0;
        $statusWord = $status << 8 | ($registers['ccr'] ?? 0);
        $frameSize = $extendedFrame ? 8 : 6;
        if (($status & self::SUPERVISOR) !== 0) {
            $frame = ($sp - $frameSize) & 0xFFFFFFFF;
        } else {
            $frame = $this->stackPointer($registers, $defaultStack) - $frameSize;
            $registers['usp'] = $sp;
        }
        $this->memory->writeWord($frame, $statusWord);
        $this->memory->writeLong($frame + 2, $returnPc);
        if ($extendedFrame) {
            $this->memory->writeWord($frame + 6, 0x20);
        }
        $this->trackFrame($frame, $extendedFrame);
        $registers['a7'] = $frame;
        $registers['sr'] = $status | self::SUPERVISOR;
        $registers['pc'] = $registers['a5'] ?? 0;
    }

    public function trackFrame(int $frame, bool $extended): void
    {
        $this->frameSizes[$frame] = $extended ? 8 : 6;
    }

    /** @param array<string, int> $registers */
    public function preparePrivilegeStack(array &$registers, ?int $defaultStack): void
    {
        $registers['ssp'] = $this->stackPointer($registers, $defaultStack);
    }

    /** @param array<string, int> $registers */
    public function stackPrivilegeCall(array &$registers, bool $extended): void
    {
        $this->call($registers, $registers['pc'] ?? 0, extendedFrame: $extended);
        $registers['sr'] = ($registers['sr'] ?? 0) & ~self::TRACE;
    }

    /** @param array<string, int> $registers */
    public function promoteUserStack(array &$registers, int $statusWord): void
    {
        $this->requireSupervisor($registers);
        $frame = $registers['a7'] ?? 0;
        unset($this->frameSizes[$frame]);
        // The guest RTS reads the live caller's return address from this stack.
        $registers['a7'] = $registers['usp'] ?? 0;
        $registers['sr'] = (($statusWord >> 8) & 0xFF) | self::SUPERVISOR;
        $registers['d0'] = ($frame + 2) & 0xFFFFFFFF;
        $registers['ccr'] = ($statusWord & 0x10) | ($registers['d0'] === 0 ? 4 : (($registers['d0'] & 0x80000000) !== 0 ? 8 : 0));
    }

    /** @param array<string, int> $registers */
    public function leaveSupervisorMode(array &$registers, int $supervisorStack): void
    {
        $this->requireSupervisor($registers);
        // The guest already popped its continuation. A7 is now the user stack.
        $registers['usp'] = $registers['a7'] ?? 0;
        $registers['ssp'] = $supervisorStack;
        $registers['sr'] = ($registers['sr'] ?? 0) & ~self::SUPERVISOR;
    }

    /**
     * SetSR can select a different stack from the one holding the original caller.
     * Keep an explicitly redirected exception return supplied by a guest hook.
     *
     * @param array<string, int> $registers
     */
    public function returnAcrossStackBanks(array &$registers, int $oldStatus, int $newStatus, int $exit): void
    {
        $supervisorBit = self::SUPERVISOR << 8;
        if ((($oldStatus ^ $newStatus) & $supervisorBit) === 0) {
            return;
        }
        $frame = $registers['a7'] ?? 0;
        if ($this->memory->readLong($frame + 2) !== $exit) {
            return;
        }
        if (($oldStatus & $supervisorBit) === 0) {
            $slot = $registers['usp'] ?? 0;
            $this->memory->writeLong($frame + 2, $this->memory->readLong($slot));
            $registers['usp'] = ($slot + 4) & 0xFFFFFFFF;
        } else {
            $size = $this->frameSizes[$frame] ?? 6;
            $slot = ($frame + $size) & 0xFFFFFFFF;
            $this->memory->writeLong($frame + 2, $this->memory->readLong($slot));
            $this->frameSizes[$frame] = $size + 4;
        }
    }

    public function release(): void
    {
        if ($this->stack !== null) {
            $this->memory->release($this->stack);
        }
    }

    /** @param array<string, int> $registers */
    public function debugStackTop(array $registers, bool $functionCall): int
    {
        return (($registers['sr'] ?? 0) & self::SUPERVISOR) !== 0
            ? ($registers['a7'] ?? 0) + ($functionCall ? 4 : 0)
            : $this->stackPointer($registers);
    }

    /** @param array<string, int> $registers */
    public function enterException(array &$registers, int $handler, ?int $level = null): int
    {
        $frame = $this->stackException($registers, $level);
        $registers['pc'] = $handler;

        return $frame;
    }

    /** @param array<string, int> $registers */
    public function stackException(array &$registers, ?int $level = null, ?string $prefix = null): int
    {
        $status = $registers['sr'] ?? 0;
        $sp = $registers['a7'] ?? 0;
        if (($status & self::SUPERVISOR) === 0) {
            $registers['usp'] = $sp;
            $saved = $registers['ssp'] ?? 0;
            $sp = $level === null ? $this->stackPointer($registers) : ($saved !== 0 ? $saved : GuestInterrupts::STACK_TOP);
        }
        $frame = $sp - 6;
        $stack = $frame - strlen($prefix ?? '');
        $this->memory->write($stack, ($prefix ?? '') . pack('nN', $status << 8 | ($registers['ccr'] ?? 0), $registers['pc'] ?? 0));
        $registers['a7'] = $stack;
        $registers['sr'] = self::SUPERVISOR | ($level ?? ($status & 7));

        return $frame;
    }

    /** @param array<string, int> $registers */
    public function returnFromException(array &$registers): int
    {
        $this->requireSupervisor($registers);
        $frame = $registers['a7'] ?? 0;
        $word = $this->memory->readWord($frame);
        $registers['pc'] = $this->memory->readLong($frame + 2);
        $registers['sr'] = $word >> 8;
        $registers['ccr'] = $word & 0x1F;
        $registers['a7'] = $this->finishFrame($frame);
        if (($registers['sr'] & self::SUPERVISOR) === 0) {
            $registers['ssp'] = $registers['a7'];
            $registers['a7'] = $registers['usp'] ?? 0;
        }

        return $frame;
    }

    public function finishFrame(int $frame): int
    {
        $size = $this->frameSizes[$frame] ?? 6;
        $this->forgetFrame($frame);

        return ($frame + $size) & 0xFFFFFFFF;
    }

    public function forgetFrame(int $frame): void
    {
        unset($this->frameSizes[$frame]);
    }

    /** @param array<string, int> $registers */
    public function requireSupervisor(array $registers): void
    {
        if ((($registers['sr'] ?? 0) & self::SUPERVISOR) === 0) {
            throw new \DomainException('The Exec entry requires supervisor mode');
        }
    }

    /** @param array<string, int> $registers */
    public function enterInterrupt(array &$registers, int $level): void
    {
        $status = $registers['sr'] ?? 0;
        if (($status & self::SUPERVISOR) === 0) {
            $registers['usp'] = $registers['a7'] ?? 0;
            $stack = $registers['ssp'] ?? 0;
            $registers['a7'] = $stack !== 0 ? $stack : GuestInterrupts::STACK_TOP;
        }
        $registers['sr'] = self::SUPERVISOR | $level;
    }

    /** @param array<string, int> $registers */
    private function stackPointer(array $registers, ?int $defaultStack = null): int
    {
        $pointer = $registers['ssp'] ?? 0;
        if ($pointer !== 0) {
            return $pointer;
        }
        if ($defaultStack !== null) {
            return $defaultStack;
        }
        $this->stack ??= $this->memory->reserve(self::STACK_SIZE);

        return $this->stack + self::STACK_SIZE;
    }
}

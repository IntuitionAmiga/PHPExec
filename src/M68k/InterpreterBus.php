<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use ABadCafe\G8PHPhousand\Device\IBusAccessible;

/** @internal */
final class InterpreterBus extends Memory implements IBusAccessible
{
    private const int VERSION_BUCKET_SHIFT = 8;
    private const int VERSION_BUCKET_MASK = 0xFFF;

    private ?GuestInterrupts $interrupts = null;
    // V40 cache flags without a cache register bit on the executing CPU.
    private int $cacheFlags = 0;
    /** @var array<int, int> */
    private array $pageVersions = [];
    private int $interruptWriteVersion = 0;
    /** @var (\Closure(): void)|null */
    private ?\Closure $exitTranslation = null;
    /** @var array<int, int> Guest PCs and their host call offsets in the bridge image. */
    private array $bridgeCalls = [];

    /** @param list<int> $hostCallOffsets Offsets at which the runner invokes PHP before stepping. */
    public function installBridgeCode(string $code, array $hostCallOffsets): int
    {
        $length = strlen($code);
        if ($length === 0 || ($length & 1) !== 0) {
            throw new \ValueError('Guest bridge code must contain whole instruction words');
        }
        foreach ($hostCallOffsets as $offset) {
            if ($offset < 0 || $offset >= $length || ($offset & 1) !== 0) {
                throw new \ValueError('Guest bridge call is outside the instruction words');
            }
        }
        $occupied = [[0, $this->ramSize()], [GuestInterrupts::CUSTOM_BASE, GuestInterrupts::CUSTOM_BASE + 0x200]];
        foreach ($this->romImages() as $base => $bytes) {
            $occupied[] = [$base, $base + strlen($bytes)];
        }
        usort($occupied, static fn(array $left, array $right): int => $right[0] <=> $left[0]);
        // Keep the address of an all-ones sentinel unmapped when the existing map permits it.
        foreach ([0xFFFFFF00, 0x100000000] as $limit) {
            foreach ($occupied as [$start, $end]) {
                $base = ($limit - $length) & ~1;
                if ($base >= $end) {
                    $this->mapBridgeCode($base, $code);
                    foreach ($hostCallOffsets as $offset) {
                        $this->bridgeCalls[$base + $offset] = $offset;
                    }

                    return $base;
                }
                $limit = min($limit, $start);
            }
        }

        throw new \OverflowException('No unmapped 68k address space for guest bridge code');
    }

    public function bridgeCallOffset(int $address): ?int
    {
        return $this->bridgeCalls[$address] ?? null;
    }

    public function isHostCallPc(int $address): bool
    {
        return GuestExec::isStubPc($address) || isset($this->bridgeCalls[$address]);
    }

    /** @return array{int, int} Previous Exec flags and the next CPU CACR value. */
    public function updateCacheControl(int $current, int $requested, int $preserve, int $attention): array
    {
        $instructionState = $current & 3; // Enable I and Freeze I.
        if (($attention & 8) !== 0) { // 68040 caches always use burst mode.
            $enabled = ($instructionState & 1) | ($this->cacheFlags & 0x100);
            $previous = $enabled | ($enabled << 4);
            $next = ($previous & $preserve) | $requested;
            $this->cacheFlags = $next & 0x100;

            return [$previous, ($next & 1) | 8];
        }

        $additional = ($attention & 4) !== 0 ? 0x3310 : 0; // 68030 cache controls.
        $previous = $instructionState | ($this->cacheFlags & $additional);
        $next = ($previous & $preserve) | $requested;
        $this->cacheFlags = $next & $additional;

        return [$previous, $next & 0xF];
    }

    /** @param (\Closure(): void)|null $exit */
    public function setTranslationExit(?\Closure $exit): void
    {
        $this->exitTranslation = $exit;
    }

    public function connectInterrupts(GuestInterrupts $interrupts): void
    {
        $this->interrupts = $interrupts;
    }

    public function disconnectInterrupts(): void
    {
        $this->interrupts = null;
    }

    public function interruptPending(int $status): bool
    {
        return $this->interrupts?->pendingInterrupt($status) !== null;
    }

    public function peekInstructionWord(int $address): ?int
    {
        if ($this->isHostCallPc($address)
            || ($address >= GuestInterrupts::CUSTOM_BASE && $address < GuestInterrupts::CUSTOM_BASE + 0x200)
        ) {
            return null;
        }
        try {
            return parent::readWord($address);
        } catch (BusFault) {
            return null;
        }
    }

    public function getInstructionVersion(int $address): int
    {
        $bucket = ($address >> self::VERSION_BUCKET_SHIFT) & self::VERSION_BUCKET_MASK;

        return ($this->pageVersions[$bucket] ?? 0) + $this->interruptWriteVersion;
    }

    public function write(int $address, string $bytes): void
    {
        $length = strlen($bytes);
        if ($this->isRamRange($address, $length) && parent::read($address, $length) === $bytes) {
            return;
        }
        parent::write($address, $bytes);
        $this->markCodePagesWritten($address, $length);
    }

    private function markCodePagesWritten(int $address, int $length): void
    {
        $lastPage = ($address + $length - 1) >> self::VERSION_BUCKET_SHIFT;
        for ($page = $address >> self::VERSION_BUCKET_SHIFT; $page <= $lastPage; ++$page) {
            $bucket = $page & self::VERSION_BUCKET_MASK;
            $this->pageVersions[$bucket] = ($this->pageVersions[$bucket] ?? 0) + 1;
        }
    }

    public function readWord(int $address): int
    {
        return $this->interrupts?->readRegister($address) ?? parent::readWord($address);
    }

    public function readByte(int $address): int
    {
        $word = $this->interrupts?->readRegister($address & ~1);
        if ($word === null) {
            return parent::readByte($address);
        }

        return ($word >> (($address & 1) === 0 ? 8 : 0)) & 0xFF;
    }

    public function readLong(int $address): int
    {
        $high = $this->interrupts?->readRegister($address);
        $low = $this->interrupts?->readRegister($address + 2);

        return $high === null || $low === null ? parent::readLong($address) : $high << 16 | $low;
    }

    /**
     * @param int $address
     * @param int $value Truncated to a word, as for guest RAM writes.
     */
    public function writeWord(int $address, int $value): void
    {
        if ($this->interrupts?->writeRegister($address, $value) !== true) {
            parent::writeWord($address, $value);
        } else {
            $this->interruptRegisterWritten();
        }
    }

    /**
     * @param int $address
     * @param int $value Truncated to a byte, as for guest RAM writes.
     */
    public function writeByte(int $address, int $value): void
    {
        $word = ($value & 0xFF) << (($address & 1) === 0 ? 8 : 0);
        if ($this->interrupts?->writeRegister($address & ~1, $word) !== true) {
            if ($this->isRamRange($address, 1) && parent::readByte($address) === ($value & 0xFF)) {
                return;
            }
            parent::writeByte($address, $value);
            $this->markCodePagesWritten($address, 1);
        } else {
            $this->interruptRegisterWritten();
        }
    }

    /**
     * @param int $address
     * @param int $value Truncated to a longword, as for guest RAM writes.
     */
    public function writeLong(int $address, int $value): void
    {
        if ($address === GuestInterrupts::CUSTOM_BASE + 0x9A && $this->interrupts !== null) {
            $this->writeWord($address, $value >> 16);
            $this->writeWord($address + 2, $value);
        } else {
            parent::writeLong($address, $value);
        }
    }

    private function interruptRegisterWritten(): void
    {
        // Return to the runner to deliver any newly pending interrupt.
        ++$this->interruptWriteVersion;
        ($this->exitTranslation)?->__invoke();
    }

    public function getName(): string
    {
        return 'PHPExec guest RAM';
    }

    public function softReset(): self
    {
        throw new \LogicException('A 68k task cannot reset PHPExec');
    }

    public function hardReset(): self
    {
        throw new \LogicException('A 68k task cannot reset PHPExec');
    }
}

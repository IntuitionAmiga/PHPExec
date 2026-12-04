<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use PHPExec\Interrupts;

/**
 * @internal Guest interrupt state shared by all tasks on one machine.
 * @phpstan-import-type SoftInterruptOrder from Interrupts
 */
final class GuestInterrupts
{
    public const int CUSTOM_BASE = 0xDFF000;
    public const int GAYLE_ID = 0xDE1000;
    public const int STACK_LOWER = 0x1000;
    public const int STACK_TOP = 0x1400;
    private const int ENABLE_READ = self::CUSTOM_BASE + 0x1C;
    private const int REQUEST_READ = self::CUSTOM_BASE + 0x1E;
    private const int ENABLE_WRITE = self::CUSTOM_BASE + 0x9A;
    private const int REQUEST_WRITE = self::CUSTOM_BASE + 0x9C;
    private const int MASTER = 1 << 14;
    public const int SOFTWARE = 2;
    public const int NMI = 15;
    public const int AUDIO_MASK = 0x0780;
    private const int VECTORS = GuestExec::SYS_BASE + 0x54;
    private const int VECTOR_SIZE = 12;
    private const int CHAINS = 0x1D40;
    private const int CHAIN_SIZE = 20;
    private const int CHAIN_REQUEST_OFFSET = 14;
    private const int FIRST_QUICK = 68;
    private const array CHAIN_SOURCES = [3, 5, 4, 13, self::NMI];
    private const array LEVELS = [
        self::NMI => 7, 13 => 6, 12 => 5, 11 => 5, 8 => 4, 10 => 4, 7 => 4, 9 => 4,
        6 => 3, 5 => 3, 4 => 3, 3 => 2, 0 => 1, 1 => 1, self::SOFTWARE => 1,
    ];
    private const int SOFT_LISTS = GuestExec::SYS_BASE + 0x1B2;
    private const int SOFT_PENDING = 1 << 13;
    private const int NT_SOFTINT = 11;
    public const int INTERRUPT_SIZE = 22;
    private const int QUEUE_SIZE = 16;
    public const int SOFT_LIST_SCAN_END = self::SOFT_LISTS - self::QUEUE_SIZE;
    private const int LAST_BAND = 4;

    private readonly GuestLists $lists;
    /** @var array<int, array{pins: list<int>, sequence: int}> */
    private array $softPending = [];
    /** @var array<int, list<int>> */
    private array $vectorPins = [];
    /** @var array<int, list<int>> */
    private array $serverPins = [];

    private int $enabled = self::MASTER | (1 << self::SOFTWARE);
    private int $requested = 0;
    /** @var array<int, int> */
    private array $quickRequests = [];
    private bool $disabled = false;

    public function __construct(private readonly Memory $memory, private readonly bool $quickInterrupts = false)
    {
        $this->lists = new GuestLists($memory);
        for ($band = 0; $band <= self::LAST_BAND; ++$band) {
            $this->lists->initialise(self::SOFT_LISTS + $band * self::QUEUE_SIZE);
        }
        foreach (self::CHAIN_SOURCES as $index => $source) {
            $chain = self::CHAINS + $index * self::CHAIN_SIZE;
            $this->lists->initialise($chain);
            $this->memory->writeWord($chain + self::CHAIN_REQUEST_OFFSET, $source === self::NMI ? 0 : 1 << $source);
            $this->memory->writeLong($this->vector($source), $chain);
            $this->memory->writeLong($this->vector($source) + 4, GuestExec::INT_SERVER_CHAIN_PC);
        }
        $this->memory->writeLong($this->vector(self::SOFTWARE) + 4, GuestExec::SOFTWARE_INTERRUPT_PC);
        for ($level = 1; $level <= 7; ++$level) {
            $this->memory->writeLong((24 + $level) * 4, $level === 7 ? GuestExec::NMI_DEFAULT_PC : GuestExec::AUTOVECTOR_PC);
        }
        for ($vector = self::FIRST_QUICK; $vector <= 255; ++$vector) {
            $this->memory->writeLong($vector * 4, GuestExec::BAD_QUICK_INTERRUPT_PC);
        }
    }

    public function maskForExec(): void
    {
        $this->disabled = true;
    }

    /** @return int<0, 65535>|null */
    public function readRegister(int $address): ?int
    {
        return match ($address) {
            self::ENABLE_READ => ($this->disabled ? $this->enabled & ~self::MASTER : $this->enabled) & 0x7FFF,
            self::REQUEST_READ => $this->requested & 0x7FFF,
            default => null,
        };
    }

    public function writeRegister(int $address, int $value): bool
    {
        if ($address === self::ENABLE_WRITE) {
            if (($value & self::MASTER) !== 0) {
                $this->disabled = false;
            }
            $this->enabled = $this->applyRegisterWrite($this->enabled, $value);
        } elseif ($address === self::REQUEST_WRITE) {
            $this->requested = $this->applyRegisterWrite($this->requested, $value);
        } else {
            return false;
        }

        return true;
    }

    public function masterEnabled(): bool
    {
        return !$this->disabled && ($this->enabled & self::MASTER) !== 0;
    }

    public function setMasterEnabled(bool $enabled): bool
    {
        $previous = $this->masterEnabled();
        $this->disabled = false;
        $this->enabled = $enabled ? $this->enabled | self::MASTER : $this->enabled & ~self::MASTER;

        return $previous;
    }

    /** @return \Closure(): void Restores the master state if the switch is cancelled. */
    public function preserveMasterState(): \Closure
    {
        $master = ($this->enabled & self::MASTER) !== 0;
        $disabled = $this->disabled;
        return function () use ($master, $disabled): void {
            $this->setMasterEnabled($master);
            $this->disabled = $disabled;
        };
    }

    private function applyRegisterWrite(int $old, int $value): int
    {
        $bits = $value & 0x7FFF;

        return ($value & 0x8000) !== 0 ? $old | $bits : $old & ~$bits;
    }

    public function request(int $source): void
    {
        if (!isset(self::LEVELS[$source])) {
            throw new \ValueError('68k interrupt source must be in 0..13 or 15');
        }
        $this->requested |= 1 << $source;
    }

    public function requestQuick(int $vector, int $level): void
    {
        if (!$this->quickInterrupts || $vector < self::FIRST_QUICK || $vector > 255 || $level < 1 || $level > 7) {
            throw new \ValueError('68k quick interrupt needs an enabled profile, a vector in 68..255 and a level in 1..7');
        }
        $this->quickRequests[$vector] = $level;
    }

    public function supportsQuickVectors(): bool
    {
        return $this->quickInterrupts;
    }

    /** @param list<int> $image */
    public function pinQuickVectorEntry(int $entry, array $image): void
    {
        $block = $this->memory->blockContaining($entry, 1);
        if ($block !== null) {
            $image[] = $block;
        }
        foreach (array_unique($image) as $block) {
            $this->memory->pin($block);
        }
    }

    public function activeBits(): int
    {
        return $this->requested & $this->enabled & 0x3FFF;
    }

    public static function audioSource(int $active): ?int
    {
        return self::sourceAtLevel($active, 4);
    }

    public function autovectorSource(int $latchedSource): ?int
    {
        if ($latchedSource === self::NMI) {
            return self::NMI;
        }
        if ($this->disabled || ($this->enabled & self::MASTER) === 0) {
            return null;
        }

        return self::sourceAtLevel($this->activeBits(), self::LEVELS[$latchedSource] ?? 0);
    }

    private static function sourceAtLevel(int $active, int $level): ?int
    {
        foreach (self::LEVELS as $source => $priority) {
            if ($priority === $level && ($active & (1 << $source)) !== 0) {
                return $source;
            }
        }

        return null;
    }

    public function softwareInterruptsEnabled(int $status): bool
    {
        $required = self::MASTER | (1 << self::SOFTWARE);

        return ($status & 7) === 0 && !$this->disabled && ($this->enabled & $required) === $required;
    }

    /** @return array{source: int, level: int}|null */
    public function pendingInterrupt(int $status, bool $idle = false): ?array
    {
        $mask = $status & 7;
        $source = $this->pendingSource($mask, $idle);
        $best = $source === null ? $mask : (self::LEVELS[$source] ?? $mask);
        foreach ($this->quickRequests as $vector => $level) {
            if ($level > $best && ($idle || !$this->disabled || $level === 7)) {
                $source = $vector;
                $best = $level;
            }
        }

        return $source === null ? null : ['source' => $source, 'level' => $best];
    }

    private function pendingSource(int $mask, bool $idle): ?int
    {
        if ($mask < 7 && ($this->requested & (1 << self::NMI)) !== 0) {
            return self::NMI;
        }
        if ((!$idle && $this->disabled) || ($this->enabled & self::MASTER) === 0) {
            return null;
        }
        $active = $this->activeBits();
        if ($active === 0) {
            return null;
        }
        foreach (self::LEVELS as $source => $level) {
            if ($level > $mask && ($active & (1 << $source)) !== 0) {
                return $source;
            }
        }

        return null;
    }

    public static function cpuVector(int $source, int $level): int
    {
        return $source >= self::FIRST_QUICK ? $source : 24 + $level;
    }

    public function cpuHandler(int $source, int $vectorAddress): ?int
    {
        if ($source >= self::FIRST_QUICK) {
            unset($this->quickRequests[$source]);

            return $this->memory->readLong($vectorAddress);
        }
        $code = $this->memory->readLong($vectorAddress);
        if ($code === GuestExec::AUTOVECTOR_PC || ($source === self::NMI && $code === GuestExec::NMI_DEFAULT_PC) || $code === 0) {
            return null;
        }
        if ($source === self::NMI) {
            $this->requested &= ~(1 << $source);
        }

        return $code;
    }

    /**
     * exec.library SetIntVector().
     *
     * @param list<int> $image
     */
    public function publishVector(int $vector, array $image): void
    {
        if (!$this->memory->isRamRange($vector, self::VECTOR_SIZE)) {
            return;
        }
        $pins = [];
        $node = $this->memory->readLong($vector + 8);
        if ($node !== 0) {
            $pins = $this->retainPointers(
                [$node, $this->memory->readLong($vector), $this->memory->readLong($vector + 4)],
                $image,
            );
        }
        $this->releasePins($this->vectorPins[$vector] ?? []);
        $this->vectorPins[$vector] = $pins;
    }

    /** @param list<int> $image exec.library AddIntServer(). */
    public function publishServer(int $node, array $image): void
    {
        $pins = $this->retainInterruptBacking($node, $image);
        $this->releasePins($this->serverPins[$node] ?? []);
        $this->serverPins[$node] = $pins;
    }

    /** exec.library RemIntServer(). */
    public function unpublishServer(int $node): void
    {
        $this->releasePins($this->serverPins[$node] ?? []);
        unset($this->serverPins[$node]);
    }

    /** @return array{entry: int, data: int, pins: list<int>} */
    public function serverHandler(int $node): array
    {
        $pins = $this->serverPins[$node] ?? [];

        return $this->pinForCall($this->memory->readLong($node + 18), $this->memory->readLong($node + 14), $pins);
    }

    public function acknowledgeServerChain(int $chain): int
    {
        $request = $this->memory->readWord($chain + self::CHAIN_REQUEST_OFFSET);
        $this->writeRegister(self::REQUEST_WRITE, $request);

        return $request;
    }

    /** @return array{entry: int, data: int, pins: list<int>}|null */
    public function vectorHandler(int $source): ?array
    {
        $vector = $this->vector($source);
        $entry = $this->memory->readLong($vector + 4);
        $data = $this->memory->readLong($vector);
        if ($source === self::NMI) {
            // NMI is a CPU edge. Clear it as it is accepted, ahead of any new edge.
            $this->requested &= ~(1 << $source);
        }
        if ($entry === 0 || $entry === 0xFFFFFFFF) {
            // A request can still be latched while a device is being disconnected.
            $this->requested &= ~(1 << $source);

            return null;
        }

        return $this->pinForCall($entry, $data, $this->vectorPins[$vector] ?? []);
    }

    /**
     * @param list<int> $pins
     * @return array{entry: int, data: int, pins: list<int>}
     */
    private function pinForCall(int $entry, int $data, array $pins): array
    {
        foreach ($pins as $block) {
            $this->memory->pin($block);
        }

        return ['entry' => $entry, 'data' => $data, 'pins' => $pins];
    }

    private function vector(int $source): int
    {
        if ($source < 0 || $source > 15) {
            throw new \ValueError('68k interrupt vector number must be in 0..15');
        }

        return self::VECTORS + $source * self::VECTOR_SIZE;
    }

    /**
     * exec.library Cause().
     *
     * @param list<int> $image
     */
    public function cause(int $node, array $image, int $sequence): void
    {
        if ($this->memory->readByte($node + 8) === self::NT_SOFTINT) {
            return;
        }
        $priority = $this->memory->readByte($node + 9);
        $priority = $priority < 128 ? $priority : $priority - 256;
        if ($priority < -32 || $priority > 47) {
            throw new \RangeException('68k soft interrupt priority is outside -32..47');
        }
        if ($this->memory->blockContaining($node, self::INTERRUPT_SIZE) === null) {
            throw new \DomainException('68k Interrupt record lies outside allocated storage');
        }
        $pins = $this->retainInterruptBacking($node, $image);
        $band = intdiv($priority + 32, 16);
        $list = self::SOFT_LISTS + $band * self::QUEUE_SIZE;
        try {
            $this->lists->addTail($list, $node);
        } catch (\Throwable $error) {
            $this->releasePins($pins);
            throw $error;
        }
        $this->memory->writeByte($node + 8, self::NT_SOFTINT);
        $this->softPending[$node] = ['pins' => $pins, 'sequence' => $sequence];
        $this->requestSoftwareInterrupt();
    }

    /** @param list<int> $image */
    public function publishSoftwareInterrupt(int $tail, int $node, array $image, int $sequence): void
    {
        $offset = $tail - self::SOFT_LISTS - 4;
        if ($offset < 0 || $offset > self::LAST_BAND * self::QUEUE_SIZE || $offset % self::QUEUE_SIZE !== 0) {
            return;
        }
        $pins = $this->retainInterruptBacking($node, $image);
        $this->releasePins($this->softPending[$node]['pins'] ?? []);
        $this->softPending[$node] = ['pins' => $pins, 'sequence' => $sequence];
    }

    private function requestSoftwareInterrupt(): void
    {
        $this->memory->writeWord(GuestExec::SYS_FLAGS, $this->memory->readWord(GuestExec::SYS_FLAGS) | self::SOFT_PENDING);
        $this->request(self::SOFTWARE);
    }

    /** @return SoftInterruptOrder|null */
    public function pendingSoftwareOrder(): ?array
    {
        for ($band = self::LAST_BAND; $band >= 0; --$band) {
            $list = self::SOFT_LISTS + $band * self::QUEUE_SIZE;
            $head = $this->memory->readLong($list);
            if ($head !== $list + 4) {
                return ['band' => $band, 'sequence' => $this->softPending[$head]['sequence'] ?? 0];
            }
        }

        return null;
    }

    public function beginSoftInterrupts(): bool
    {
        $this->requested &= ~(1 << self::SOFTWARE);
        $flags = $this->memory->readWord(GuestExec::SYS_FLAGS);
        $this->memory->writeWord(GuestExec::SYS_FLAGS, $flags & ~self::SOFT_PENDING);
        if (($flags & self::SOFT_PENDING) === 0) {
            return false;
        }
        $this->enabled &= ~(1 << self::SOFTWARE);

        return true;
    }

    public function finishSoftInterrupts(): void
    {
        $this->enabled |= 1 << self::SOFTWARE;
    }

    public function abortSoftInterrupts(): void
    {
        $this->finishSoftInterrupts();
        if ($this->pendingSoftwareOrder() !== null) {
            $this->requestSoftwareInterrupt();
        }
    }

    /** @return array{entry: int, data: int, pins: list<int>, list: int, band: int}|null */
    public function takeSoftInterrupt(): ?array
    {
        $this->requested &= ~(1 << self::SOFTWARE);
        for ($band = self::LAST_BAND; $band >= 0; --$band) {
            $list = self::SOFT_LISTS + $band * self::QUEUE_SIZE;
            $node = $this->lists->removeHead($list);
            if ($node === 0) {
                continue;
            }
            $pins = $this->softPending[$node]['pins'] ?? [];
            unset($this->softPending[$node]);
            $this->memory->writeByte($node + 8, 2); // NT_INTERRUPT
            return [
                'entry' => $this->memory->readLong($node + 18),
                'data' => $this->memory->readLong($node + 14),
                'pins' => $pins,
                'list' => $list,
                'band' => $band,
            ];
        }

        return null;
    }

    /**
     * @param list<int> $image
     * @return list<int>
     */
    private function retainInterruptBacking(int $node, array $image): array
    {
        $pointers = [$node];
        if ($this->memory->isRamRange($node + 14, 8)) {
            $pointers[] = $this->memory->readLong($node + 14);
            $pointers[] = $this->memory->readLong($node + 18);
        }

        return $this->retainPointers($pointers, $image);
    }

    /**
     * @param list<int> $pointers
     * @param list<int> $pins
     * @return list<int>
     */
    private function retainPointers(array $pointers, array $pins): array
    {
        foreach ($pointers as $pointer) {
            $block = $this->memory->blockContaining($pointer, 1);
            if ($block !== null) {
                $pins[] = $block;
            }
        }
        $pins = array_values(array_unique($pins));
        foreach ($pins as $block) {
            $this->memory->pin($block);
        }

        return $pins;
    }

    /** @param list<int> $pins */
    private function releasePins(array $pins): void
    {
        foreach ($pins as $block) {
            $this->memory->unpin($block);
        }
    }
}

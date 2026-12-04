<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Big-endian guest RAM. The first 8 KiB are reserved for the ABI. */
class Memory
{
    public const int ATTRIBUTES = 0x5; // MEMF_PUBLIC | MEMF_FAST

    private const int FIRST_BLOCK = 0x2000;
    private const int SYSTEM_HEADER = 0x1D00;

    private string $bytes;
    /** @var array<int, string> */
    private readonly array $romImages;
    /** @var array<int, string> */
    private array $readOnlyImages;
    private ?int $bridgeCodeBase = null;
    private int $bridgeCodeLength = 0;

    /** @var array<int, int> Address to requested byte count. */
    private array $blocks = [];

    /** @var array<int, int> */
    private array $pins = [];

    /** @var array<int, true> */
    private array $releasedWhilePinned = [];

    /** @var array<int, array{end: int, retire: \Closure(): void}> */
    private array $storageObservers = [];

    /** @var array<int, array{lower: int, upper: int, attributes: int, priority: int}> */
    private array $regions;

    /** @var array<int, array<int, true>> Joins between adjacent guest free chunks. */
    private array $freeBoundaries = [];

    private ?int $memoryList = null;

    /** @param array<int, string> $romImages Read-only images keyed by guest address. */
    public function __construct(private readonly int $size = 2 * 1024 * 1024, array $romImages = [])
    {
        if ($size <= self::FIRST_BLOCK || $size > 0x100000000) {
            throw new \ValueError('68k RAM size must be greater than 8 KiB and fit in the 32-bit address space');
        }
        ksort($romImages, SORT_NUMERIC);
        $previousBase = null;
        $end = $size;
        $mapped = [];
        foreach ($romImages as $base => $bytes) {
            $length = strlen($bytes);
            if ($base < $end || $length === 0 || $base > 0x100000000 - $length) {
                throw new \ValueError('68k ROM images must fit in the address space outside RAM and must be disjoint');
            }
            if ($previousBase !== null && $base === $end && isset($mapped[$previousBase])) {
                $mapped[$previousBase] .= $bytes;
            } else {
                $mapped[$base] = $bytes;
                $previousBase = $base;
            }
            $end = $base + $length;
        }
        $this->romImages = $mapped;
        $this->readOnlyImages = $mapped;
        $this->bytes = str_repeat("\0", $size);
        $this->regions = [self::SYSTEM_HEADER => [
            'lower' => self::FIRST_BLOCK,
            'upper' => $size & ~7,
            'attributes' => self::ATTRIBUTES,
            'priority' => 0,
        ]];
    }

    /** Returns zero on exhaustion, like exec.library AllocMem(). */
    public function allocate(int $length, bool $clear = true, bool $reverse = false): int
    {
        return $this->allocateFlags($length, ($clear ? 0x10000 : 0) | ($reverse ? 0x40000 : 0));
    }

    /** Allocate using the memory requirements and options from an Exec call. */
    public function allocateFlags(int $length, int $flags): int
    {
        $attributes = $flags & 0xFFFF;
        foreach ($this->regions as $header => $region) {
            if (($region['attributes'] & $attributes) === $attributes) {
                $address = $this->allocateFrom($header, $length, ($flags & 0x10000) !== 0, ($flags & 0x40000) !== 0);
                if ($address !== 0) {
                    return $address;
                }
            }
        }

        return 0;
    }

    public function allocateFrom(int $header, int $length, bool $clear = false, bool $reverse = false): int
    {
        $this->preserveFreeBoundaries($header);
        $address = $this->findFreeAddress($header, $length, $reverse);

        return $address === null ? 0 : $this->claim($address, $length, $clear);
    }

    private function findFreeAddress(int $header, int $length, bool $reverse): ?int
    {
        if ($length <= 0 || $length > $this->capacity()) {
            return null;
        }
        $candidate = null;
        $span = ($length + 7) & ~7;
        foreach ($this->freeRanges($header) as [$start, $end]) {
            if ($span <= $end - $start) {
                $candidate = $reverse ? $end - $span : $start;
                if (!$reverse) {
                    break;
                }
            }
        }

        return $candidate;
    }

    public function allocateAt(int $address, int $length, bool $publishHeader = true): int
    {
        if ($length <= 0 || $length > $this->capacity()) {
            return 0;
        }
        $base = $address & ~7;
        $length += $address - $base;
        $header = $this->regionAt($base);
        if ($header === null) {
            return 0;
        }
        $this->preserveFreeBoundaries($header);
        foreach ($this->freeRanges($header) as [$start, $end]) {
            if ($base >= $start && (($length + 7) & ~7) <= $end - $base) {
                return $this->claim($base, $length, clear: false, publishHeader: $publishHeader);
            }
        }

        return 0;
    }

    public function splitFreeRange(int $header, int $address, bool $publishHeader = true): bool
    {
        $this->preserveFreeBoundaries($header);
        foreach ($this->freeRanges($header) as [$start, $end]) {
            if ($address < $start || $address > $end) {
                continue;
            }
            if ($address > $start && $address < $end) {
                $this->freeBoundaries[$header][$address] = true;
                if ($publishHeader) {
                    $this->refreshHeader($header);
                }
            }

            return true;
        }

        return false;
    }

    private function claim(int $address, int $length, bool $clear, bool $publishHeader = true): int
    {
        $this->blocks[$address] = $length;
        ksort($this->blocks, SORT_NUMERIC);
        if ($this->freeBoundaries !== []) {
            $this->discardFreeBoundaries($address, ($address + $length + 7) & ~7);
        }
        if ($publishHeader) {
            $this->refreshHeaderAt($address);
        }
        if ($clear) {
            $this->write($address, str_repeat("\0", ($length + 7) & ~7));
        }

        return $address;
    }

    private function discardFreeBoundaries(int $address, int $end): void
    {
        $header = $this->regionAt($address);
        if ($header === null || !isset($this->freeBoundaries[$header])) {
            return;
        }
        $boundaries = $this->freeBoundaries[$header];
        foreach (array_keys($boundaries) as $boundary) {
            if ($boundary >= $address && $boundary <= $end) {
                unset($boundaries[$boundary]);
            }
        }
        if ($boundaries === []) {
            unset($this->freeBoundaries[$header]);
        } else {
            $this->freeBoundaries[$header] = $boundaries;
        }
    }

    public function capacity(): int
    {
        return ($this->size & ~7) - self::FIRST_BLOCK;
    }

    public function available(bool $largest, int $attributes = 0): int
    {
        $bytes = 0;
        foreach ($this->regions as $header => $region) {
            if (($region['attributes'] & $attributes) === $attributes) {
                foreach ($this->freeRanges($header) as [$start, $end]) {
                    $length = $end - $start;
                    $bytes = $largest ? max($bytes, $length) : $bytes + $length;
                }
            }
        }

        return $bytes;
    }

    public function isDonatedAddressInSystemHeader(int $header, int $address): bool
    {
        return $header === self::SYSTEM_HEADER && $this->donatedRegionAt($address) !== null;
    }

    public function hasDefaultSystemBounds(): bool
    {
        $region = $this->regions[self::SYSTEM_HEADER] ?? throw new \LogicException('System MemHeader is missing');

        return $this->readLong(self::SYSTEM_HEADER + GuestMemoryHeader::LOWER) === $region['lower']
            && $this->readLong(self::SYSTEM_HEADER + GuestMemoryHeader::UPPER) === $region['upper'];
    }

    public function total(int $attributes): int
    {
        $total = 0;
        foreach ($this->regions as $header => $region) {
            if (($region['attributes'] & $attributes) === $attributes) {
                $total += $region['upper'] - $region['lower'] + GuestMemoryHeader::SIZE - $this->donatedBytesFrom($header);
            }
        }

        return $total;
    }

    public function donatedBytesFrom(int $header): int
    {
        $bytes = 0;
        if ($header === self::SYSTEM_HEADER) {
            foreach ($this->regions as $donation => $custom) {
                if ($donation !== self::SYSTEM_HEADER) {
                    $bytes += $custom['upper'] - $donation;
                }
            }
        }

        return $bytes;
    }

    public function installMemList(int $list): void
    {
        $this->memoryList = $list;
        $lists = new GuestLists($this);
        $lists->initialise($list);
        $this->writeByte($list + 12, 10); // NT_MEMORY
        $this->writeRegionNode(self::SYSTEM_HEADER, 0);
    }

    /** Check whether the available range or donated allocation can become a memory region. */
    public function validateRegion(int $base, int $length, bool $donated): void
    {
        $this->check($base, $length);
        $lower = ($base + GuestMemoryHeader::SIZE + 7) & ~7;
        $upper = ($base + $length) & ~7;
        if ($base < self::FIRST_BLOCK || $lower + 8 > $upper || $this->memoryList === null || isset($this->pins[$base])) {
            throw new \DomainException('Invalid 68k memory region');
        }
        $end = $base + $length;
        foreach ($this->regions as $header => $region) {
            if ($header !== self::SYSTEM_HEADER && $header < $end && $region['upper'] > $base) {
                throw new \DomainException('68k memory regions overlap');
            }
        }
        foreach ($this->blocks as $address => $size) {
            if ($donated && $address === $base && $size === $length) {
                continue;
            }
            if ($address < $end && (($address + $size + 7) & ~7) > $base) {
                throw new \DomainException('New memory region overlaps live storage');
            }
        }
    }

    /** Adopt the memory header and chunk prepared by AddMemList(). */
    public function registerPreparedRegion(int $base, int $length, bool $donated): void
    {
        $this->validateRegion($base, $length, $donated);
        $lower = $this->readLong($base + GuestMemoryHeader::LOWER);
        $upper = $this->readLong($base + GuestMemoryHeader::UPPER);
        if ($lower !== (($base + GuestMemoryHeader::SIZE + 7) & ~7) || $upper !== (($base + $length) & ~7)) {
            throw new \DomainException('Invalid 68k memory region bounds');
        }
        $this->preserveFreeBoundaries(self::SYSTEM_HEADER);
        $this->discardFreeBoundaries($base & ~7, $upper);
        if ($donated) {
            unset($this->blocks[$base]);
        }
        $name = $this->readLong($base + 10);
        $nameBlock = $this->blockContaining($name, 1);
        if ($nameBlock !== null) {
            $this->pin($nameBlock);
        }
        $attributes = $this->readWord($base + GuestMemoryHeader::ATTRIBUTES);
        $priority = $this->readByte($base + 9);
        $this->regions[$base] = [
            'lower' => $lower,
            'upper' => $upper,
            'attributes' => $attributes,
            'priority' => $priority < 128 ? $priority : $priority - 256,
        ];
        uasort($this->regions, static fn(array $left, array $right): int => $right['priority'] <=> $left['priority']);
        $this->refreshHeader(self::SYSTEM_HEADER);
    }

    public function isSystemHeader(int $header): bool
    {
        return isset($this->regions[$header]);
    }

    public function regionAt(int $address): ?int
    {
        $donated = $this->donatedRegionAt($address);
        if ($donated !== null) {
            return $address >= $donated['lower'] ? $donated['header'] : null;
        }

        return $address >= self::FIRST_BLOCK && $address < ($this->size & ~7) ? self::SYSTEM_HEADER : null;
    }

    /** @return array{header: int, lower: int}|null */
    private function donatedRegionAt(int $address): ?array
    {
        foreach ($this->regions as $header => $region) {
            if ($header !== self::SYSTEM_HEADER && $address >= ($header & ~7) && $address < $region['upper']) {
                return ['header' => $header, 'lower' => $region['lower']];
            }
        }

        return null;
    }

    /** @return \Generator<int, array{int, int}> */
    private function freeRanges(int $header, bool $includeBoundaries = true): \Generator
    {
        $region = $this->regions[$header] ?? throw new \DomainException('Unknown system memory region');
        $start = $region['lower'];
        $end = $region['upper'];
        $occupied = $this->blocks;
        $boundaries = $includeBoundaries ? ($this->freeBoundaries[$header] ?? []) : [];
        foreach (array_keys($boundaries) as $boundary) {
            $occupied[$boundary] ??= 0;
        }
        $includesDonations = $header === self::SYSTEM_HEADER && count($this->regions) > 1;
        if ($includesDonations) {
            foreach ($this->regions as $donation => $custom) {
                if ($donation !== self::SYSTEM_HEADER) {
                    $base = $donation & ~7;
                    $occupied[$base] = $custom['upper'] - $base;
                }
            }
        }
        if ($includesDonations || $boundaries !== []) {
            ksort($occupied, SORT_NUMERIC);
        }
        foreach ($occupied as $address => $length) {
            if ($address >= $end) {
                break;
            }
            if ($address > $start) {
                yield [$start, $address];
            }
            $start = max($start, ($address + $length + 7) & ~7);
        }
        if ($start < $end) {
            yield [$start, $end];
        }
    }

    /**
     * Accept guest chunk boundaries when the ordered chain describes the same
     * free storage as the host. A damaged or partially updated chain can never
     * expose an occupied block to the allocator.
     */
    private function preserveFreeBoundaries(int $header): void
    {
        if ($this->memoryList === null || !isset($this->regions[$header])) {
            return;
        }
        $chunk = $this->readLong($header + GuestMemoryHeader::FIRST_CHUNK);
        $boundaries = [];
        foreach ($this->freeRanges($header, includeBoundaries: false) as [$start, $end]) {
            while ($start < $end) {
                if ($chunk !== $start) {
                    return;
                }
                $length = $this->readLong($chunk + 4);
                if ($length < 8 || ($length & 7) !== 0 || $length > $end - $chunk) {
                    return;
                }
                $start += $length;
                if ($start < $end) {
                    $boundaries[$start] = true;
                }
                $chunk = $this->readLong($chunk);
            }
        }
        if ($chunk !== 0) {
            return;
        }
        if ($boundaries === []) {
            unset($this->freeBoundaries[$header]);
        } else {
            $this->freeBoundaries[$header] = $boundaries;
        }
    }

    private function preserveFreeBoundariesAt(int $address): void
    {
        $header = $this->regionAt($address);
        if ($header !== null) {
            $this->preserveFreeBoundaries($header);
        }
    }

    private function writeRegionNode(int $header, int $name): void
    {
        $list = $this->memoryList ?? throw new \LogicException('Guest MemList is missing');
        $region = $this->regions[$header] ?? throw new \LogicException('Guest MemHeader is missing');
        $this->writeByte($header + 8, 10); // NT_MEMORY
        $this->writeByte($header + 9, $region['priority']);
        $this->writeLong($header + 10, $name);
        $this->writeWord($header + GuestMemoryHeader::ATTRIBUTES, $region['attributes']);
        $this->writeLong($header + GuestMemoryHeader::LOWER, $region['lower']);
        $this->writeLong($header + GuestMemoryHeader::UPPER, $region['upper']);
        $this->refreshHeader($header);
        new GuestLists($this)->enqueue($list, $header);
    }

    private function refreshHeaderAt(int $address): void
    {
        if ($this->memoryList !== null) {
            $header = $this->regionAt($address) ?? throw new \LogicException('Allocated memory has no MemHeader');
            $this->refreshHeader($header);
        }
    }

    private function refreshHeader(int $header): void
    {
        $chunks = [];
        foreach ($this->freeRanges($header) as [$start, $end]) {
            $chunks[$start] = $end - $start;
        }
        new GuestMemoryHeader($this)->writeChunks($header, $chunks);
    }

    public function reserve(int $length): int
    {
        $address = $this->allocate($length);

        return $address !== 0 ? $address : throw new \OverflowException('68k guest RAM is full');
    }

    /** @param (\Closure(\Closure(): void): void)|null $deferObserver Collects observers when the guest publishes the header. */
    public function release(int $address, ?\Closure $deferObserver = null): void
    {
        if (isset($this->pins[$address])) {
            $this->releasedWhilePinned[$address] = true;

            return;
        }
        $this->reclaimBlock($address, $deferObserver);
    }

    /**
     * Observe the physical release of a record, including release deferred by a pin.
     * @param \Closure(): void $retire
     * @return \Closure(): void Cancels this observation.
     */
    public function observeRelease(int $address, int $length, \Closure $retire): \Closure
    {
        if ($this->blockContaining($address, $length) === null || isset($this->storageObservers[$address])) {
            throw new \LogicException('Cannot observe an unallocated or already observed guest record');
        }
        $this->storageObservers[$address] = ['end' => $address + $length, 'retire' => $retire];

        return function () use ($address, $retire): void {
            if (($this->storageObservers[$address]['retire'] ?? null) === $retire) {
                unset($this->storageObservers[$address]);
            }
        };
    }

    /** @param (\Closure(\Closure(): void): void)|null $deferObserver */
    private function reclaimBlock(int $address, ?\Closure $deferObserver = null): void
    {
        $length = $this->blocks[$address] ?? null;
        if ($length !== null) {
            if ($deferObserver === null) {
                $this->preserveFreeBoundariesAt($address);
            }
            unset($this->blocks[$address]);
            $this->finishRelease($address, $address + $length, $address, $deferObserver);
        }
    }

    /** @param (\Closure(\Closure(): void): void)|null $deferObserver */
    private function finishRelease(int $start, int $end, int $refreshAt, ?\Closure $deferObserver): void
    {
        try {
            foreach ($this->storageObservers as $address => $record) {
                if ($address < $end && $record['end'] > $start) {
                    unset($this->storageObservers[$address]);
                    if ($deferObserver === null) {
                        ($record['retire'])();
                    } else {
                        $deferObserver($record['retire']);
                    }
                }
            }
        } finally {
            if ($deferObserver === null) {
                $this->refreshHeaderAt($refreshAt);
            }
        }
    }

    /** @phpstan-impure */
    public function isPinned(int $address): bool
    {
        return isset($this->pins[$address]);
    }

    public function releasedWhilePinned(int $address): bool
    {
        return isset($this->releasedWhilePinned[$address]);
    }

    /**
     * @param \Closure(array<int, int>): void $retain Updates ownership of the remaining blocks before release observers run.
     * @param (\Closure(\Closure(): void): void)|null $deferObserver Collects observers when the guest publishes the header.
     */
    public function releasePart(int $block, int $address, int $end, \Closure $retain, ?\Closure $deferObserver = null): void
    {
        $length = $this->blocks[$block] ?? throw new \LogicException('Guest block is not allocated');
        if ($this->isPinned($block)) {
            throw new \LogicException('Cannot split pinned 68k storage');
        }
        if ($address < $block || $end > (($block + $length + 7) & ~7) || $address >= $end || (($address | $end) & 7) !== 0) {
            throw new \LogicException('Partial release must be an aligned subrange of the guest block');
        }
        $remaining = [];
        if ($address > $block) {
            $remaining[$block] = $address - $block;
        }
        if ($end < $block + $length) {
            $remaining[$end] = $block + $length - $end;
        }
        if ($deferObserver === null) {
            $this->preserveFreeBoundariesAt($block);
        }
        unset($this->blocks[$block]);
        $this->blocks += $remaining;
        ksort($this->blocks, SORT_NUMERIC);
        try {
            $retain($remaining);
        } finally {
            $this->finishRelease($address, $end, $block, $deferObserver);
        }
    }

    public function pin(int $address): void
    {
        if (!isset($this->blocks[$address])) {
            throw new \LogicException('Cannot pin a guest block after it has been released');
        }
        $this->pins[$address] = ($this->pins[$address] ?? 0) + 1;
    }

    public function unpin(int $address): void
    {
        $count = $this->pins[$address] ?? throw new \LogicException('Guest block is not pinned');
        if ($count > 1) {
            $this->pins[$address] = $count - 1;

            return;
        }
        unset($this->pins[$address]);
        if (isset($this->releasedWhilePinned[$address])) {
            unset($this->releasedWhilePinned[$address]);
            $this->reclaimBlock($address);
        }
    }

    public function blockContaining(int $address, int $length): ?int
    {
        foreach ($this->blocks as $start => $used) {
            if ($address >= $start && $length <= $start + $used - $address) {
                return $start;
            }
        }

        return null;
    }

    public function isRomRange(int $address, int $length): bool
    {
        $region = $this->readOnlyRegion($address, $this->romImages);

        return $region !== null && $length > 0 && $length <= strlen($region['bytes']) - ($address - $region['base']);
    }

    public function ramSize(): int
    {
        return $this->size;
    }

    public function isRamRange(int $address, int $length): bool
    {
        return $address >= 0 && $length >= 0 && $address <= $this->size - $length;
    }

    public function read(int $address, int $length): string
    {
        if ($length > 0 && $address >= 0 && $address > $this->size - $length && $this->readOnlyImages !== []) {
            $fromRam = max(0, $this->size - $address);
            $romAddress = $address + $fromRam;
            $region = $this->readOnlyRegion($romAddress, $this->readOnlyImages);
            if ($region !== null && $length - $fromRam <= strlen($region['bytes']) - ($romAddress - $region['base'])) {
                $prefix = $fromRam === 0 ? '' : substr($this->bytes, $address, $fromRam);

                return $prefix . substr($region['bytes'], $romAddress - $region['base'], $length - $fromRam);
            }
        }
        $this->check($address, $length);

        return substr($this->bytes, $address, $length);
    }

    public function write(int $address, string $bytes): void
    {
        $length = strlen($bytes);
        $this->check($address, $length, writing: true);
        // Write in place so small CPU stores do not copy the whole address space.
        for ($offset = 0; $offset < $length; ++$offset) {
            $this->bytes[$address + $offset] = $bytes[$offset];
        }
    }

    public function readString(int $address): string
    {
        if ($address >= $this->size && ($region = $this->readOnlyRegion($address, $this->readOnlyImages)) !== null) {
            $offset = $address - $region['base'];
            $bytes = $region['bytes'];
        } else {
            $this->check($address, 1);
            $offset = $address;
            $bytes = $this->bytes;
        }
        $end = strpos($bytes, "\0", $offset);
        if ($end === false) {
            throw new \DomainException('Unterminated 68k string');
        }

        return substr($bytes, $offset, $end - $offset);
    }

    /** @return array{bool, int} Whether the strings match and how many bytes were compared. */
    public function compareStrings(int $left, int $right): array
    {
        $length = 0;
        do {
            $byte = $this->readByte($left + $length);
            $matches = $byte === $this->readByte($right + $length);
            ++$length;
        } while ($matches && $byte !== 0);

        return [$matches, $length];
    }

    /** @return int<0, 255> */
    public function readByte(int $address): int
    {
        if ($address >= $this->size && $this->readOnlyImages !== []) {
            return ord($this->read($address, 1));
        }
        $this->check($address, 1);

        return ord($this->bytes[$address]);
    }

    /** @return int<0, 65535> */
    public function readWord(int $address): int
    {
        if ($address > $this->size - 2 && $this->readOnlyImages !== []) {
            $bytes = $this->read($address, 2);

            return ord($bytes[0]) << 8 | ord($bytes[1]);
        }
        $this->check($address, 2);

        return ord($this->bytes[$address]) << 8 | ord($this->bytes[$address + 1]);
    }

    /** @return int<0, 4294967295> */
    public function readLong(int $address): int
    {
        if ($address > $this->size - 4 && $this->readOnlyImages !== []) {
            $bytes = $this->read($address, 4);

            return ord($bytes[0]) << 24 | ord($bytes[1]) << 16 | ord($bytes[2]) << 8 | ord($bytes[3]);
        }
        $this->check($address, 4);

        return ord($this->bytes[$address]) << 24
            | ord($this->bytes[$address + 1]) << 16
            | ord($this->bytes[$address + 2]) << 8
            | ord($this->bytes[$address + 3]);
    }

    public function writeByte(int $address, int $value): void
    {
        $this->check($address, 1, writing: true);
        $this->bytes[$address] = chr($value & 0xFF);
    }

    public function writeWord(int $address, int $value): void
    {
        $this->write($address, pack('n', $value));
    }

    public function writeLong(int $address, int $value): void
    {
        $this->write($address, pack('N', $value));
    }

    /** @return array<int, string> The mapped ROM spans, in address order. */
    public function romImages(): array
    {
        return $this->romImages;
    }

    protected function mapBridgeCode(int $base, string $code): void
    {
        if ($this->bridgeCodeBase !== null) {
            throw new \LogicException('Guest bridge code is already installed');
        }
        $this->bridgeCodeBase = $base;
        $this->bridgeCodeLength = strlen($code);
        $this->readOnlyImages[$base] = $code;
        ksort($this->readOnlyImages, SORT_NUMERIC);
    }

    public function bridgeCodeAddress(int $offset): int
    {
        if ($this->bridgeCodeBase === null || $offset < 0 || $offset >= $this->bridgeCodeLength) {
            throw new \OutOfBoundsException('Offset outside installed guest bridge code');
        }

        return $this->bridgeCodeBase + $offset;
    }

    /**
     * @param array<int, string> $images Images ordered by address.
     * @return array{base: int, bytes: string}|null
     */
    private function readOnlyRegion(int $address, array $images): ?array
    {
        foreach ($images as $base => $bytes) {
            if ($base > $address) {
                break;
            }
            if ($address - $base < strlen($bytes)) {
                return ['base' => $base, 'bytes' => $bytes];
            }
        }

        return null;
    }

    private function check(int $address, int $length, bool $writing = false): void
    {
        if (!$this->isRamRange($address, $length)) {
            throw new BusFault($address, $length, $writing);
        }
    }
}

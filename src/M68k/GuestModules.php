<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/**
 * @internal Guest libraries, devices, resources and resident tags published in ExecBase.
 * @phpstan-type KickState array{memoryHead: int, tagHead: int, sum: int, blocks: array<int, string>, residents: list<int>}
 * @phpstan-type KickLayout array{memoryHead: int, tagHead: int, sum: int, ranges: array<int, int>, residents: list<int>}
 */
final class GuestModules
{
    public const int RESOURCES = GuestExec::SYS_BASE + 0x150;
    public const int DEVICES = GuestExec::SYS_BASE + 0x15E;
    public const int LIBRARIES = GuestExec::SYS_BASE + 0x17A;
    public const int OPEN = 6;
    public const int CLOSE = 12;
    public const int EXPUNGE = 18;

    private const int RESIDENTS = GuestExec::SYS_BASE + 0x12C;
    private const int KICK_MEMORY = GuestExec::SYS_BASE + 0x222;
    private const int KICK_TAGS = GuestExec::SYS_BASE + 0x226;
    private const int KICK_CHECKSUM = GuestExec::SYS_BASE + 0x22A;
    private const int RESIDENT_HEADER_SIZE = 26;
    private const int HEADER_SIZE = 34;
    private const int FLAGS = 14;
    private const int NEGATIVE_SIZE = 16;
    private const int VERSION = 20;
    private const int CHECKSUM = 28;
    private const int CHANGED = 2;

    /** @var array<int, array{list: int, record: int, blocks: list<int>}> */
    private array $backing = [];
    /** @var array<int, array{count: int, blocks: array<int, true>}> Open references keyed by the returned library base. */
    private array $openLibraries = [];
    /** @var array<int, list<int>> Blocks retained by each open IORequest. */
    private array $openDeviceBlocks = [];
    /** @var array<int, true> */
    private array $kickPins = [];
    private int $bootArray = 0;
    private int $bootExecResident = 0;

    public function __construct(
        private readonly Memory $memory,
        private readonly GuestLists $lists,
        private readonly GuestAllocations $allocations,
    ) {
        foreach ([self::RESOURCES => 8, self::DEVICES => 3, self::LIBRARIES => 9] as $list => $type) {
            $lists->initialise($list);
            $memory->writeByte($list + 12, $type);
        }
        $lists->addHead(self::LIBRARIES, GuestExec::SYS_BASE);
    }

    public function assertUnpublished(int $address): void
    {
        if ($address === GuestExec::SYS_BASE || isset($this->backing[$address])) {
            throw new \LogicException('68k module is already registered');
        }
    }

    /** @param list<int> $image */
    public function retainPublication(int $list, int $address, array $image, bool $library): void
    {
        $record = $this->memory->blockContaining($address, $library ? self::HEADER_SIZE : 14);
        if ($record === null) {
            return;
        }
        $name = $this->memory->readLong($address + 10);
        $nameBlock = $this->memory->blockContaining($name, 1);
        $blocks = array_values(array_unique($nameBlock === null ? [$record, ...$image] : [$record, $nameBlock, ...$image]));
        foreach ($blocks as $block) {
            $this->memory->pin($block);
        }
        $this->allocations->share($record);
        $this->backing[$address] = ['list' => $list, 'record' => $record, 'blocks' => $blocks];
    }

    public function version(int $address): int
    {
        return $this->memory->readWord($address + self::VERSION);
    }

    /** @return list<int> */
    public function scanRomResidents(): array
    {
        $tags = [];
        foreach ($this->memory->romImages() as $base => $bytes) {
            $length = strlen($bytes);
            $offset = 0;
            while (($match = strpos($bytes, "\x4A\xFC", $offset)) !== false && $match <= $length - self::RESIDENT_HEADER_SIZE) {
                $offset = $match + 1;
                $tag = $base + $match;
                if ($tag >= 0x80000000) {
                    break; // Bit 31 identifies table links.
                }
                if (($tag & 1) !== 0 || $this->memory->readLong($tag + 2) !== $tag) {
                    continue;
                }
                $end = $this->memory->readLong($tag + 6);
                if ($end < $tag + self::RESIDENT_HEADER_SIZE || $end > $base + $length) {
                    continue;
                }
                try {
                    $this->residentName($tag);
                } catch (\DomainException) {
                    continue;
                }
                $tags[] = $tag;
                // Skip embedded signatures within the body of this resident.
                $offset = $end - $base;
            }
        }

        return $tags;
    }

    /**
     * @param list<int> $tags
     * @return list<int>
     */
    public function orderResidents(array $tags): array
    {
        $residents = [];
        foreach ($tags as $tag) {
            $name = $this->residentName($tag);
            $version = ($this->memory->readByte($tag + 11) ^ 0x80) - 0x80;
            $priority = ($this->memory->readByte($tag + 13) ^ 0x80) - 0x80;
            $previous = $residents[$name] ?? null;
            if ($previous === null || $version > $previous['version'] || ($version === $previous['version'] && $priority >= $previous['priority'])) {
                unset($residents[$name]);
                $residents[$name] = ['address' => $tag, 'version' => $version, 'priority' => $priority];
            }
        }
        uasort($residents, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);
        $this->bootExecResident = $residents['exec.library']['address'] ?? 0;

        return array_column($residents, 'address');
    }

    public function isBootExecResident(int $tag): bool
    {
        return $tag !== 0 && $tag === $this->bootExecResident;
    }

    /** @param list<int> $tags */
    public function installResidentTable(array $tags): void
    {
        $next = 0;
        if ($tags !== []) {
            $tags[] = 0;
            $data = pack('N*', ...$tags);
            $next = $this->memory->reserve(strlen($data));
            $this->memory->write($next, $data);
        }
        $this->memory->writeLong(self::RESIDENTS, $next);
        if ($this->bootArray !== 0) {
            $this->memory->release($this->bootArray);
        }
        $this->bootArray = $next;
    }

    private function residentName(int $tag): string
    {
        $pointer = $this->memory->readLong($tag + 14);
        if ($pointer === 0) {
            throw new \DomainException('68k resident tag has no name');
        }

        return $this->memory->readString($pointer);
    }

    /** @return \Generator<int, int> Guest addresses and values of all cells in a linked tag table. */
    private function tagCells(int $entry): \Generator
    {
        $seen = [];
        while ($entry !== 0) {
            if (isset($seen[$entry])) {
                throw new \DomainException('68k resident table has a circular link');
            }
            $seen[$entry] = true;
            $tag = $this->memory->readLong($entry);
            yield $entry => $tag;
            if ($tag === 0) {
                return;
            }
            if (($tag & 0x80000000) !== 0) {
                $entry = $tag & 0x7FFFFFFF;
            } else {
                $entry += 4;
            }
        }
    }

    /** Check the saved kick data before reserving or restoring it. */
    private function kickChecksum(): int
    {
        $head = $this->memory->readLong(self::KICK_MEMORY);
        $tags = $this->memory->readLong(self::KICK_TAGS);
        $sum = 0xFFFFFFFF;
        $this->memory->write(self::KICK_MEMORY, str_repeat("\0", 8));
        try {
            foreach ($this->kickMemoryLists($head) as $entry => $count) {
                $end = $entry + 4 * ((2 * $count + 4) & 0xFFFF);
                for ($address = $entry; $address < $end; $address += 4) {
                    $sum = ($sum + $this->memory->readLong($address)) & 0xFFFFFFFF;
                }
            }
            foreach ($this->tagCells($tags) as $tag) {
                if ($tag !== 0 && ($tag & 0x80000000) === 0) {
                    $sum = ($sum + $tag) & 0xFFFFFFFF;
                }
            }
        } finally {
            $this->memory->write(self::KICK_MEMORY, pack('NN', $head, $tags));
        }

        return $sum;
    }

    /** @return \Generator<int, int> Guest MemList addresses and entry counts. */
    private function kickMemoryLists(int $head): \Generator
    {
        $seen = [];
        for ($entry = $head; $entry !== 0; $entry = $this->memory->readLong($entry)) {
            if (isset($seen[$entry])) {
                throw new \DomainException('68k kick memory list has a circular link');
            }
            $seen[$entry] = true;
            yield $entry => $this->memory->readWord($entry + 14);
        }
    }

    /** @return KickState|null */
    public function captureKick(): ?array
    {
        $layout = $this->kickLayout();
        if ($layout === null) {
            return null;
        }
        $blocks = [];
        try {
            foreach ($layout['ranges'] as $address => $length) {
                $blocks[$address] = $this->memory->read($address, $length);
            }
        } catch (\DomainException) {
            return null;
        }

        return [
            'memoryHead' => $layout['memoryHead'],
            'tagHead' => $layout['tagHead'],
            'sum' => $layout['sum'],
            'blocks' => $blocks,
            'residents' => $layout['residents'],
        ];
    }

    public function retainKickStorage(): void
    {
        $layout = $this->kickLayout();
        $pins = [];
        foreach ($layout['ranges'] ?? [] as $address => $length) {
            $base = $this->memory->blockContaining($address, $length);
            if ($base !== null) {
                $pins[$base] = true;
            }
        }
        foreach (array_keys(array_diff_key($pins, $this->kickPins)) as $base) {
            $this->memory->pin($base);
            $this->allocations->share($base);
        }
        foreach (array_keys(array_diff_key($this->kickPins, $pins)) as $base) {
            $this->memory->unpin($base);
        }
        $this->kickPins = $pins;
    }

    /** @return KickLayout|null */
    private function kickLayout(): ?array
    {
        $head = $this->memory->readLong(self::KICK_MEMORY);
        $tags = $this->memory->readLong(self::KICK_TAGS);
        try {
            $sum = $this->memory->readLong(self::KICK_CHECKSUM);
            if (($head === 0 && $tags === 0) || $sum !== $this->kickChecksum()) {
                return null;
            }
            $ranges = $this->kickRanges($head);
            $residents = $this->kickResidents($tags, $ranges);

            return ['memoryHead' => $head, 'tagHead' => $tags, 'sum' => $sum, 'ranges' => $ranges, 'residents' => $residents];
        } catch (\DomainException) {
            return null;
        }
    }

    /** @return array<int, int> */
    private function kickRanges(int $head): array
    {
        $ranges = [];
        foreach ($this->kickMemoryLists($head) as $entry => $count) {
            for ($offset = 16; $offset < 16 + 8 * $count; $offset += 8) {
                $address = $this->memory->readLong($entry + $offset);
                $length = $this->memory->readLong($entry + $offset + 4);
                if ($length === 0 || isset($ranges[$address])) {
                    throw new \DomainException('Invalid 68k kick memory range');
                }
                $ranges[$address] = $length;
            }
        }
        ksort($ranges, SORT_NUMERIC);
        $end = 0;
        foreach ($ranges as $address => $length) {
            if (($address & ~7) < $end) {
                throw new \DomainException('Overlapping 68k kick memory ranges');
            }
            $end = ($address + $length + 7) & ~7;
        }
        foreach ($this->kickMemoryLists($head) as $entry => $count) {
            $this->requireKickBytes($ranges, $entry, 16 + 8 * $count);
        }

        return $ranges;
    }

    /**
     * @param array<int, int> $ranges
     * @return list<int>
     */
    private function kickResidents(int $head, array $ranges): array
    {
        $residents = [];
        foreach ($this->tagCells($head) as $cell => $tag) {
            $this->requireKickBytes($ranges, $cell, 4);
            if ($tag === 0 || ($tag & 0x80000000) !== 0) {
                continue;
            }
            $this->requireKickBytes($ranges, $tag, self::RESIDENT_HEADER_SIZE);
            if ($this->memory->readWord($tag) !== 0x4AFC || $this->memory->readLong($tag + 2) !== $tag) {
                throw new \DomainException('Invalid 68k resident tag');
            }
            $pointer = $this->memory->readLong($tag + 14);
            $name = $this->memory->readString($pointer);
            $this->requireKickBytes($ranges, $pointer, strlen($name) + 1);
            $residents[] = $tag;
        }

        return $residents;
    }

    /** @param array<int, int> $ranges */
    private function requireKickBytes(array $ranges, int $address, int $length): void
    {
        foreach ($ranges as $base => $size) {
            if ($address >= $base && $address - $base <= $size - $length) {
                return;
            }
        }

        throw new \DomainException('68k kick metadata is outside preserved memory');
    }

    /** @param KickState $state */
    public function restoreKick(array $state): bool
    {
        $reserved = [];
        $restored = [];
        $committed = false;
        try {
            foreach ($state['blocks'] as $address => $bytes) {
                $base = $this->memory->allocateAt($address, strlen($bytes));
                if ($base === 0) {
                    return false;
                }
                $reserved[] = $base;
                $restored[$base] = strlen($bytes) + $address - $base;
            }
            foreach ($state['blocks'] as $address => $bytes) {
                $this->memory->write($address, $bytes);
            }
            $this->memory->writeLong(self::KICK_MEMORY, $state['memoryHead']);
            $this->memory->writeLong(self::KICK_TAGS, $state['tagHead']);
            $this->memory->writeLong(self::KICK_CHECKSUM, $state['sum']);
            foreach ($restored as $base => $length) {
                $this->allocations->claimShared($base, $length);
            }
            $committed = true;

            return true;
        } finally {
            if (!$committed) {
                foreach ($reserved as $block) {
                    $this->memory->release($block);
                }
            }
        }
    }

    public function unlinked(int $address): void
    {
        foreach ($this->backing[$address]['blocks'] ?? [] as $block) {
            $this->memory->unpin($block);
        }
        unset($this->backing[$address]);
    }

    public function retireStorage(int $block): void
    {
        $unlinked = [];
        foreach ($this->backing as $address => $record) {
            if ($record['record'] !== $block) {
                continue;
            }
            // An expunge routine can unlink its node by editing the intrusive links directly.
            foreach ($this->lists->nodes($record['list']) as $node) {
                if ($node === $address) {
                    throw new \LogicException('Cannot free a published 68k module');
                }
            }
            $unlinked[] = $address;
        }
        foreach ($unlinked as $address) {
            $this->unlinked($address);
        }
        foreach (array_keys($this->openDeviceBlocks) as $request) {
            if ($this->memory->blockContaining($request, 1) === $block) {
                $this->forgetDeviceOpen($request);
            }
        }
    }

    /** @return list<int> */
    public function backingBlocks(int $address): array
    {
        return $this->backing[$address]['blocks'] ?? [];
    }

    public function retainsBlock(int $block): bool
    {
        foreach ($this->backing as $record) {
            if (in_array($block, $record['blocks'], true)) {
                return true;
            }
        }
        foreach ($this->openLibraries as $opened) {
            if (isset($opened['blocks'][$block])) {
                return true;
            }
        }
        foreach ($this->openDeviceBlocks as $blocks) {
            if (in_array($block, $blocks, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    public function retain(int $address): array
    {
        $blocks = $this->backingBlocks($address);
        foreach ($blocks as $block) {
            $this->memory->pin($block);
        }

        return $blocks;
    }

    /** @param list<int> $publisherBlocks */
    public function rememberLibraryOpen(int $base, array $publisherBlocks): void
    {
        $blocks = [...$publisherBlocks, ...$this->backingBlocks($base)];
        $record = $this->memory->blockContaining($base, self::HEADER_SIZE);
        if ($record !== null) {
            $blocks[] = $record;
            $this->allocations->share($record);
        }
        $opened = $this->openLibraries[$base] ?? ['count' => 0, 'blocks' => []];
        foreach ($blocks as $block) {
            if (!isset($opened['blocks'][$block])) {
                $this->memory->pin($block);
                $opened['blocks'][$block] = true;
            }
        }
        ++$opened['count'];
        $this->openLibraries[$base] = $opened;
    }

    public function forgetLibraryOpen(int $base): void
    {
        if (!isset($this->openLibraries[$base]) || --$this->openLibraries[$base]['count'] > 0) {
            return;
        }
        foreach (array_keys($this->openLibraries[$base]['blocks']) as $block) {
            $this->memory->unpin($block);
        }
        unset($this->openLibraries[$base]);
    }

    /** @param list<int> $blocks */
    public function rememberDeviceOpen(int $request, array $blocks): void
    {
        $blocks = array_values(array_unique($blocks, SORT_NUMERIC));
        foreach ($blocks as $block) {
            $this->memory->pin($block);
        }
        $this->forgetDeviceOpen($request);
        if ($blocks !== []) {
            $this->openDeviceBlocks[$request] = $blocks;
        }
    }

    public function forgetDeviceOpen(int $request): void
    {
        foreach ($this->openDeviceBlocks[$request] ?? [] as $block) {
            $this->memory->unpin($block);
        }
        unset($this->openDeviceBlocks[$request]);
    }

    public function hasOpenDeviceRequestInRange(int $from, int $end, int $requestSize): bool
    {
        return array_any(array_keys($this->openDeviceBlocks), static fn(int $address): bool => $address < $end && $address + $requestSize > $from);
    }

    public function vector(int $base, int $offset): int
    {
        if ($base === 0 || $offset < 6 || $offset > $this->memory->readWord($base + self::NEGATIVE_SIZE)) {
            throw new \DomainException('68k library vector is outside its negative space');
        }

        return $base - $offset;
    }

    public function markChecksumChanged(int $base): void
    {
        $flags = $this->memory->readByte($base + self::FLAGS);
        $this->memory->writeByte($base + self::FLAGS, $flags | self::CHANGED);
    }

    /** @return array{length: int, sum: int, stored: int, extend: bool} */
    public function calculateChecksum(int $base): array
    {
        $flags = $this->memory->readByte($base + self::FLAGS);
        if (($flags & self::CHANGED) !== 0) {
            $this->memory->writeByte($base + self::FLAGS, $flags & ~self::CHANGED);
            $this->writeChecksum($base, 0);
        }
        $length = $this->memory->readWord($base + self::NEGATIVE_SIZE);
        $extend = ($length & 1) !== 0;
        $length &= 0xFFFE;
        $sum = 0;
        for ($offset = 2; $offset <= $length; $offset += 2) {
            $wordTotal = $sum + $this->memory->readWord($base - $offset);
            $extend = $wordTotal > 0xFFFF;
            $sum = $wordTotal & 0xFFFF;
        }

        return ['length' => $length, 'sum' => $sum, 'stored' => $this->memory->readWord($base + self::CHECKSUM), 'extend' => $extend];
    }

    public function writeChecksum(int $base, int $sum): void
    {
        $this->memory->writeWord($base + self::CHECKSUM, $sum);
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Loads a flat Amiga Hunk executable into guest RAM. */
final class HunkLoader
{
    private const int HEADER = 1011;
    private const int CODE = 1001;
    private const int DATA = 1002;
    private const int BSS = 1003;
    private const int RELOC32 = 1004;
    private const int RELOC32SHORT_V37 = 1015;
    private const int RELOC32SHORT = 1020;
    private const int SYMBOL = 1008;
    private const int DEBUG = 1009;
    private const int END = 1010;

    private int $position = 0;

    public function __construct(private readonly string $image) {}

    /** @return non-empty-list<int> Segment addresses, starting with the entry point. */
    public function load(Memory $memory): array
    {
        if ($this->long() !== self::HEADER || $this->long() !== 0) {
            throw new \UnexpectedValueException('Expected an Amiga Hunk executable with no resident names');
        }
        $count = $this->long();
        $first = $this->long();
        $last = $this->long();
        if ($count === 0 || $count > intdiv(strlen($this->image) - $this->position, 4)
            || $first !== 0 || $last !== $count - 1
        ) {
            throw new \UnexpectedValueException('Invalid or unsupported Hunk segment table');
        }

        $segments = [];
        try {
            for ($index = 0; $index < $count; ++$index) {
                $words = $this->long();
                if (($words & 0xC0000000) === 0xC0000000) {
                    throw new \UnexpectedValueException('Extended Hunk memory attributes are unsupported');
                }
                $size = ($words & 0x3FFFFFFF) * 4;
                $segments[] = ['address' => $memory->reserve(max(4, $size)), 'size' => $size];
            }
            foreach ($segments as $index => $segment) {
                $this->loadSegment($memory, $segments, $segment['address'], $segment['size'], $index === 0);
            }
            $addresses = array_column($segments, 'address');
            if ($this->position !== strlen($this->image) || $addresses === []) {
                throw new \UnexpectedValueException('Unexpected data after the last Hunk segment');
            }

            return $addresses;
        } catch (\Throwable $error) {
            foreach ($segments as $segment) {
                $memory->release($segment['address']);
            }

            throw $error;
        }
    }

    /** @param list<array{address: int, size: int}> $segments */
    private function loadSegment(Memory $memory, array $segments, int $address, int $capacity, bool $first): void
    {
        $tag = $this->long() & 0x3FFFFFFF;
        $size = $this->long() * 4;
        if (!in_array($tag, [self::CODE, self::DATA, self::BSS], true) || $size > $capacity
            || ($first && ($tag !== self::CODE || $size === 0))
        ) {
            throw new \UnexpectedValueException('Invalid Hunk segment type or size');
        }
        if ($tag !== self::BSS) {
            $memory->write($address, $this->take($size));
        }

        while (($tag = $this->long()) !== self::END) {
            match ($tag) {
                self::RELOC32, self::RELOC32SHORT_V37, self::RELOC32SHORT => $this->relocate($memory, $segments, $address, $size, $tag !== self::RELOC32),
                self::SYMBOL => $this->skipSymbols(),
                self::DEBUG => $this->take($this->long() * 4),
                default => throw new \UnexpectedValueException(sprintf('Unsupported Hunk record %d', $tag)),
            };
        }
    }

    /** @param list<array{address: int, size: int}> $segments */
    private function relocate(Memory $memory, array $segments, int $address, int $size, bool $short): void
    {
        $read = $short ? $this->word(...) : $this->long(...);
        while (($count = $read()) !== 0) {
            $target = $segments[$read()] ?? throw new \UnexpectedValueException('Invalid Hunk relocation target');
            for ($index = 0; $index < $count; ++$index) {
                $offset = $read();
                if (($offset & 1) !== 0 || $offset > $size - 4) {
                    throw new \UnexpectedValueException('Hunk relocation is outside its source segment or unaligned');
                }
                $location = $address + $offset;
                $memory->writeLong($location, $memory->readLong($location) + $target['address']);
            }
        }
        if ($short && ($this->position & 2) !== 0) {
            $this->word();
        }
    }

    private function skipSymbols(): void
    {
        while (($words = $this->long()) !== 0) {
            $this->take(($words + 1) * 4);
        }
    }

    /** @phpstan-impure */
    private function long(): int
    {
        $bytes = $this->take(4);

        return ord($bytes[0]) << 24 | ord($bytes[1]) << 16 | ord($bytes[2]) << 8 | ord($bytes[3]);
    }

    private function word(): int
    {
        $bytes = $this->take(2);

        return ord($bytes[0]) << 8 | ord($bytes[1]);
    }

    private function take(int $length): string
    {
        if ($length > strlen($this->image) - $this->position) {
            throw new \UnexpectedValueException('Truncated Amiga Hunk executable');
        }
        $bytes = substr($this->image, $this->position, $length);
        $this->position += $length;

        return $bytes;
    }
}

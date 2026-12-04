<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Allocations from a caller-owned MemHeader and its intrusive free list. */
final class GuestMemoryHeader
{
    public const int ATTRIBUTES = 14;
    public const int FIRST_CHUNK = 16;
    public const int LOWER = 20;
    public const int UPPER = 24;
    public const int FREE = 28;
    public const int CHUNK_BYTES = 4;
    public const int SIZE = 32;
    public const int BAD_FREE_ADDRESS = 0x0100000F;
    public const int FREE_TWICE = 0x01000009;
    public const int MEM_CORRUPT = 0x81000005;

    public function __construct(private readonly Memory $memory) {}

    public function initialise(int $header, int $lower, int $upper, int $attributes): void
    {
        $this->memory->writeWord($header + self::ATTRIBUTES, $attributes);
        $this->memory->writeLong($header + self::LOWER, $lower);
        $this->memory->writeLong($header + self::UPPER, $upper);
        $this->writeChunks($header, $lower === $upper ? [] : [$lower => $upper - $lower]);
    }

    public function allocate(int $header, int $length): int
    {
        if ($length === 0) {
            return 0;
        }
        $size = ($length + 7) & ~7;
        $cursor = 0;
        $chunk = $this->firstFit($header, $size, $cursor);
        if ($chunk === null) {
            return 0;
        }
        $this->claimFirstFit($header, $size, $chunk);

        return $chunk['start'];
    }

    /**
     * On a miss, the guest's A1 cursor is the final chunk for an odd-length list and zero otherwise.
     * @return array{start: int, bytes: int, link: int}|null
     */
    public function firstFit(int $header, int $size, int &$cursor): ?array
    {
        $cursor = 0;
        $link = $header + self::FIRST_CHUNK;
        foreach ($this->chunks($header) as $address => $bytes) {
            if ($bytes >= $size) {
                return ['start' => $address, 'bytes' => $bytes, 'link' => $link];
            }
            $cursor = $cursor === 0 ? $address : 0;
            $link = $address;
        }

        return null;
    }

    /** @param array{start: int, bytes: int, link: int} $chunk */
    public function claimFirstFit(int $header, int $size, array $chunk): void
    {
        if ($size === 0) {
            return;
        }
        $next = $this->memory->readLong($chunk['start']);
        if ($chunk['bytes'] > $size) {
            $tail = $chunk['start'] + $size;
            $this->memory->writeLong($tail, $next);
            $this->memory->writeLong($tail + self::CHUNK_BYTES, $chunk['bytes'] - $size);
            $next = $tail;
        }
        $this->memory->writeLong($chunk['link'], $next);
        $free = $header + self::FREE;
        $this->memory->writeLong($free, ($this->memory->readLong($free) - $size) & 0xFFFFFFFF);
    }

    public static function deallocationSize(int $address, int $length): int
    {
        return $length === 0 ? 0 : ($length + ($address & 7) + 7) & 0xFFFFFFF8;
    }

    /** Return a V40 alert number if the range cannot be freed. */
    public function deallocate(int $header, int $address, int $length): int
    {
        $size = self::deallocationSize($address, $length);
        if ($size === 0) {
            return 0;
        }
        $address &= ~7;
        if ($address === 0 || !$this->memory->isRamRange($address, $size)) {
            return self::MEM_CORRUPT;
        }
        $chunks = $this->readChunks($header);
        $alert = $this->conflictWithChunks($chunks, $address, $size);
        if ($alert !== 0) {
            return $alert;
        }
        $chunks[$address] = $size;
        ksort($chunks, SORT_NUMERIC);

        $merged = [];
        $previous = null;
        foreach ($chunks as $start => $bytes) {
            $end = $previous === null ? 0 : $previous + ($merged[$previous] ?? 0);
            if ($previous !== null && $end === $start) {
                $merged[$previous] = $end + $bytes - $previous;
            } else {
                $merged[$start] = $bytes;
                $previous = $start;
            }
        }
        $this->writeChunks($header, $merged);

        return 0;
    }

    /** Check a rounded deallocation range against the header's current free list. */
    public function deallocationConflict(int $header, int $address, int $size): int
    {
        return $this->conflictWithChunks($this->readChunks($header), $address, $size);
    }

    /** @param array<int, int> $chunks */
    private function conflictWithChunks(array $chunks, int $address, int $size): int
    {
        if (isset($chunks[$address])) {
            return self::FREE_TWICE;
        }
        foreach ($chunks as $start => $length) {
            if ($start >= $address + $size) {
                break;
            }
            if ($start + $length > $address) {
                return self::MEM_CORRUPT;
            }
        }

        return 0;
    }

    /** @return array<int, int> */
    private function readChunks(int $header): array
    {
        return iterator_to_array($this->chunks($header));
    }

    /** @return \Generator<int, int> */
    private function chunks(int $header): \Generator
    {
        $previousEnd = 0;
        for ($chunk = $this->memory->readLong($header + self::FIRST_CHUNK); $chunk !== 0; $chunk = $this->memory->readLong($chunk)) {
            if ($chunk < $previousEnd || ($chunk & 7) !== 0 || !$this->memory->isRamRange($chunk, 8)) {
                throw new \DomainException('Invalid free-chunk address or order in a 68k MemHeader');
            }
            $bytes = $this->memory->readLong($chunk + self::CHUNK_BYTES);
            if ($bytes < 8 || ($bytes & 7) !== 0 || !$this->memory->isRamRange($chunk, $bytes)) {
                throw new \DomainException('Invalid free-chunk size in a 68k MemHeader');
            }
            yield $chunk => $bytes;
            $previousEnd = $chunk + $bytes;
        }
    }

    /** @param array<int, int> $chunks */
    public function writeChunks(int $header, array $chunks): void
    {
        $link = $header + self::FIRST_CHUNK;
        foreach ($chunks as $start => $length) {
            $this->memory->writeLong($link, $start);
            $this->memory->writeLong($start + self::CHUNK_BYTES, $length);
            $link = $start;
        }
        $this->memory->writeLong($link, 0);
        $this->memory->writeLong($header + self::FREE, array_sum($chunks));
    }
}

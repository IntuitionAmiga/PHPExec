<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Resumable searches for the MemHeader containing a guest address. */
final class GuestMemoryLookup
{
    public const int TYPE_ENTRY_PC = 0xCB4;
    private const int TYPE_SCAN_PC = 0xCBE;
    private const int READ_LINK = 0xCE0;
    private const int TEST_SUCCESSOR = 0xCE2;
    private const int CHECK_SUCCESSOR = 0xCE4;
    private const int READ_LOWER = 0xCE6;
    private const int CHECK_LOWER = 0xCEA;
    private const int READ_UPPER = 0xCEC;
    private const int CHECK_UPPER = 0xCF0;
    private const int READ_ATTRIBUTES = 0xCF2;
    private const int TYPE_RETURN_PC = 0xCF6;

    private const int FREE_OFFSET = 0x80;
    public const int FREE_HEADER_PC = self::READ_ATTRIBUTES + self::FREE_OFFSET;
    public const int FREE_MISS_PC = self::TYPE_RETURN_PC + self::FREE_OFFSET;
    private const int ABSOLUTE_OFFSET = 0xA0;
    public const int ABSOLUTE_HEADER_PC = self::READ_ATTRIBUTES + self::ABSOLUTE_OFFSET;
    public const int ABSOLUTE_MISS_PC = self::TYPE_RETURN_PC + self::ABSOLUTE_OFFSET;

    public const int FREE_ENTRY = 0x2480;
    public const int FREE_SCAN = self::FREE_ENTRY + 12;
    public const int FREE_FOUND = self::FREE_SCAN + 2;
    public const int FREE_BAD_ADDRESS = self::FREE_FOUND + 8;

    public const int ABSOLUTE_ENTRY = 0x24C0;
    public const int ABSOLUTE_SAVE_LENGTH = self::ABSOLUTE_ENTRY + 16;
    public const int ABSOLUTE_SCAN = self::ABSOLUTE_ENTRY + 32;

    public function __construct(private readonly Memory $memory) {}

    public static function freeCode(int $listOffset, int $nestOffset, int $permit, int $alertOffset): string
    {
        return pack(
            'n*',
            0x2209, 0x6724, // A null address branches straight to RTS.
            0x41EE, $listOffset,
            0x522E, $nestOffset,
            0x4E71, // Begin the scan with the live list cursor in A0.
            0x4EB8, GuestDeallocation::ENTRY_PC,
            0x4EF8, $permit,
            0x4EB8, $permit, // Finish scheduling before reporting a bad address.
            0x2F07,
            0x2E3C, GuestMemoryHeader::BAD_FREE_ADDRESS >> 16, GuestMemoryHeader::BAD_FREE_ADDRESS & 0xFFFF,
            0x4EAE, (-$alertOffset) & 0xFFFF,
            0x2E1F,
            0x4E75,
        );
    }

    public static function absoluteCode(int $listOffset, int $nestOffset): string
    {
        return pack(
            'n*',
            0x522E, $nestOffset,
            0x2209,
            0x0281, 0, 7, // Keep the address's offset within its chunk.
            0x93C1,       // Subtract the offset from A1.
            0xD081,       // Include those bytes in the request.
            0x4E71,       // Record the byte count before rounding.
            0x5E80,
            0x0240, 0xFFF8,
            0x41EE, $listOffset,
            0x2200, 0x7000,
            0x4E71,       // Begin the scan with A0 and D1.
        );
    }

    public static function install(Memory $memory, int $listOffset, int $nestOffset, int $permit): void
    {
        // Each read can be replayed independently with the registers supplied by RTE.
        $lookup = [
            self::READ_LINK => [0x2050],
            self::TEST_SUCCESSOR => [0x4A90, 0x4E71],
            self::READ_LOWER => [0xB3E8, GuestMemoryHeader::LOWER, 0x4E71],
            self::READ_UPPER => [0xB3E8, GuestMemoryHeader::UPPER, 0x4E71],
        ];
        foreach ($lookup as $address => $words) {
            $instruction = pack('n*', ...$words);
            foreach ([0, self::FREE_OFFSET, self::ABSOLUTE_OFFSET] as $offset) {
                $memory->write($address + $offset, $instruction);
            }
        }
        foreach ([self::FREE_HEADER_PC, self::FREE_MISS_PC, self::ABSOLUTE_MISS_PC] as $return) {
            $memory->writeWord($return, 0x4E75);
        }
        $memory->write(self::TYPE_ENTRY_PC, pack('n*', 0x522E, $nestOffset, 0x41EE, $listOffset, 0x7000, 0x4E71));
        $memory->write(self::READ_ATTRIBUTES, pack('nn', 0x3028, GuestMemoryHeader::ATTRIBUTES));
        $memory->write(self::TYPE_RETURN_PC, pack('nn', 0x4EF8, $permit));
    }

    public static function contains(int $pc): bool
    {
        return ($pc >= self::TYPE_ENTRY_PC && $pc <= self::TYPE_SCAN_PC)
            || ($pc >= self::READ_LINK && $pc <= self::TYPE_RETURN_PC)
            || ($pc >= self::READ_LINK + self::FREE_OFFSET && $pc < self::FREE_HEADER_PC)
            || ($pc >= self::READ_LINK + self::ABSOLUTE_OFFSET && $pc < self::ABSOLUTE_HEADER_PC);
    }

    /** @param array<string, int> $registers */
    public function startFreeMem(array &$registers): void
    {
        $this->scan($registers, self::READ_LINK, self::FREE_OFFSET);
    }

    /** @param array<string, int> $registers */
    public function startAllocAbs(array &$registers): void
    {
        $this->scan($registers, self::READ_LINK, self::ABSOLUTE_OFFSET);
    }

    /** @param array<string, int> $registers */
    public function resume(int $pc, array &$registers): void
    {
        $offset = match (true) {
            $pc >= self::READ_LINK + self::ABSOLUTE_OFFSET => self::ABSOLUTE_OFFSET,
            $pc >= self::READ_LINK + self::FREE_OFFSET => self::FREE_OFFSET,
            default => 0,
        };
        match ($pc - $offset) {
            self::TYPE_SCAN_PC => $this->scan($registers, self::READ_LINK, 0),
            self::CHECK_SUCCESSOR, self::CHECK_LOWER, self::CHECK_UPPER => $this->scan($registers, $pc - $offset, $offset),
            default => null,
        };
    }

    /** @param array<string, int> $registers */
    private function scan(array &$registers, int $step, int $offset): void
    {
        $links = 0;
        while (true) {
            $header = $registers['a0'] ?? 0;
            try {
                switch ($step) {
                    case self::READ_LINK:
                        // Let the interpreter advance one link before resuming the PHP scan.
                        if (++$links > 256) {
                            break 2;
                        }
                        $registers['a0'] = $this->memory->readLong($header);
                        $step = self::TEST_SUCCESSOR;
                        break;
                    case self::TEST_SUCCESSOR:
                        $this->setTestFlags($registers, $this->memory->readLong($header), 0x80000000);
                        $step = self::CHECK_SUCCESSOR;
                        break;
                    case self::CHECK_SUCCESSOR:
                        $step = (($registers['ccr'] ?? 0) & 4) === 0 ? self::READ_LOWER : self::TYPE_RETURN_PC;
                        break;
                    case self::READ_LOWER:
                        $this->compareBound($registers, $header, GuestMemoryHeader::LOWER);
                        $step = self::CHECK_LOWER;
                        break;
                    case self::CHECK_LOWER:
                        $step = (($registers['ccr'] ?? 0) & 1) === 0 ? self::READ_UPPER : self::READ_LINK;
                        break;
                    case self::READ_UPPER:
                        $this->compareBound($registers, $header, GuestMemoryHeader::UPPER);
                        $step = self::CHECK_UPPER;
                        break;
                    case self::CHECK_UPPER:
                        // TypeOfMem follows explicit guest edits to the visible range.
                        if ((($registers['ccr'] ?? 0) & 1) === 0
                            || ($this->memory->isDonatedAddressInSystemHeader($header, $registers['a1'] ?? 0)
                                && ($offset !== 0 || $this->memory->hasDefaultSystemBounds()))) {
                            $step = self::READ_LINK;
                            break;
                        }
                        if ($offset !== 0) {
                            $registers['pc'] = self::READ_ATTRIBUTES + $offset;

                            return;
                        }
                        $step = self::READ_ATTRIBUTES;
                        break;
                    case self::READ_ATTRIBUTES:
                        $attributes = $this->memory->readWord(($header + GuestMemoryHeader::ATTRIBUTES) & 0xFFFFFFFF);
                        $registers['d0'] = (($registers['d0'] ?? 0) & 0xFFFF0000) | $attributes;
                        $this->setTestFlags($registers, $attributes, 0x8000);
                        $step = self::TYPE_RETURN_PC;
                        break;
                    case self::TYPE_RETURN_PC:
                        $registers['pc'] = $step + $offset;

                        return;
                }
            } catch (BusFault) {
                $registers['pc'] = $step + $offset;

                return;
            }
        }
        $registers['pc'] = self::READ_LINK + $offset;
    }

    /** @param array<string, int> $registers */
    private function compareBound(array &$registers, int $header, int $offset): void
    {
        $query = $registers['a1'] ?? 0;
        $bound = $this->memory->readLong(($header + $offset) & 0xFFFFFFFF);
        $difference = ($query - $bound) & 0xFFFFFFFF;
        $this->setTestFlags($registers, $difference, 0x80000000);
        $overflow = (($query ^ $bound) & ($query ^ $difference) & 0x80000000) !== 0;
        $registers['ccr'] = ($registers['ccr'] ?? 0) | ($query < $bound ? 1 : 0) | ($overflow ? 2 : 0);
    }

    /** @param array<string, int> $registers */
    private function setTestFlags(array &$registers, int $value, int $sign): void
    {
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | ($value === 0 ? 4 : (($value & $sign) !== 0 ? 8 : 0));
    }
}

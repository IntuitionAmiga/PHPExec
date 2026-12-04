<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Resumable CopyMem transfers for addresses that need individual bus operations. */
final class GuestMemoryCopy
{
    private const int LEADING_BYTE = 0xC00;
    private const int AFTER_LEADING_BYTE = 0xC02;
    private const int SAVE_REMAINDER = 0xC04;
    private const int SELECT_BLOCK = 0xC06;
    private const int SAVE_BLOCK_REGISTERS = 0xC08;
    private const int READ_BLOCK = 0xC0C;
    private const int AFTER_BLOCK = 0xC14;
    private const int RESTORE_BLOCK_REGISTERS = 0xC16;
    private const int START_LONGWORDS = 0xC1A;
    private const int COPY_LONGWORD = 0xC1C;
    private const int NEXT_LONGWORD = 0xC1E;
    private const int RESTORE_REMAINDER = 0xC20;
    private const int START_REMAINDER = 0xC22;
    private const int COPY_BYTE = 0xC24;
    private const int NEXT_BYTE = 0xC26;
    private const int RETURN_PC = 0xC28;

    public function __construct(private readonly Memory $memory) {}

    public static function install(Memory $memory): void
    {
        // The CPU executes the operand transfers. PHP advances the copy at the NOP slots.
        $transfers = [
            self::LEADING_BYTE => [0x12D8, 0x4E71],
            self::SAVE_REMAINDER => [0x2F01, 0x4E71],
            self::SAVE_BLOCK_REGISTERS => [0x48E7, 0x3F3E],
            self::READ_BLOCK => [0x4CD8, 0x7CFE, 0x48D1, 0x7CFE, 0x4E71],
            self::RESTORE_BLOCK_REGISTERS => [0x4CDF, 0x7CFC, 0x4E71],
            self::COPY_LONGWORD => [0x22D8, 0x4E71],
            self::RESTORE_REMAINDER => [0x221F, 0x4E71],
            self::COPY_BYTE => [0x12D8, 0x4E71],
            self::RETURN_PC => [0x4E75],
        ];
        foreach ($transfers as $address => $words) {
            $memory->write($address, pack('n*', ...$words));
        }
    }

    public static function contains(int $pc): bool
    {
        return $pc >= self::LEADING_BYTE && $pc <= self::RETURN_PC;
    }

    public function needsBusTransfers(int $source, int $destination, int $length, int $stack, bool $quick): bool
    {
        $bytes = $quick ? $length & ~3 : $length;
        if ($bytes !== 0
            && (!$this->memory->isRamRange($destination, $bytes)
                || (!$this->memory->isRamRange($source, $bytes) && !$this->memory->isRomRange($source, $bytes))
                || $this->touchesRegisters($source, $bytes)
                || $this->touchesRegisters($destination, $bytes))
        ) {
            return true;
        }

        if (!$quick && ($length < 12 || (($source ^ $destination) & 1) !== 0)) {
            return false;
        }

        $leadingByte = $quick ? 0 : ($source & 1);
        $frameSize = $length - $leadingByte >= 120 ? 48 : 4;
        $frame = ($stack - $frameSize) & 0xFFFFFFFF;

        $frameEnd = $frame + $frameSize;

        return !$this->memory->isRamRange($frame, $frameSize)
            || $this->touchesRegisters($frame, $frameSize)
            || ($bytes !== 0 && (
                ($source < $frameEnd && $source + $bytes > $frame)
                || ($destination < $frameEnd && $destination + $bytes > $frame)
            ));
    }

    private function touchesRegisters(int $address, int $length): bool
    {
        return $address < GuestInterrupts::CUSTOM_BASE + 0x200
            && $address + $length > GuestInterrupts::CUSTOM_BASE;
    }

    /** @param array<string, int> $registers */
    public function start(array &$registers, bool $quick): void
    {
        $length = $registers['d0'] ?? 0;
        $source = $registers['a0'] ?? 0;
        if ($quick) {
            $registers['d1'] = 0;
            $this->moveFlags($registers, 0);
            $registers['pc'] = self::SAVE_REMAINDER;
        } elseif ($length < 12) {
            $registers['d1'] = 12;
            $this->startBytes($registers);
        } elseif (($source & 1) !== 0) {
            $registers['d1'] = $source;
            $this->moveFlags($registers, $source);
            $registers['pc'] = self::LEADING_BYTE;
        } else {
            $this->selectDestination($registers);
        }
    }

    /** @param array<string, int> $registers */
    public function resume(int $pc, array &$registers): void
    {
        match ($pc) {
            self::AFTER_LEADING_BYTE => $this->afterLeadingByte($registers),
            self::SELECT_BLOCK => $this->selectBlock($registers),
            self::AFTER_BLOCK => $this->afterBlock($registers),
            self::START_LONGWORDS => $this->startLongwords($registers),
            self::NEXT_LONGWORD => $registers['pc'] = $this->countDown($registers) ? self::COPY_LONGWORD : self::RESTORE_REMAINDER,
            self::START_REMAINDER => $this->startRemainder($registers),
            self::NEXT_BYTE => $this->nextByte($registers),
            default => null,
        };
    }

    /** @param array<string, int> $registers */
    private function afterLeadingByte(array &$registers): void
    {
        $length = $registers['d0'] ?? 0;
        $registers['d0'] = ($length - 1) & 0xFFFFFFFF;
        $registers['ccr'] = $length === 0 ? 0x10 : 0;
        $this->selectDestination($registers);
    }

    /** @param array<string, int> $registers */
    private function selectDestination(array &$registers): void
    {
        $destination = $registers['a1'] ?? 0;
        $length = $registers['d0'] ?? 0;
        if (($destination & 1) !== 0) {
            $registers['d1'] = $destination;
            $this->startBytes($registers);

            return;
        }
        $registers['d1'] = $length & 0xFFFF0003;
        $registers['pc'] = self::SAVE_REMAINDER;
    }

    /** @param array<string, int> $registers */
    private function selectBlock(array &$registers): void
    {
        $length = $registers['d0'] ?? 0;
        $registers['d1'] = 120;
        $this->compare($registers, $length, 120);
        $registers['pc'] = $length < 120 ? self::START_LONGWORDS : self::SAVE_BLOCK_REGISTERS;
    }

    /** @param array<string, int> $registers */
    private function afterBlock(array &$registers): void
    {
        $remaining = $registers['d0'] ?? 0;
        $length = ($remaining - 48) & 0xFFFFFFFF;
        $registers['d0'] = $length;
        $registers['d1'] = 48;
        $registers['a1'] = (($registers['a1'] ?? 0) + 48) & 0xFFFFFFFF;
        $registers['ccr'] = $remaining < 48 ? 0x10 : 0;
        $this->compare($registers, $length, 48);
        $registers['pc'] = $length < 48 ? self::RESTORE_BLOCK_REGISTERS : self::READ_BLOCK;
    }

    /** @param array<string, int> $registers */
    private function startLongwords(array &$registers): void
    {
        $length = $registers['d0'] ?? 0;
        $longwords = $length >> 2;
        if ($longwords === 0) {
            $registers['d0'] = 0;
            $registers['ccr'] = ($length & 2) === 0 ? 4 : 0x15;
            $registers['pc'] = self::RESTORE_REMAINDER;

            return;
        }
        $registers['d1'] = $longwords - 1;
        $registers['d0'] = $this->swapWords($longwords - 1);
        $registers['ccr'] = 0;
        $this->moveFlags($registers, $registers['d0']);
        $registers['pc'] = self::COPY_LONGWORD;
    }

    /** @param array<string, int> $registers */
    private function startRemainder(array &$registers): void
    {
        if (($registers['d1'] ?? 0) === 0) {
            $registers['pc'] = self::RETURN_PC;

            return;
        }
        $registers['d0'] = 0;
        $this->moveFlags($registers, 0);
        $this->nextByte($registers);
    }

    /** @param array<string, int> $registers */
    private function startBytes(array &$registers): void
    {
        $length = $registers['d0'] ?? 0;
        $registers['d1'] = (($registers['d1'] ?? 0) & 0xFFFF0000) | ($length & 0xFFFF);
        $registers['d0'] = $this->swapWords($length);
        $this->moveFlags($registers, $registers['d0']);
        $this->nextByte($registers);
    }

    /** @param array<string, int> $registers */
    private function nextByte(array &$registers): void
    {
        $registers['pc'] = $this->countDown($registers) ? self::COPY_BYTE : self::RETURN_PC;
    }

    /** @param array<string, int> $registers */
    private function countDown(array &$registers): bool
    {
        foreach (['d1', 'd0'] as $name) {
            $value = $registers[$name] ?? 0;
            $low = ($value - 1) & 0xFFFF;
            $registers[$name] = ($value & 0xFFFF0000) | $low;
            if ($low !== 0xFFFF) {
                return true;
            }
        }

        return false;
    }

    private function swapWords(int $value): int
    {
        return (($value & 0xFFFF) << 16) | ($value >> 16);
    }

    /** @param array<string, int> $registers */
    private function moveFlags(array &$registers, int $value): void
    {
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | ($value === 0 ? 4 : (($value >> 28) & 8));
    }

    /** @param array<string, int> $registers */
    private function compare(array &$registers, int $value, int $positiveOperand): void
    {
        $difference = ($value - $positiveOperand) & 0xFFFFFFFF;
        $this->moveFlags($registers, $difference);
        if ($value < $positiveOperand) {
            $registers['ccr'] = ($registers['ccr'] ?? 0) | 1;
        } elseif ($value >= 0x80000000 && $difference < 0x80000000) {
            $registers['ccr'] = ($registers['ccr'] ?? 0) | 2;
        }
    }
}

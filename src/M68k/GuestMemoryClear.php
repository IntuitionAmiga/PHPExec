<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Resumable writes for the allocation clear loops. */
final class GuestMemoryClear
{
    private const int WRITE_ALLOC_MEM = 0xEE0;
    private const int COUNT_ALLOC_MEM = 0xEE4;
    public const int RESTORE_ALLOC_MEM = 0xEE6;
    private const int SET_ALLOC_MEM_FLAGS = 0xEEA;
    private const int RETURN_ALLOC_MEM = 0xEEC;
    private const int WRITE_POOL = 0xEEE;
    private const int COUNT_POOL = 0xEF2;
    private const int RETURN_POOL_ADDRESS = 0xEF4;
    public const int RESTORE_POOL = 0xEF6;
    private const int RETURN_POOL = 0xEFA;

    public static function install(Memory $memory): void
    {
        $operations = [
            self::WRITE_ALLOC_MEM => [0x20C1, 0x20C1],
            self::RESTORE_ALLOC_MEM => [0x4CDF, 0x000C],
            self::RETURN_ALLOC_MEM => [0x4E75],
            self::WRITE_POOL => [0x22C3, 0x22C3],
            self::RESTORE_POOL => [0x4CDF, 0x0C0C, 0x4E75],
        ];
        foreach ($operations as $address => $words) {
            $memory->write($address, pack('n*', ...$words));
        }
    }

    public static function contains(int $pc): bool
    {
        return $pc >= self::WRITE_ALLOC_MEM && $pc <= self::RETURN_POOL;
    }

    public static function needsBusWrites(Memory $memory, int $address, int $span): bool
    {
        return $span !== 0 && (!$memory->isRamRange($address, $span)
            || ($address < GuestInterrupts::CUSTOM_BASE + 0x200 && $address + $span > GuestInterrupts::CUSTOM_BASE));
    }

    /** @param array<string, int> $registers */
    public static function startAllocMem(array &$registers, int $address, int $biased): void
    {
        $blocks = $biased >> 3;
        $registers['a0'] = $address;
        $registers['d1'] = 0;
        $low = $blocks & 0xFFFF;
        $registers['d2'] = (($registers['d2'] ?? 0) & 0xFFFF0000) | $low;
        $registers['d3'] = self::swapWords($blocks);
        $registers['ccr'] = (($biased & 4) !== 0 ? 0x10 : 0) | ($blocks === 0 ? 4 : (($low & 0x8000) !== 0 ? 8 : 0));
        self::countDown($registers, 'd2', 'd3', self::WRITE_ALLOC_MEM, self::RESTORE_ALLOC_MEM);
    }

    /** @param array<string, int> $registers */
    public static function startPool(array &$registers, int $address, int $blocks, int $flags): void
    {
        $count = $blocks - 1;
        $registers['a0'] = $registers['a1'] = $address;
        $registers['d0'] = ($flags & 0xFFFF0000) | ($count & 0xFFFF);
        $registers['d1'] = self::swapWords($count);
        $registers['d3'] = 0;
        $registers['ccr'] = 4;
        $registers['pc'] = self::WRITE_POOL;
    }

    /** @param array<string, int> $registers */
    public static function restorePoolFrame(array &$registers): void
    {
        $registers['pc'] = self::RESTORE_POOL;
    }

    /** @param array<string, int> $registers */
    public static function resume(int $pc, array &$registers): void
    {
        switch ($pc) {
            case self::COUNT_ALLOC_MEM:
                self::countDown($registers, 'd2', 'd3', self::WRITE_ALLOC_MEM, self::RESTORE_ALLOC_MEM);
                break;
            case self::SET_ALLOC_MEM_FLAGS:
                self::setResultFlags($registers);
                $registers['pc'] = self::RETURN_ALLOC_MEM;
                break;
            case self::COUNT_POOL:
                self::countDown($registers, 'd0', 'd1', self::WRITE_POOL, self::RETURN_POOL_ADDRESS);
                break;
            case self::RETURN_POOL_ADDRESS:
                $registers['d0'] = $registers['a0'] ?? 0;
                self::setResultFlags($registers);
                $registers['pc'] = self::RESTORE_POOL;
                break;
        }
    }

    /** @param array<string, int> $registers */
    private static function countDown(array &$registers, string $low, string $high, int $write, int $finish): void
    {
        $inner = $registers[$low] ?? 0;
        $registers[$low] = ($inner & 0xFFFF0000) | (($inner - 1) & 0xFFFF);
        if (($inner & 0xFFFF) !== 0) {
            $registers['pc'] = $write;

            return;
        }
        $outer = $registers[$high] ?? 0;
        $registers[$high] = ($outer & 0xFFFF0000) | (($outer - 1) & 0xFFFF);
        $registers['pc'] = ($outer & 0xFFFF) !== 0 ? $write : $finish;
    }

    /** @param array<string, int> $registers */
    private static function setResultFlags(array &$registers): void
    {
        $value = $registers['d0'] ?? 0;
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | ($value === 0 ? 4 : (($value & 0x80000000) !== 0 ? 8 : 0));
    }

    private static function swapWords(int $value): int
    {
        return (($value & 0xFFFF) << 16) | (($value >> 16) & 0xFFFF);
    }
}

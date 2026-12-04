<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal AllocMem's resumable traversal of guest memory regions. */
final class GuestAllocationSearch
{
    public const int NEXT_REGION_PC = 0xEB0;
    private const int TEST_SUCCESSOR = 0xEB2;
    private const int CHECK_SUCCESSOR = 0xEB4;
    private const int READ_ATTRIBUTES = 0xEB6;
    private const int CHECK_ATTRIBUTES = 0xEBA;
    private const int COMPARE_FREE = 0xEBC;
    private const int CHECK_FREE = 0xEC0;
    private const int READ_FIRST_CHUNK = 0xEC2;
    private const int CHECK_FIRST_CHUNK = 0xEC6;
    private const int COMPARE_CHUNK = 0xEC8;
    private const int CHECK_CHUNK = 0xECC;
    private const int READ_NEXT_CHUNK = 0xECE;
    private const int CHECK_NEXT_CHUNK = 0xED0;
    private const int READ_TARGET_SIZE = 0xED2;
    private const int SET_REVERSE_ADDRESS = 0xED6;
    public const int FORWARD_PC = 0xED8;
    public const int REVERSE_PC = 0xEDA;
    public const int EXHAUSTED_PC = 0xEDC;

    public const int REQUEST = 0x2500;
    public const int RECOVERY_READY = self::REQUEST + 0x22;
    private const int RESULT = self::REQUEST + 0x24;
    public const int ATTEMPT = 0x2560;
    public const int FORWARD = 0x2580;
    public const int REVERSE = 0x2590;
    private const int PERMIT_SELECTED = 0x25A0;
    public const int AFTER_PERMIT = self::PERMIT_SELECTED + 4;
    public const int PERMIT_EMPTY = 0x25B0;
    private const int FINISH_RECOVERY = 0x25C0;
    public const int RECOVERY_WALK = 0x25E0;
    public const int RECOVERY_BEGUN = self::RECOVERY_WALK + 14;
    public const int RECOVERY_PIN = self::RECOVERY_WALK + 44;
    public const int RECOVERY_UNPIN = self::RECOVERY_WALK + 48;
    public const int RECOVERY_COMPLETE = self::RECOVERY_WALK + 82;

    public static function append(string $code, int $listOffset, int $nestOffset, int $taskOffset, int $permit): string
    {
        $code = str_pad($code, self::REQUEST, "\0") . pack(
            'n*',
            0x598F,           // Reserve the recovery flags.
            0x48E7, 0xC000,  // Save the requested size and requirements.
            0x6158,           // Call the allocation attempt below.
            0x6630,           // Success needs only stack cleanup.
            0x4AAE, $taskOffset, 0x672A,
            0x4AAF, 4, 0x6B0E, // Use the live MEMF_NO_EXPUNGE bit.
            0x48E7, 0x0034,  // Save A2/A3/A5 for the recovery pass.
            0x47EF, 12,
            0x522E, $nestOffset,
            0x4E71,           // Run the recovery pass with A3 pointing at the request.
            0x4A80, 0x6612,
            0x206E, $taskOffset,
            0x0C28, 13, 8, 0x6606, // NT_PROCESS
            0x7267, 0x2141, 148,   // ERROR_NO_FREE_STORE in pr_Result2.
            0x4FEF, 12, 0x4A80, 0x4E75,
        );
        $code = str_pad($code, self::ATTEMPT, "\0") . pack(
            'n*',
            0x48E7, 0x3000,  // Save D2/D3 before loading the live arguments.
            0x2600, 0x670E,
            0x2401,
            0x41EE, $listOffset,
            0x522E, $nestOffset,
            0x4EF8, self::NEXT_REGION_PC,
            0x4EF8, GuestMemoryClear::RESTORE_ALLOC_MEM,
        );
        $code = str_pad($code, self::FORWARD, "\0") . pack(
            'n*',
            0x4EB8, GuestAllocation::INTERNAL_ENTRY_PC,
            0x661A,           // Skip to Permit on success.
            0x4EF8, self::NEXT_REGION_PC,
        );
        $code = str_pad($code, self::REVERSE, "\0") . pack('n*', 0x4EAE, -204, 0x600A);
        $code = str_pad($code, self::PERMIT_SELECTED, "\0") . pack('n*', 0x4EB8, $permit, 0x4E71);

        $code = str_pad($code, self::PERMIT_EMPTY, "\0") . pack(
            'n*', 0x4EB8, $permit, 0x7000, 0x4EF8, GuestMemoryClear::RESTORE_ALLOC_MEM,
        );

        $code = str_pad($code, self::FINISH_RECOVERY, "\0") . pack(
            'n*', 0x4EB8, $permit, 0x4CDF, 0x2C00, 0x6000, (self::RESULT - (self::FINISH_RECOVERY + 10)) & 0xFFFF,
        );

        $cursor = GuestMemoryHandlers::NEXT_OFFSET;

        return str_pad($code, self::RECOVERY_WALK, "\0") . pack(
            'n*',
            0x4AAE, $cursor, 0x664E, // An active recovery pass suppresses recursion.
            0x41EE, GuestMemoryHandlers::LIST_OFFSET,
            0x2D50, $cursor, 0x4E71,
            0x202E, $cursor, 0x6738,
            0x2440, 0x2012,
            0x2D40, $cursor, 0x672E, // Publish the next node before calling this one.
            0x42AB, 8,
            0x204B, 0x4CEA, 0x2200, 14,
            0x4E71, 0x4E95, 0x4E71, // Retain backing storage across the guest call.
            0x2A40, 0x4A80, 0x67D8,
            0x4CD3, 0x0003,           // Reload the possibly edited request at A3.
            0x6100, (self::ATTEMPT - (self::RECOVERY_WALK + 62)) & 0xFFFF,
            0x660C,
            0x200D, 0x6BCA,           // A negative handler result advances to the next node.
            0x7001, 0x2740, 8, 0x60D6,
            0x42AE, $cursor, 0x4E71,
            0x6000, (self::FINISH_RECOVERY - (self::RECOVERY_WALK + 86)) & 0xFFFF,
        );
    }

    public static function install(Memory $memory): void
    {
        $operations = [
            self::NEXT_REGION_PC => [0x2050],
            self::TEST_SUCCESSOR => [0x4A90],
            self::READ_ATTRIBUTES => [0x3028, GuestMemoryHeader::ATTRIBUTES],
            self::COMPARE_FREE => [0xB6A8, GuestMemoryHeader::FREE],
            self::READ_FIRST_CHUNK => [0x2028, GuestMemoryHeader::FIRST_CHUNK],
            self::COMPARE_CHUNK => [0xB6A9, GuestMemoryHeader::CHUNK_BYTES],
            self::READ_NEXT_CHUNK => [0x2011],
            self::READ_TARGET_SIZE => [0x2029, GuestMemoryHeader::CHUNK_BYTES],
        ];
        foreach ($operations as $address => $words) {
            $memory->write($address, pack('n*', ...$words));
        }
    }

    public static function contains(int $pc): bool
    {
        return $pc >= self::NEXT_REGION_PC && $pc < self::FORWARD_PC;
    }

    /** @param array<string, int> $registers */
    public static function resume(int $pc, array &$registers): void
    {
        switch ($pc) {
            case self::CHECK_SUCCESSOR:
                $registers['pc'] = (($registers['ccr'] ?? 0) & 4) !== 0 ? self::EXHAUSTED_PC : self::READ_ATTRIBUTES;
                break;
            case self::CHECK_ATTRIBUTES:
                $requirements = ($registers['d2'] ?? 0) & 0xFFFF;
                $attributes = $registers['d0'] ?? 0;
                $matched = $attributes & $requirements;
                $registers['d0'] = ($attributes & 0xFFFF0000) | $matched;
                $difference = ($matched - $requirements) & 0xFFFF;
                $overflow = (($matched ^ $requirements) & ($matched ^ $difference) & 0x8000) !== 0;
                self::moveFlags($registers, $difference, 0x8000);
                $registers['ccr'] = ($registers['ccr'] ?? 0) | ($matched < $requirements ? 1 : 0) | ($overflow ? 2 : 0);
                $registers['pc'] = $matched === $requirements ? self::COMPARE_FREE : self::NEXT_REGION_PC;
                break;
            case self::CHECK_FREE:
                self::selectDirection($registers);
                break;
            case self::CHECK_FIRST_CHUNK:
                $registers['pc'] = self::NEXT_REGION_PC;
                if ((($registers['ccr'] ?? 0) & 4) === 0) {
                    self::compareNextChunk($registers);
                }
                break;
            case self::CHECK_CHUNK:
                if ((($registers['ccr'] ?? 0) & 5) !== 0) {
                    $registers['d1'] = $registers['a1'] ?? 0;
                    self::moveFlags($registers, $registers['d1']);
                }
                $registers['pc'] = self::READ_NEXT_CHUNK;
                break;
            case self::CHECK_NEXT_CHUNK:
                if ((($registers['ccr'] ?? 0) & 4) === 0) {
                    self::compareNextChunk($registers);
                    break;
                }
                $target = $registers['d1'] ?? 0;
                self::moveFlags($registers, $target);
                $registers['pc'] = self::NEXT_REGION_PC;
                if ($target !== 0) {
                    $registers['a1'] = $target;
                    $registers['pc'] = self::READ_TARGET_SIZE;
                }
                break;
            case self::SET_REVERSE_ADDRESS:
                $request = $registers['d3'] ?? 0;
                $bytes = $registers['d0'] ?? 0;
                $available = ($bytes - $request) & 0xFFFFFFF8;
                $registers['a1'] = (($registers['a1'] ?? 0) + $available) & 0xFFFFFFFF;
                $registers['d0'] = $request;
                $registers['ccr'] = $bytes < $request ? 0x10 : 0;
                self::moveFlags($registers, $request);
                $registers['pc'] = self::REVERSE_PC;
                break;
        }
    }

    /** @param array<string, int> $registers */
    private static function selectDirection(array &$registers): void
    {
        if ((($registers['ccr'] ?? 0) & 5) === 0) {
            $registers['pc'] = self::NEXT_REGION_PC;

            return;
        }
        if ((($registers['d2'] ?? 0) & 0x40000) !== 0) {
            $registers['d1'] = 0;
            self::moveFlags($registers, 0);
            $registers['pc'] = self::READ_FIRST_CHUNK;

            return;
        }
        $registers['d0'] = $registers['d3'] ?? 0;
        self::moveFlags($registers, $registers['d0']);
        $registers['pc'] = self::FORWARD_PC;
    }

    /** @param array<string, int> $registers */
    private static function compareNextChunk(array &$registers): void
    {
        $registers['a1'] = $registers['d0'] ?? 0;
        $registers['pc'] = self::COMPARE_CHUNK;
    }

    /** @param array<string, int> $registers */
    private static function moveFlags(array &$registers, int $value, int $sign = 0x80000000): void
    {
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | ($value === 0 ? 4 : (($value & $sign) !== 0 ? 8 : 0));
    }
}

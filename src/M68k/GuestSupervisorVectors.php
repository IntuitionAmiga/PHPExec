<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest frame construction and privilege handling for Supervisor(). */
final class GuestSupervisorVectors
{
    public const int BASELINE = 0x1B00;
    public const int BASELINE_READY = self::BASELINE + 10;
    public const int EXTENDED = self::BASELINE + 0x20;
    public const int EXTENDED_READY = self::EXTENDED + 22;
    public const int PRIVILEGE = self::BASELINE + 0x40;

    public static function code(int $returnPc): string
    {
        $baseline = pack('n*', 0x007C, 0x2000, 0x4878, $returnPc, 0x40E7, 0x4E71, 0x4ED5);

        $code = str_pad($baseline, self::EXTENDED - self::BASELINE, "\0") . pack(
            'n*',
            0x007C, 0x2000,
            0x518F, // Reserve the frame without changing the saved status.
            0x40D7,
            0x2F7C, 0, $returnPc, 2,
            0x3F7C, 0x20, 6, // Format zero with the privilege-violation vector offset.
            0x4E71, 0x4ED5,
        );

        return str_pad($code, self::PRIVILEGE - self::BASELINE, "\0") . pack('n*', 0x2F7C, 0, $returnPc, 2, 0x4ED5);
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec signal numbers are 0..31 (one bit of a ULONG).
 */
final class SignalBit
{
    public static function check(int $number): int
    {
        if ($number < 0 || $number > 31) {
            throw new \RangeException("Signal {$number} is outside 0..31");
        }

        return $number;
    }
}

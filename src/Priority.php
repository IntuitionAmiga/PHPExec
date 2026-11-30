<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec node priorities are a signed byte (ln_Pri). Values outside it are rejected rather than wrapped.
 */
final class Priority
{
    public const int MIN = -128;
    public const int MAX = 127;

    public static function check(int $priority): int
    {
        if ($priority < self::MIN || $priority > self::MAX) {
            throw new \RangeException("Priority {$priority} is outside " . self::MIN . '..' . self::MAX);
        }

        return $priority;
    }
}

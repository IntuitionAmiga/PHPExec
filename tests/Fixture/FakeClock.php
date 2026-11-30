<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests\Fixture;

use PHPExec\Clock;

/**
 * A clock that only moves when told to, so time slicing can be tested exactly.
 */
final class FakeClock implements Clock
{
    private int $now = 0;

    public function nanoseconds(): int
    {
        return $this->now;
    }

    public function advance(int $nanoseconds): void
    {
        $this->now += $nanoseconds;
    }
}

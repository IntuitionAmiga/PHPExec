<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * The system's monotonic clock.
 */
final class HrtimeClock implements Clock
{
    public function nanoseconds(): int
    {
        $now = hrtime(true);

        // hrtime() only returns a float on 32-bit builds, where nanoseconds no longer fit in an int.
        return is_int($now) ? $now : throw new \RuntimeException('HrtimeClock needs a 64-bit PHP');
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1, ticks = 1);

namespace PHPExec\Tests\Fixture;

final class Ticks
{
    /**
     * Run $onTick once as a PHP tick function, from where PHP can't switch fibers.
     *
     * @param \Closure(): void $onTick
     */
    public static function once(\Closure $onTick): void
    {
        try {
            // The tick comes straight after this call, so it is inside the try.
            register_tick_function($onTick);
        } finally {
            unregister_tick_function($onTick);
        }
    }
}

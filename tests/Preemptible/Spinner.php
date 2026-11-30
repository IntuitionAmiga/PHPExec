<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests\Preemptible;

/**
 * Task code loaded through PreemptiveLoader. Its loop never calls exec, so only the preemption points
 * the loader inserts can take the CPU away from it.
 */
final class Spinner
{
    /** @param \Closure(): void $tick */
    public function spin(\Closure $tick, int $turns): void
    {
        for ($i = 0; $i < $turns; ++$i) {
            $tick();
        }
    }

    public static function sourceDirectory(): string
    {
        return __DIR__;
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests\Fixture;

/**
 * The same loop as Preemptible\Spinner, loaded normally, so it has no preemption points.
 */
final class PlainSpinner
{
    /** @param \Closure(): void $tick */
    public function spin(\Closure $tick, int $turns): void
    {
        for ($i = 0; $i < $turns; ++$i) {
            $tick();
        }
    }
}

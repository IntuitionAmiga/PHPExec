<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests\Fixture;

/**
 * Removes the test's leftover tasks when it ends. Otherwise PHP's cycle collector could unwind their
 * fibers in the middle of some later test (tests run in random order).
 */
trait ShutsDownExec
{
    protected function tearDown(): void
    {
        $this->exec->shutdown();
        parent::tearDown();
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests\Fixture;

use PHPExec\Exec;
use PHPExec\Task;

trait RunsInTask
{
    /**
     * Run $code as the only task on $exec and return what it returned.
     *
     * @template R
     * @param \Closure(): R $code
     * @return R
     */
    private static function inTask(Exec $exec, \Closure $code): mixed
    {
        $result = null;
        $exec->addTask(new Task('t'), static function () use ($code, &$result): void {
            $result = $code();
        });
        $exec->run();

        /** @var R $result */
        return $result;
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Where the scheduler gets the time from to end a task's quantum.
 */
interface Clock
{
    /** A monotonic time in nanoseconds. Only differences between readings matter. */
    public function nanoseconds(): int;
}

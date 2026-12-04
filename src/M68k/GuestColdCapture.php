<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Leaves the old CPU context before running the pre-restart capture. */
final class GuestColdCapture extends \RuntimeException
{
    public function __construct(public readonly int $entry, public readonly int $execBase)
    {
        parent::__construct('The 68k machine is entering ColdCapture');
    }
}

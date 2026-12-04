<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Unwinds an in-flight call into guest memory discarded by ColdReboot(). */
final class GuestReset extends \RuntimeException
{
    public function __construct(public readonly Memory $memory)
    {
        parent::__construct('The 68k execution context was reset');
    }
}

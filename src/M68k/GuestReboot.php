<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/**
 * @internal Unwinds the active guest before the machine is reinitialised.
 * @phpstan-import-type KickState from GuestModules
 */
final class GuestReboot extends \RuntimeException
{
    /** @var KickState|null */
    public ?array $kickData = null;
    /** @var array{cold: int, cool: int, warm: int}|null */
    public ?array $captureVectors = null;

    public function __construct(
        public readonly int $alertTimeout,
        public readonly int $alert = 0xFFFFFFFF,
        public readonly int $taskAddress = 0,
    ) {
        parent::__construct('The 68k machine is restarting');
    }
}

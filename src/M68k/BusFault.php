<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal A rejected read or write on the guest address space. */
final class BusFault extends \DomainException
{
    public const int VECTOR = 2;

    public function __construct(
        public readonly int $address,
        int $length,
        public readonly bool $writing,
    ) {
        parent::__construct(sprintf('68k access outside RAM at $%08X (%d bytes)', $address, $length));
    }
}

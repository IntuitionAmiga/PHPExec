<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal A PHP message with a caller-owned guest record. */
interface GuestMessageRecord
{
    public function guestAddress(): int;

    public function detach(): void;
}

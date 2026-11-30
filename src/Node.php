<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Anything that can sit on a NodeList: exec's struct Node, minus the link fields and ln_Type.
 */
interface Node
{
    public ?string $name { get; }

    public int $priority { get; }
}

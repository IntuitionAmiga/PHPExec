<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests\Fixture;

use PHPExec\Node;

final class TestNode implements Node
{
    public function __construct(
        public ?string $name = null,
        public int $priority = 0,
    ) {}
}

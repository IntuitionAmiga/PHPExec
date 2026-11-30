<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests\Fixture;

use PHPExec\IORequest;

/**
 * A device-specific request, like exec's IOStdReq.
 */
final class TestIORequest extends IORequest
{
    public int $length = 0;
}

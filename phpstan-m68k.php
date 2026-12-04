<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

$root = getenv('PHPEXEC_68K_ROOT');
$root = $root === false ? __DIR__ . '/../68PHPhousand' : $root;

return ['parameters' => ['scanDirectories' => [$root . '/src']]];

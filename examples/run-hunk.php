<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PHPExec\Exec;
use PHPExec\M68k\Machine;

if (!isset($argv[1]) || isset($argv[3])) {
    fwrite(STDERR, "Usage: php examples/run-hunk.php BINARY [68PHPhousand checkout]\n");
    exit(2);
}

$file = $argv[1];
$root = getenv('PHPEXEC_68K_ROOT');
$root = $argv[2] ?? ($root === false ? __DIR__ . '/../../68PHPhousand' : $root);
$exec = new Exec();
$machine = null;

try {
    $image = is_readable($file) ? file_get_contents($file) : false;
    if ($image === false) {
        throw new RuntimeException("Cannot read {$file}");
    }
    $machine = new Machine($exec, $root);
    $task = $machine->startHunk($image, basename($file));
    $exec->run();
    $status = $machine->exitCode($task) ?? throw new RuntimeException('Guest stopped making progress before returning');
} catch (Exception $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
} finally {
    $exec->shutdown();
    $serial = $machine?->serial->drain() ?? '';
    if ($serial !== '') {
        fwrite(STDOUT, $serial);
    }
}

exit($status);

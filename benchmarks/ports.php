<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use PHPExec\Exec;
use PHPExec\Message;
use PHPExec\Task;

require __DIR__ . '/../vendor/autoload.php';

$roundTrips = filter_var($argv[1] ?? '200000', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$warmup = filter_var($argv[2] ?? '10000', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if ($argc > 3 || $roundTrips === false || $warmup === false || $roundTrips > PHP_INT_MAX - $warmup) {
    fwrite(STDERR, "Usage: php benchmarks/ports.php [round_trips] [warmup_round_trips]\n");
    exit(2);
}

$total = $roundTrips + $warmup;
$exec = new Exec();
$ports = $exec->ports;
$name = 'benchmark.echo';
$elapsed = null;
try {
    $exec->addTask(new Task('server', 5), static function () use ($ports, $name, $total): void {
        $inbox = $ports->createMsgPort() ?? throw new RuntimeException('No server port');
        $inbox->name = $name;
        $ports->addPort($inbox);
        for ($i = 0; $i < $total; ++$i) {
            $ports->waitPort($inbox);
            $message = $ports->getMsg($inbox) ?? throw new RuntimeException('Missing request');
            $ports->replyMsg($message);
        }
        $ports->remPort($inbox);
        $ports->deleteMsgPort($inbox);
    });

    $exec->addTask(new Task('client'), static function () use ($ports, $name, $warmup, $total, &$elapsed): void {
        $inbox = $ports->findPort($name) ?? throw new RuntimeException('Server not ready');
        $reply = $ports->createMsgPort() ?? throw new RuntimeException('No reply port');
        $message = new Message(replyPort: $reply);
        $started = 0;
        for ($i = 0; $i < $total; ++$i) {
            if ($i === $warmup) {
                $started = hrtime(true);
            }
            $ports->putMsg($inbox, $message);
            $ports->waitPort($reply);
            if ($ports->getMsg($reply) !== $message) {
                throw new RuntimeException('Unexpected reply');
            }
        }
        $elapsed = hrtime(true) - $started;
        $ports->deleteMsgPort($reply);
    });

    $exec->run();
} finally {
    $exec->shutdown();
}

if ($elapsed === null || $elapsed <= 0) {
    throw new RuntimeException('Benchmark did not finish');
}

$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
$jit = $status === false ? [] : ($status['jit'] ?? []);
$seconds = $elapsed / 1e9;
echo json_encode([
    'workload' => 'exec_message_round_trip',
    'php' => PHP_VERSION,
    'jit_active' => $jit['on'] ?? false,
    'jit_mode' => ini_get('opcache.jit'),
    'warmup_round_trips' => $warmup,
    'round_trips' => $roundTrips,
    'seconds' => $seconds,
    'round_trips_per_second' => $roundTrips / $seconds,
    'nanoseconds_per_round_trip' => $elapsed / $roundTrips,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";

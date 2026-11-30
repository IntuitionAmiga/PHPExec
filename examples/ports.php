<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

/*
 * Two tasks talking through message ports. The server publishes a port called "upper"; the client finds
 * it by name, sends jobs and waits for each reply. Run it with: php examples/ports.php
 */

require __DIR__ . '/../vendor/autoload.php';

use PHPExec\Exec;
use PHPExec\Message;
use PHPExec\MsgPort;
use PHPExec\Task;

final class Job extends Message
{
    public ?string $result = null;

    public function __construct(
        public readonly string $text,
        ?MsgPort $replyPort = null,
    ) {
        parent::__construct(replyPort: $replyPort);
    }
}

$exec = new Exec();

$exec->addTask(new Task('server', 5), static function () use ($exec): void {
    $port = $exec->ports->createMsgPort() ?? throw new RuntimeException('No free signal');
    $port->name = 'upper';
    $exec->ports->addPort($port);
    while (true) {
        $exec->ports->waitPort($port);
        while (($job = $exec->ports->getMsg($port)) instanceof Job) {
            if ($job->text === 'quit') {
                $exec->ports->replyMsg($job);
                $exec->ports->remPort($port);
                $exec->ports->deleteMsgPort($port);

                return;
            }
            $job->result = strtoupper($job->text);
            $exec->ports->replyMsg($job);
        }
    }
});

$exec->addTask(new Task('client'), static function () use ($exec): void {
    $reply = $exec->ports->createMsgPort() ?? throw new RuntimeException('No free signal');
    foreach (['hello', 'amiga', 'quit'] as $text) {
        $server = $exec->ports->findPort('upper') ?? throw new RuntimeException('No server');
        $exec->ports->putMsg($server, $job = new Job($text, $reply));
        $exec->ports->waitPort($reply);
        $exec->ports->getMsg($reply);
        echo $job->text, ' -> ', $job->result ?? '(stopped)', "\n";
    }
    $exec->ports->deleteMsgPort($reply);
});

$exec->run();
$exec->shutdown();

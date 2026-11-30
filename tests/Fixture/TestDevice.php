<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests\Fixture;

use PHPExec\Device;
use PHPExec\Exec;
use PHPExec\IORequest;

/**
 * A device that finishes CMD_QUICK at once (quickly when allowed) and holds CMD_LATER until complete().
 */
final class TestDevice extends Device
{
    public const int CMD_QUICK = 1;
    public const int CMD_LATER = 2;
    public const int CMD_BROKEN = 3;
    public const int CMD_WAIT_THEN_FAIL = 4;

    /** @var list<IORequest> */
    public array $pending = [];

    /** @var list<IORequest> */
    public array $aborted = [];

    public int $refuseOpenWith = 0;

    public bool $throwOnOpen = false;

    /** @var (\Closure(IORequest): void)|null run by closeUnit() */
    public ?\Closure $onClose = null;

    public function __construct(
        private readonly Exec $exec,
        string $name = 'test.device',
    ) {
        parent::__construct($name);
    }

    public function openUnit(IORequest $request, int $unit, int $flags): int
    {
        if ($this->throwOnOpen) {
            $request->error = 0;
            throw new \DomainException('open failed');
        }
        if ($this->refuseOpenWith !== 0) {
            return $this->refuseOpenWith;
        }
        $request->unit = $unit;

        return parent::openUnit($request, $unit, $flags);
    }

    public function beginIO(IORequest $request): void
    {
        if ($request->command === self::CMD_BROKEN) {
            throw new \DomainException('device failed');
        }
        if ($request->command === self::CMD_WAIT_THEN_FAIL) {
            $this->exec->wait(1 << 22);
            throw new \DomainException('device failed later');
        }
        if ($request->command === self::CMD_QUICK) {
            $request->error = 7;
            if (($request->flags & IORequest::QUICK) === 0) {
                $this->exec->ports->replyMsg($request);
            }

            return;
        }
        $request->flags &= ~IORequest::QUICK;
        $this->pending[] = $request;
    }

    public function closeUnit(IORequest $request): bool
    {
        ($this->onClose ?? static function (IORequest $request): void {})($request);

        return parent::closeUnit($request);
    }

    public function abortIO(IORequest $request): void
    {
        $this->aborted[] = $request;
    }

    public function complete(IORequest $request, int $error): void
    {
        $this->pending = array_values(array_filter($this->pending, static fn(IORequest $r): bool => $r !== $request));
        $request->error = $error;
        $this->exec->ports->replyMsg($request);
    }
}

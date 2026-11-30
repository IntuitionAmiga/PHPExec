<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's struct Device: a library with DEV_BEGINIO and DEV_ABORTIO entry points, opened per request
 * and unit. A request the caller allowed to be quick (IORequest::QUICK) may be finished in beginIO()
 * without a reply; otherwise the device clears QUICK and replies it (Ports::replyMsg) when done.
 */
abstract class Device extends Library
{
    /**
     * DEV_OPEN: 0, or an error to refuse. The default counts the opener like a library open. It doesn't
     * set $request->unit; a device with units must.
     */
    public function openUnit(IORequest $request, int $unit, int $flags): int
    {
        return $this->open($this->version) === null ? IORequest::OPENFAIL : 0;
    }

    /** DEV_CLOSE: true when the device has expunged itself and should leave the system. */
    public function closeUnit(IORequest $request): bool
    {
        return $this->close();
    }

    /** DEV_BEGINIO: start the request's command. */
    abstract public function beginIO(IORequest $request): void;

    /** DEV_ABORTIO: try to finish the request early; it must still be replied. */
    abstract public function abortIO(IORequest $request): void;
}

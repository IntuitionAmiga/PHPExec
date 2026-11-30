<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's struct IORequest. Extend it for a device's own request fields (io_Length, io_Data, ...).
 * $unit, $command, $flags and $error are shared between caller and device, as in exec.
 */
class IORequest extends Message
{
    /** IOF_QUICK: the caller allows the device to complete the request without replying. */
    public const int QUICK = 1;

    /** IOERR_OPENFAIL. */
    public const int OPENFAIL = -1;

    public private(set) ?Device $device = null;

    public int $unit = 0;

    public int $command = 0;

    public int $flags = 0;

    public int $error = 0;

    /** @internal Set by Devices on open and close. */
    public function attach(?Device $device): void
    {
        $this->device = $device;
    }
}

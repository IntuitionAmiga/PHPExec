<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's device list and IO functions. A request is complete when the device finished it quickly
 * (QUICK still set), replied it, or threw from beginIO(), and when it was never started. Opening,
 * closing and removing run under Forbid(), so each may switch tasks at its closing Permit().
 */
final class Devices
{
    use LeavesOnExpunge;

    /** @var NodeList<Device> */
    private NodeList $devices;

    public function __construct(
        private readonly Exec $exec,
    ) {
        $this->devices = new NodeList();
    }

    /** exec.library AddDevice(). */
    public function addDevice(Device $device): void
    {
        $this->devices->enqueue($device);
    }

    /**
     * exec.library RemDevice(). Asks the device to expunge; true if it left the system. False if it was
     * never added, or if it is still open and the expunge waits for its last close.
     */
    public function remDevice(Device $device): bool
    {
        return $this->exec->forbidden(
            fn(): bool => $this->devices->contains($device) && self::leaveIf($this->devices, $device, $device->expunge()),
        );
    }

    /**
     * exec.library OpenDevice(). Attaches $request to the device called $name and asks it to open
     * $unit. Returns (and stores in the request) 0 or an error; on error the request has no device.
     * If openUnit() throws, the request is left with no device and whatever error the hook set. Throws,
     * changing nothing, for a request that is already open.
     */
    public function openDevice(string $name, int $unit, IORequest $request, int $flags): int
    {
        if ($request->device !== null) {
            throw new \LogicException('Request is already open; CloseDevice() it first');
        }

        return $this->exec->forbidden(function () use ($name, $unit, $request, $flags): int {
            $request->error = IORequest::OPENFAIL;
            $device = $this->devices->findName($name);
            if ($device === null) {
                return $request->error;
            }
            $request->attach($device);
            $request->unit = 0;
            $returned = false;
            try {
                $request->error = $device->openUnit($request, $unit, $flags);
                $returned = true;
            } finally {
                if (!$returned || $request->error !== 0) {
                    $request->attach(null);
                }
            }

            return $request->error;
        });
    }

    /** exec.library CloseDevice(). A request that never opened is ignored (V36). */
    public function closeDevice(IORequest $request): void
    {
        $device = $request->device;
        if ($device === null) {
            return;
        }
        $this->exec->forbidden(function () use ($device, $request): void {
            self::leaveIf($this->devices, $device, $device->closeUnit($request));
            $request->attach(null);
        });
    }

    /** exec.library DoIO(). Starts the request allowing quick IO, waits for it, returns its error. */
    public function doIO(IORequest $request): int
    {
        $this->begin($request, IORequest::QUICK);

        return $this->waitIO($request);
    }

    /** exec.library SendIO(). Starts the request without allowing quick IO and returns at once. */
    public function sendIO(IORequest $request): void
    {
        $this->begin($request, 0);
    }

    /** exec.library CheckIO(). The request if it is complete, else null. Leaves it on the reply port. */
    public function checkIO(IORequest $request): ?IORequest
    {
        return $this->isDone($request) ? $request : null;
    }

    /**
     * exec.library WaitIO(). Waits on the reply port until the request is complete, takes it off
     * the port, and returns its error.
     */
    public function waitIO(IORequest $request): int
    {
        while (!$this->isDone($request)) {
            $port = $request->replyPort ?? throw new \LogicException('Request has no reply port to wait on');
            $this->exec->wait($port->sigMask);
        }
        $request->queuedOn?->remove($request);

        return $request->error;
    }

    /**
     * exec.library AbortIO(). Asks the device to finish the request early. The device must still reply
     * it, so WaitIO() it afterwards. Throws if the request has no open device.
     */
    public function abortIO(IORequest $request): void
    {
        ($request->device ?? throw new \LogicException('Request has no open device'))->abortIO($request);
    }

    /**
     * exec.library CreateIORequest(). A request replying to $port. It is marked replied, as in exec, so
     * it counts as complete until it is used. Null without a port. $class stands in for exec's size argument:
     * a device-specific request class, whose constructor must accept the reply port as `replyPort`.
     *
     * @template R of IORequest
     * @param class-string<R> $class
     * @return R|null
     */
    public function createIORequest(?MsgPort $port, string $class = IORequest::class): ?IORequest
    {
        if ($port === null) {
            return null;
        }
        $request = new $class(replyPort: $port);
        $request->mark(MessageState::Replied);

        return $request;
    }

    /**
     * Start IO. Unlike exec, which leaves this to each device, the request is marked in progress here, so
     * CheckIO can't mistake a reused, already-replied request for a finished one. If the device throws,
     * the request counts as finished, so nobody waits for it forever.
     */
    private function begin(IORequest $request, int $flags): void
    {
        $device = $request->device ?? throw new \LogicException('Request has no open device');
        if ($request->queuedOn !== null) {
            throw new \LogicException('Request is still on a port');
        }
        $request->flags = $flags;
        $request->mark(MessageState::Queued);
        try {
            $device->beginIO($request);
        } catch (\Throwable $e) {
            $request->mark(MessageState::Free);
            $port = $request->replyPort;
            if ($port?->action === PortAction::Signal && $port->sigTask !== null && !$port->sigTask->isForeignTo($this->exec)) {
                // Someone may already be asleep in WaitIO() on this request: let them see it's over.
                $this->exec->signal($port->sigTask, $port->sigMask);
            }
            throw $e;
        }
    }

    /** Done unless it is in progress: started, not finished quickly, and not replied yet. */
    private function isDone(IORequest $request): bool
    {
        return ($request->flags & IORequest::QUICK) !== 0 || $request->state !== MessageState::Queued;
    }
}

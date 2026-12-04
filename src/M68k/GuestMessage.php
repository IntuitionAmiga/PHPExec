<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use PHPExec\Message;
use PHPExec\MsgPort;

/** An Exec message whose bytes after the 68k Message header travel with it. */
final class GuestMessage extends Message implements GuestMessageRecord
{
    use GuestMessageStorage {
        detach as private detachStorage;
    }

    /** @internal */
    public const int HEADER_SIZE = 20;

    public string $payload {
        get => $this->memory?->read($this->address + self::HEADER_SIZE, $this->payloadLength) ?? $this->payload;
        set {
            if (strlen($value) !== $this->payloadLength) {
                throw new \LengthException('A 68k message payload must retain its original size');
            }
            $this->payload = $value;
            $this->memory?->write($this->address + self::HEADER_SIZE, $value);
        }
    }

    private readonly int $payloadLength;

    /** @internal */
    public function __construct(
        ?Memory $memory,
        public readonly int $address,
        string $payload,
        ?string $name,
        int $priority,
        ?MsgPort $replyPort,
    ) {
        parent::__construct($name, $priority, $replyPort);
        $this->memory = $memory;
        $this->payloadLength = strlen($payload);
        $this->payload = $payload;
    }

    /** @internal Detach a message the guest reclaimed or left behind on exit. */
    public function detach(): void
    {
        $payload = $this->payload;
        $this->detachStorage();
        $this->payload = $payload;
    }
}

<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use PHPExec\Exec;

/** The host endpoint of the guest Exec serial port. */
final class SerialPort
{
    public private(set) int $baud = 0;
    public private(set) int $elapsedMilliseconds = 0;

    /** @var \SplQueue<int<0, 255>> */
    private readonly \SplQueue $input;
    private string $output = '';
    private bool $debugging = false;
    private int $receivedFrame = 0;

    /** @internal Use the serial port provided by Machine. */
    public function __construct(private readonly Exec $exec)
    {
        $this->input = new \SplQueue();
    }

    /** Queue bytes for the guest to receive. */
    public function feed(string $bytes): void
    {
        $length = strlen($bytes);
        for ($index = 0; $index < $length; ++$index) {
            $this->input->enqueue(ord($bytes[$index]));
        }
        if ($length !== 0) {
            $this->exec->wakeForEvent($this);
        }
    }

    /** Return and clear the bytes the guest has sent. */
    public function drain(): string
    {
        $bytes = $this->output;
        $this->output = '';

        return $bytes;
    }

    /** Advance the serial device's clock so a waiting debugger can process its timeouts. */
    public function advanceTime(int $milliseconds): void
    {
        if ($milliseconds < 0 || $milliseconds > PHP_INT_MAX - $this->elapsedMilliseconds - 20_000) {
            throw new \ValueError('Invalid elapsed serial time');
        }
        $this->elapsedMilliseconds += $milliseconds;
        if ($milliseconds !== 0 && $this->debugging) {
            $this->exec->wakeForEvent($this);
        }
    }

    /** @internal exec.library RawIOInit(). */
    public function initialise(): void
    {
        $this->baud = 9600;
    }

    /** @internal Reset the guest UART while preserving output already sent to the host. */
    public function reset(): void
    {
        while (!$this->input->isEmpty()) {
            $this->input->dequeue();
        }
        $this->baud = 0;
        $this->debugging = false;
        $this->receivedFrame = 0;
    }

    /** @internal exec.library RawMayGetChar(). */
    public function mayRead(): int
    {
        return $this->debugging || $this->input->isEmpty() ? -1 : $this->receiveByte() & 0x7F;
    }

    /** @internal Status for an empty poll of the immediate host serial endpoint. */
    public function idleReadStatus(): int
    {
        return 0x3800 | $this->receivedFrame; // Idle receive line and empty transmitter.
    }

    /**
     * @internal Transmit one byte to the host.
     * @param int<0, 255> $byte
     */
    public function write(int $byte): void
    {
        $this->output .= chr($byte);
    }

    /** @internal Reserve the serial input for one debugger session. */
    public function openDebugger(): void
    {
        if ($this->debugging) {
            throw new \LogicException('The guest serial debugger is already active');
        }
        $this->debugging = true;
        $this->initialise();
    }

    /** @internal */
    public function closeDebugger(): void
    {
        $this->debugging = false;
        if (!$this->input->isEmpty()) {
            $this->exec->wakeForEvent($this);
        }
    }

    /**
     * @internal Read the full byte for a binary debugger frame.
     * @return int<0, 255>|null
     */
    public function receiveDebuggerByte(int $deadline): ?int
    {
        while ($this->input->isEmpty()) {
            if ($this->elapsedMilliseconds >= $deadline) {
                return null;
            }
            $this->exec->waitForEvent($this);
        }

        return $this->receiveByte();
    }

    /** @return int<0, 255> */
    private function receiveByte(): int
    {
        $byte = $this->input->dequeue();
        $this->receivedFrame = 0x100 | $byte;

        return $byte;
    }

    /** @internal Transmit debugger frames without text conversion or flow control. */
    public function transmitDebuggerBytes(string $bytes): void
    {
        $this->output .= $bytes;
    }
}

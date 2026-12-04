<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal The guest debugger's serial protocol and saved register frame. */
final class GuestDebugger
{
    private const array SAVED_REGISTERS = [
        'd0', 'd1', 'd2', 'd3', 'd4', 'd5', 'd6', 'd7', 'a0', 'a1', 'a2', 'a3', 'a4', 'a5', 'a6',
    ];
    private const int FRAME_SIZE = 88;
    private const int FRAME_REGISTERS = 16;
    private const int FRAME_STATUS = 80;
    private const int TIMEOUT = 2000;
    private const int HEARTBEATS = 10;

    public readonly int $frame;

    /** @param array<string, int> $registers */
    public function __construct(
        private readonly Memory $memory,
        private readonly SerialPort $serial,
        private readonly int $stackTop,
        int $vectorBase,
        array $registers,
        bool $fromTrace,
        private readonly string $prompt = 'SAD?',
    ) {
        $sp = $registers['a7'] ?? 0;
        $high = $registers['sr'] ?? 0;
        $status = $high << 8 | ($registers['ccr'] ?? 0);
        $userStack = ($high & GuestSupervisor::SUPERVISOR) === 0
            ? $sp + ($fromTrace ? 0 : 4)
            : ($registers['usp'] ?? 0);
        $returnAddress = $fromTrace ? ($registers['pc'] ?? 0) : $memory->readLong($sp);
        $saved = array_map(static fn(string $name): int => $registers[$name] ?? 0, self::SAVED_REGISTERS);
        $this->frame = $stackTop - self::FRAME_SIZE;
        $this->memory->write(
            $this->frame,
            pack('N*', $vectorBase, $memory->readWord(GuestExec::SYS_BASE + 0x128), GuestExec::SYS_BASE, $userStack, ...$saved)
            . $this->prompt
            . pack('nNn', $status, $returnAddress, $fromTrace ? 0x24 : 0x20),
        );
    }

    /** @param array<string, int> $registers */
    public function prepareCall(array &$registers): void
    {
        $registers['sr'] = (($registers['sr'] ?? 0) | GuestSupervisor::SUPERVISOR) & ~GuestSupervisor::TRACE;
        $registers['usp'] = $this->memory->readLong($this->frame + 12);
        $registers['a7'] = $this->frame;
        $registers['a4'] = $this->memory->readLong($this->frame);
        $registers['a5'] = $this->frame;
        $registers['a6'] = GuestExec::SYS_BASE;
    }

    /** @param array<string, int> $registers */
    public function restore(array &$registers): void
    {
        foreach (self::SAVED_REGISTERS as $index => $name) {
            $registers[$name] = $this->memory->readLong($this->frame + self::FRAME_REGISTERS + 4 * $index);
        }
        $status = $this->memory->readWord($this->frame + self::FRAME_STATUS);
        $registers['sr'] = $status >> 8;
        $registers['ccr'] = $status & 0xFF;
        $registers['pc'] = $this->memory->readLong($this->frame + self::FRAME_STATUS + 2);
        $registers['usp'] = $this->memory->readLong($this->frame + 12);
        $registers['ssp'] = $this->stackTop;
        $registers['a7'] = ($registers['sr'] & GuestSupervisor::SUPERVISOR) !== 0
            ? $this->stackTop
            : $registers['usp'];
    }

    /** @return array{command: 1|2|3|7|10|11|12|13|14|16, first: int, second: int}|null A command that invokes a guest routine. */
    public function nextAction(): ?array
    {
        while (($command = $this->waitCommand()) !== null) {
            try {
                switch ($command) {
                    case 1:
                    case 2:
                    case 3:
                        $address = $this->readLong();
                        $data = $this->readBytes(1 << ($command - 1));
                        $this->ack($command);
                        $this->memory->write($address, $data);

                        return ['command' => $command, 'first' => $address, 'second' => 0];
                    case 4:
                    case 5:
                    case 6:
                        $address = $this->readLong();
                        $this->ack($command);
                        $this->done($command, $this->memory->read($address, 1 << ($command - 4)));
                        break;
                    case 7:
                    case 0x0A:
                    case 0x0B:
                        $first = $this->readLong();
                        $second = $command === 0x0A ? $this->readLong() : 0;
                        $this->ack($command);

                        return ['command' => $command, 'first' => $first, 'second' => $second];
                    case 8:
                        if ($this->readLong() === 0) {
                            $this->ack($command);

                            return null;
                        }
                        break;
                    case 9:
                        $this->ack($command);
                        $this->done($command, pack('N', $this->frame));
                        break;
                    case 0x0C:
                    case 0x0D:
                        return ['command' => $command, 'first' => $this->setTrace($command), 'second' => 0];
                    case 0x0E:
                        return ['command' => $command, 'first' => $this->transferArray($command), 'second' => 0];
                    case 0x0F:
                        $this->transferArray($command);
                        break;
                    case 0x10:
                        if ($this->readLong() === 0xFFFFFFFF) {
                            $this->ack($command);

                            return ['command' => $command, 'first' => 0, 'second' => 0];
                        }
                        break;
                }
            } catch (\UnderflowException) {
                // An incomplete command times out back to the prompt.
            }
        }

        return null;
    }

    /** @return int<1, 255>|null */
    private function waitCommand(): ?int
    {
        $this->serial->transmitDebuggerBytes($this->prompt);
        $deadline = $this->serial->elapsedMilliseconds + self::TIMEOUT;
        $missed = 0;
        while ($missed < self::HEARTBEATS) {
            $marker = $this->serial->receiveDebuggerByte($deadline);
            if ($marker === null) {
                ++$missed;
                if ($missed < self::HEARTBEATS) {
                    $this->serial->transmitDebuggerBytes($this->prompt);
                    $deadline += self::TIMEOUT;
                }

                continue;
            }
            if ($marker === 0x1B) {
                return null;
            }
            $deadline = $this->serial->elapsedMilliseconds + self::TIMEOUT;
            if ($marker !== 0xAF) {
                continue;
            }
            $command = $this->serial->receiveDebuggerByte($deadline);
            $deadline = $this->serial->elapsedMilliseconds + self::TIMEOUT;
            if ($command === null) {
                continue;
            }
            if ($command !== 0) {
                return $command;
            }
            $missed = 0;
        }

        return null;
    }

    /** @param 14|15 $command */
    private function transferArray(int $command): int
    {
        $address = $this->readLong();
        $length = $this->readLong();
        $this->ack($command);
        if ($command === 0x0E) {
            for ($offset = 0; $offset < $length; ++$offset) {
                $this->memory->writeByte($address, $this->readByte());
                $address = ($address + 1) & 0xFFFFFFFF;
            }

            return $address;
        }
        $this->done($command, $this->memory->read($address, $length));

        return $address;
    }

    /** @param 12|13 $command */
    private function setTrace(int $command): int
    {
        $address = $this->memory->readLong($this->frame) + 36;
        $status = $this->memory->readWord($this->frame + self::FRAME_STATUS);
        $enable = $command === 0x0C;
        $vector = $enable ? $this->memory->readLong($address) : $this->readLong();
        $this->ack($command);
        $this->memory->writeLong($address, $enable ? GuestExec::DEBUG_TRACE_PC : $vector);
        $trace = GuestSupervisor::TRACE << 8;
        $this->memory->writeWord($this->frame + self::FRAME_STATUS, $enable ? $status | $trace : $status & ~$trace);
        return $vector;
    }

    private function readLong(): int
    {
        $value = 0;
        for ($byte = 0; $byte < 4; ++$byte) {
            $value = ($value << 8) | $this->readByte();
        }

        return $value;
    }

    private function readBytes(int $length): string
    {
        $bytes = '';
        for ($byte = 0; $byte < $length; ++$byte) {
            $bytes .= chr($this->readByte());
        }

        return $bytes;
    }

    /** @return int<0, 255> */
    private function readByte(): int
    {
        return $this->serial->receiveDebuggerByte($this->serial->elapsedMilliseconds + self::TIMEOUT)
            ?? throw new \UnderflowException('Timed out waiting for a debugger command byte');
    }

    /** @param int<0, 255> $command */
    private function ack(int $command): void
    {
        $this->serial->transmitDebuggerBytes("\0" . chr($command));
    }

    /** @param int<0, 255> $command */
    public function done(int $command, string $data = ''): void
    {
        $this->serial->transmitDebuggerBytes("\x1F" . chr($command) . $data);
    }
}

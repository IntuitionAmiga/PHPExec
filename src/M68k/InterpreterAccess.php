<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use ABadCafe\G8PHPhousand\Device\IBusAccessible;

/** @internal The interpreter's generated handlers keep this endpoint across guest restarts. */
class InterpreterAccess implements IBusAccessible
{
    public function __construct(public InterpreterBus $memory) {}

    public function getName(): string
    {
        return $this->memory->getName();
    }

    public function peekInstructionWord(int $address): ?int
    {
        return $this->memory->peekInstructionWord($address);
    }

    public function getInstructionVersion(int $address): int
    {
        return $this->memory->getInstructionVersion($address);
    }

    public function softReset(): self
    {
        $this->memory->softReset();

        return $this;
    }

    public function hardReset(): self
    {
        $this->memory->hardReset();

        return $this;
    }

    public function readByte(int $address): int
    {
        return $this->memory->readByte($address);
    }

    public function readWord(int $address): int
    {
        return $this->memory->readWord($address);
    }

    public function readLong(int $address): int
    {
        return $this->memory->readLong($address);
    }

    public function writeByte(int $address, int $value): void
    {
        $this->memory->writeByte($address, $value);
    }

    public function writeWord(int $address, int $value): void
    {
        $this->memory->writeWord($address, $value);
    }

    public function writeLong(int $address, int $value): void
    {
        $this->memory->writeLong($address, $value);
    }
}

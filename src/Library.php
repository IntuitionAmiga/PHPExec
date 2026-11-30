<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's struct Library. The open/close/expunge hooks are the library's own LIB_OPEN/CLOSE/EXPUNGE
 * entry points; their defaults follow the standard exec protocol (open count plus delayed expunge).
 * Extend the class to give a library its functions or a different protocol.
 */
class Library implements Node
{
    public protected(set) int $openCnt = 0;

    /** LIBF_DELEXP: expunge as soon as the last opener closes. */
    public protected(set) bool $delayedExpunge = false;

    public function __construct(
        public readonly string $name,
        public readonly int $version = 0,
        public readonly int $revision = 0,
        public int $priority = 0,
    ) {}

    /** LIB_OPEN: returns the base to hand the opener, or null to refuse. */
    public function open(int $version): ?Library
    {
        ++$this->openCnt;
        $this->delayedExpunge = false;

        return $this;
    }

    /** LIB_CLOSE: true when the library has expunged itself and should leave the system. Throws if not open. */
    public function close(): bool
    {
        if ($this->openCnt === 0) {
            throw new \LogicException("{$this->name} closed more times than opened");
        }

        return --$this->openCnt === 0 && $this->delayedExpunge && $this->expunge();
    }

    /** LIB_EXPUNGE: true to leave the system now; while open, defer until the last close. */
    public function expunge(): bool
    {
        if ($this->openCnt > 0) {
            $this->delayedExpunge = true;

            return false;
        }

        return true;
    }
}

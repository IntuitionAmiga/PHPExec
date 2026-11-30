<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's library list. A library's open/close/expunge hooks and the list update after them run under
 * Forbid(), so no other task sees the library half gone, and each such call may switch tasks at its
 * closing Permit(). Loading from disk is ramlib's job, not exec's.
 */
final class Libraries
{
    use LeavesOnExpunge;

    /** @var NodeList<Library> */
    private NodeList $libraries;

    public function __construct(
        private readonly Exec $exec,
    ) {
        $this->libraries = new NodeList();
    }

    /** exec.library AddLibrary(). (The checksum it also computes is layout, not ported.) */
    public function addLibrary(Library $library): void
    {
        $this->libraries->enqueue($library);
    }

    /**
     * exec.library RemLibrary(). Asks the library to expunge; true if it left the system. False if it was
     * never added, or if it is still open and the expunge waits for its last close.
     */
    public function remLibrary(Library $library): bool
    {
        return $this->exec->forbidden(
            fn(): bool => $this->libraries->contains($library) && self::leaveIf($this->libraries, $library, $library->expunge()),
        );
    }

    /**
     * exec.library OpenLibrary(). Finds the first library called $name and, if its version is at least
     * $version, returns what its open entry hands back; otherwise null. OldOpenLibrary is this with
     * version 0.
     */
    public function openLibrary(string $name, int $version = 0): ?Library
    {
        return $this->exec->forbidden(function () use ($name, $version): ?Library {
            $library = $this->libraries->findName($name);

            return $library !== null && $library->version >= $version ? $library->open($version) : null;
        });
    }

    /** exec.library OldOpenLibrary(). */
    public function oldOpenLibrary(string $name): ?Library
    {
        return $this->openLibrary($name);
    }

    /** exec.library CloseLibrary(). Null is allowed (V36). Closing more often than opened throws. */
    public function closeLibrary(?Library $library): void
    {
        if ($library !== null) {
            $this->exec->forbidden(fn(): bool => self::leaveIf($this->libraries, $library, $library->close()));
        }
    }
}

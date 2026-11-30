<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's struct Resident (a ROMTag): a module the system initialises at a given start class.
 * The init closure is RT_INIT; it is called with the Exec (standing in for SysBase) and returns the
 * object it made (usually a library) or null.
 */
final class Resident implements Node
{
    public const int COLDSTART = 1 << 0;
    public const int SINGLETASK = 1 << 1;
    public const int AFTERDOS = 1 << 2;
    public const int AUTOINIT = 1 << 7;

    /**
     * @param (\Closure(Exec): mixed)|null $init
     */
    public function __construct(
        public readonly string $name,
        public readonly int $version,
        public readonly int $priority,
        public readonly int $flags,
        public readonly ?\Closure $init = null,
    ) {}
}

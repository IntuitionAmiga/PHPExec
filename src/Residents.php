<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's resident modules (ExecBase->ResModules), kept in priority order.
 */
final class Residents
{
    /** @var NodeList<Resident> */
    private NodeList $modules;

    public function __construct(
        private readonly Exec $exec,
    ) {
        $this->modules = new NodeList();
    }

    /**
     * Make $resident known. Exec builds ResModules by scanning ROM and KickTags at boot; this stands in
     * for that scan.
     */
    public function addResident(Resident $resident): void
    {
        $this->modules->enqueue($resident);
    }

    /** exec.library FindResident(). */
    public function findResident(string $name): ?Resident
    {
        return $this->modules->findName($name);
    }

    /**
     * exec.library InitResident(). Runs the module's init code and returns what it made.
     * RTF_AUTOINIT builds a library from jump-table and struct tables, which is layout, so a module
     * with that flag throws. Exec's segList argument only matters for modules loaded from disk, so it is not
     * ported either.
     */
    public function initResident(Resident $resident): mixed
    {
        if (($resident->flags & Resident::AUTOINIT) !== 0) {
            throw new \LogicException("{$resident->name}: RTF_AUTOINIT is not supported");
        }

        return $resident->init === null ? null : ($resident->init)($this->exec);
    }

    /**
     * exec.library InitCode(). Initialises, in priority order, every module whose flags
     * include $startClass and whose version is at least $version. A module that throws stops the
     * rest.
     */
    public function initCode(int $startClass, int $version): void
    {
        foreach ($this->modules->toArray() as $resident) {
            if (($resident->flags & $startClass) !== 0 && $resident->version >= $version) {
                $this->initResident($resident);
            }
        }
    }
}

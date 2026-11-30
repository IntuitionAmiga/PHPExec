<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Exec;
use PHPExec\Library;
use PHPExec\Resident;
use PHPExec\Residents;
use PHPExec\Tests\Fixture\ShutsDownExec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Residents::class)]
#[CoversClass(Resident::class)]
final class ResidentsTest extends TestCase
{
    use ShutsDownExec;

    private Exec $exec;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->exec = new Exec();
    }

    public function testFindResidentFindsAModuleByName(): void
    {
        $module = $this->module('a.library', 40, 0, Resident::COLDSTART);
        $this->exec->residents->addResident($module);

        self::assertSame($module, $this->exec->residents->findResident('a.library'));
        self::assertNull($this->exec->residents->findResident('b.library'));
    }

    public function testInitResidentRunsTheInitCodeAndReturnsItsResult(): void
    {
        $library = new Library('made.library');
        $module = new Resident('made.library', 40, 0, 0, static fn(Exec $exec): Library => $library);

        self::assertSame($library, $this->exec->residents->initResident($module));
    }

    public function testInitCodeInitialisesMatchingModulesInPriorityOrder(): void
    {
        foreach ([
            $this->module('late', 40, -10, Resident::COLDSTART),
            $this->module('early', 40, 100, Resident::COLDSTART),
            $this->module('too old', 36, 50, Resident::COLDSTART),
            $this->module('after dos', 40, 0, Resident::AFTERDOS),
            $this->module('both', 40, 10, Resident::COLDSTART | Resident::AFTERDOS),
        ] as $module) {
            $this->exec->residents->addResident($module);
        }

        $this->exec->residents->initCode(Resident::COLDSTART, 37);

        self::assertSame(['early', 'both', 'late'], $this->log);
    }

    public function testAutoInitModulesAreNotSupported(): void
    {
        $this->expectException(\LogicException::class);
        $this->exec->residents->initResident(new Resident('auto.library', 40, 0, Resident::AUTOINIT));
    }

    private function module(string $name, int $version, int $priority, int $flags): Resident
    {
        return new Resident($name, $version, $priority, $flags, function () use ($name): null {
            $this->log[] = $name;

            return null;
        });
    }
}

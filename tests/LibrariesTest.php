<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Exec;
use PHPExec\Libraries;
use PHPExec\Library;
use PHPExec\Resources;
use PHPExec\Task;
use PHPExec\Tests\Fixture\TestNode;
use PHPExec\Tests\Fixture\ShutsDownExec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Libraries::class)]
#[CoversClass(Library::class)]
#[CoversClass(Resources::class)]
final class LibrariesTest extends TestCase
{
    use ShutsDownExec;

    private Exec $exec;

    private Libraries $libs;

    protected function setUp(): void
    {
        $this->exec = new Exec();
        $this->libs = $this->exec->libraries;
    }

    public function testOpenLibraryOpensAnInstalledLibraryOfAtLeastTheRequestedVersion(): void
    {
        $lib = new Library('test.library', 40);
        $this->libs->addLibrary($lib);

        self::assertSame($lib, $this->libs->openLibrary('test.library', 39));
        self::assertSame($lib, $this->libs->oldOpenLibrary('test.library'));
        self::assertSame(2, $lib->openCnt);
        self::assertNull($this->libs->openLibrary('test.library', 41));
        self::assertNull($this->libs->openLibrary('missing.library'));
        self::assertSame(2, $lib->openCnt);
    }

    public function testOpenLibraryFindsTheHighestPriorityLibraryOfThatName(): void
    {
        $low = new Library('dup.library', priority: -5);
        $high = new Library('dup.library', priority: 5);
        $this->libs->addLibrary($low);
        $this->libs->addLibrary($high);

        self::assertSame($high, $this->libs->openLibrary('dup.library'));
    }

    public function testALibraryMayRefuseToOpen(): void
    {
        $this->libs->addLibrary(new class ('shy.library') extends Library {
            public function open(int $version): ?Library
            {
                return null;
            }
        });

        self::assertNull($this->libs->openLibrary('shy.library'));
    }

    public function testCloseLibraryUndoesAnOpenAndIgnoresNull(): void
    {
        $lib = new Library('test.library');
        $this->libs->addLibrary($lib);
        $this->libs->openLibrary('test.library');

        $this->libs->closeLibrary($lib);
        $this->libs->closeLibrary(null);

        self::assertSame(0, $lib->openCnt);
    }

    public function testClosingALibraryThatIsNotOpenThrows(): void
    {
        $lib = new Library('test.library');
        $this->libs->addLibrary($lib);

        $this->expectException(\LogicException::class);
        $this->libs->closeLibrary($lib);
    }

    public function testRemLibraryOfAClosedLibraryRemovesIt(): void
    {
        $lib = new Library('test.library');
        $this->libs->addLibrary($lib);

        self::assertTrue($this->libs->remLibrary($lib));
        self::assertNull($this->libs->openLibrary('test.library'));
    }

    public function testRemLibraryOfAnOpenLibraryIsDelayedUntilTheLastClose(): void
    {
        $lib = new Library('test.library');
        $this->libs->addLibrary($lib);
        $this->libs->openLibrary('test.library');

        self::assertFalse($this->libs->remLibrary($lib));
        self::assertTrue($lib->delayedExpunge);
        $this->libs->closeLibrary($lib);

        self::assertNull($this->libs->openLibrary('test.library'));
    }

    public function testOpeningAgainCancelsADelayedExpunge(): void
    {
        $lib = new Library('test.library');
        $this->libs->addLibrary($lib);
        $this->libs->openLibrary('test.library');
        $this->libs->remLibrary($lib);

        $this->libs->openLibrary('test.library');
        $this->libs->closeLibrary($lib);
        $this->libs->closeLibrary($lib);

        self::assertFalse($lib->delayedExpunge);
        self::assertSame($lib, $this->libs->openLibrary('test.library'));
    }

    public function testExpungeAndLeavingTheListHappenWithoutAnotherTaskGettingIn(): void
    {
        $opened = 'not tried';
        $lib = new class ('racy.library') extends Library {
            /** @var (\Closure(): void)|null */
            public ?\Closure $onExpunge = null;

            public function expunge(): bool
            {
                ($this->onExpunge ?? static function (): void {})();

                return parent::expunge();
            }
        };
        $lib->onExpunge = function () use (&$opened): void {
            $this->exec->addTask(new Task('reopener', 10), function () use (&$opened): void {
                $opened = $this->libs->openLibrary('racy.library') === null ? 'gone' : 'opened';
            });
        };
        $this->libs->addLibrary($lib);

        $this->exec->addTask(new Task('remover'), function () use ($lib): void {
            $this->libs->remLibrary($lib);
        });
        $this->exec->run();

        self::assertSame('gone', $opened);
        self::assertSame(0, $lib->openCnt);
    }

    public function testRemLibraryOfALibraryThatWasNeverAddedReportsNothingRemoved(): void
    {
        self::assertFalse($this->libs->remLibrary(new Library('stray.library')));
    }

    public function testResourcesAreFoundByNameWithoutOpening(): void
    {
        $resource = new TestNode('battclock.resource', 0);
        $this->exec->resources->addResource($resource);

        self::assertSame($resource, $this->exec->resources->openResource('battclock.resource'));
        $this->exec->resources->remResource($resource);
        self::assertNull($this->exec->resources->openResource('battclock.resource'));
    }
}

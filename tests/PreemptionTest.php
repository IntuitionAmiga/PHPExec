<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Exec;
use PHPExec\PreemptiveLoader;
use PHPExec\Task;
use PHPExec\Tests\Fixture\FakeClock;
use PHPExec\Tests\Fixture\PlainSpinner;
use PHPExec\Tests\Fixture\ShutsDownExec;
use PHPExec\Tests\Preemptible\Spinner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(PreemptiveLoader::class)]
final class PreemptionTest extends TestCase
{
    use ShutsDownExec;

    private const int MS = 1_000_000;

    private FakeClock $clock;

    private Exec $exec;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->exec = new Exec($this->clock, 3 * self::MS);
    }

    public function testALoopWithNoExecCallsIsPreemptedWhenItsQuantumRunsOut(): void
    {
        $this->spinning('A', new Spinner()->spin(...));
        $this->spinning('B', new Spinner()->spin(...));

        $this->exec->run();

        self::assertSame(['A', 'A', 'A', 'B', 'B', 'B', 'A', 'A', 'A', 'B', 'B', 'B'], $this->log);
    }

    public function testTheSameLoopLoadedNormallyRunsToTheEnd(): void
    {
        $this->spinning('A', new PlainSpinner()->spin(...));
        $this->spinning('B', new PlainSpinner()->spin(...));

        $this->exec->run();

        self::assertSame(['A', 'A', 'A', 'A', 'A', 'A', 'B', 'B', 'B', 'B', 'B', 'B'], $this->log);
    }

    public function testAnInstrumentedClassStillSeesItsOwnDirectory(): void
    {
        $loaded = new \ReflectionClass(Spinner::class)->getFileName();

        self::assertSame(realpath(__DIR__ . '/Preemptible'), Spinner::sourceDirectory());
        self::assertIsString($loaded);
        self::assertMatchesRegularExpression('#^' . preg_quote((string) realpath(sys_get_temp_dir()), '#') . '/phpexec-preemptive-\d+/#', $loaded);
    }

    public function testClassesOutsideTheConfiguredNamespacesLoadAsUsual(): void
    {
        self::assertSame(
            realpath(__DIR__ . '/Fixture/PlainSpinner.php'),
            new \ReflectionClass(PlainSpinner::class)->getFileName(),
        );
    }

    public function testACacheDirectoryOthersCanWriteToIsRefused(): void
    {
        $directory = sys_get_temp_dir() . '/phpexec-preemptive-unsafe-' . getmypid();
        mkdir($directory);
        chmod($directory, 0o777);

        try {
            $this->expectException(\RuntimeException::class);
            PreemptiveLoader::register(['Nothing\\'], $directory);
        } finally {
            rmdir($directory);
        }
    }

    public function testACacheDirectoryThatIsASymbolicLinkIsRefused(): void
    {
        $directory = sys_get_temp_dir() . '/phpexec-preemptive-link-' . getmypid();
        mkdir($directory . '/private', 0o700, true);
        symlink($directory . '/private', $directory . '/link');

        try {
            $this->expectExceptionMessage('it is a symbolic link');
            PreemptiveLoader::register(['Nothing\\'], $directory . '/link');
        } finally {
            self::remove($directory);
        }
    }

    #[TestWith([0o777, true])]
    #[TestWith([0o775, false])]
    #[TestWith([0o1777, false])]
    #[TestWith([0o755, false])]
    public function testACacheDirectoryIsRefusedUnderAParentEveryoneCanWriteToUnlessItIsSticky(int $mode, bool $refused): void
    {
        $parent = sys_get_temp_dir() . '/phpexec-preemptive-parent-' . getmypid();
        mkdir($parent);
        chmod($parent, $mode);

        $refusal = null;
        $loaders = spl_autoload_functions();
        try {
            PreemptiveLoader::register(['Nothing\\'], $parent . '/cache');
        } catch (\RuntimeException $e) {
            $refusal = $e->getMessage();
        } finally {
            foreach (spl_autoload_functions() as $loader) {
                if (!in_array($loader, $loaders, true)) {
                    spl_autoload_unregister($loader);
                }
            }
            self::remove($parent);
        }

        self::assertSame(
            $refused ? "Refusing cache directory {$parent}/cache: {$parent} isn't owned by this user or root, or everyone can write to it" : null,
            $refusal,
        );
    }

    public function testTheCacheDirectoryIsCheckedAgainBeforeEachLoad(): void
    {
        $directory = sys_get_temp_dir() . '/phpexec-preemptive-recheck-' . getmypid();
        $script = sprintf(
            'require %1$s; PHPExec\PreemptiveLoader::register(["PHPExec\\\\Tests\\\\Fixture"], %2$s); chmod(%2$s, 0777);'
                . ' try { new PHPExec\Tests\Fixture\PlainSpinner(); } catch (RuntimeException $e) { echo $e->getMessage(); }',
            var_export(__DIR__ . '/../vendor/autoload.php', true),
            var_export($directory, true),
        );

        try {
            $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1');
        } finally {
            self::remove($directory);
        }

        self::assertIsString($output);
        self::assertStringContainsString('others can write to it', $output);
    }

    #[TestWith(['PHPExec'])]
    #[TestWith(['phpexec\\'])]
    #[TestWith(['PhpParser\\'])]
    #[TestWith(['PhpParser\\Node\\'])]
    public function testExecAndItsParserCannotBeInstrumented(string $namespace): void
    {
        $this->expectExceptionObject(new \LogicException("Cannot instrument {$namespace}: PreemptiveLoader itself depends on it"));
        PreemptiveLoader::register([$namespace]);
    }

    public function testRegisteringBeforeComposersAutoloaderIsAnError(): void
    {
        $script = sprintf(
            'require %s; require %s; try { PHPExec\PreemptiveLoader::register(["App\\\\"]); } catch (LogicException $e) { echo $e->getMessage(); }',
            var_export(__DIR__ . '/../src/Instrumenter.php', true),
            var_export(__DIR__ . '/../src/PreemptiveLoader.php', true),
        );
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1');

        self::assertIsString($output);
        self::assertStringContainsString("after Composer's autoloader", $output);
    }

    public function testANamespaceIsMatchedWholeEvenWithoutATrailingSeparator(): void
    {
        $directory = sys_get_temp_dir() . '/phpexec-preemptive-prefix-' . getmypid();
        $script = sprintf(
            'require %s; PHPExec\PreemptiveLoader::register(["PHPExec\\\\Tests\\\\Fix"], %s); echo new ReflectionClass(PHPExec\Tests\Fixture\PlainSpinner::class)->getFileName();',
            var_export(__DIR__ . '/../vendor/autoload.php', true),
            var_export($directory, true),
        );

        try {
            $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1');
        } finally {
            self::remove($directory);
        }

        self::assertSame(realpath(__DIR__ . '/Fixture/PlainSpinner.php'), $output);
    }

    public function testANewCopyOfAFileReplacesItsOlderCopies(): void
    {
        $directory = sys_get_temp_dir() . '/phpexec-preemptive-prune[*]-' . getmypid();
        mkdir($directory, 0o700);

        try {
            [$first] = self::cache('/src/a.php', '<?php echo 1;', $directory);
            [$other] = self::cache('/src/b.php', '<?php echo 1;', $directory);
            [$second, $written] = self::cache('/src/a.php', '<?php echo 2;', $directory);
            [, $again] = self::cache('/src/a.php', '<?php echo 2;', $directory);
            self::prune($directory, '/src/a.php', $second);
            $files = scandir($directory);
        } finally {
            self::remove($directory);
        }

        self::assertNotSame($first, $second);
        self::assertTrue($written);
        self::assertFalse($again);
        self::assertEqualsCanonicalizing(['.', '..', '.lock', basename($other), basename($second)], $files);
    }

    public function testOlderCopiesStayWhileAnotherLoaderIsBusyInTheCache(): void
    {
        $directory = sys_get_temp_dir() . '/phpexec-preemptive-busy-' . getmypid();
        mkdir($directory, 0o700);
        $loader = fopen($directory . '/.lock', 'c');
        if ($loader === false) {
            self::fail('no lock file');
        }

        try {
            [$first] = self::cache('/src/a.php', '<?php echo 1;', $directory);
            [$second] = self::cache('/src/a.php', '<?php echo 2;', $directory);
            flock($loader, LOCK_SH);
            self::prune($directory, '/src/a.php', $second);
            $kept = is_file($first);
            flock($loader, LOCK_UN);
            self::prune($directory, '/src/a.php', $second);
            $pruned = !is_file($first);
        } finally {
            fclose($loader);
            self::remove($directory);
        }

        self::assertTrue($kept);
        self::assertTrue($pruned);
    }

    public function testACacheWriteNeitherFollowsAPathPlantedForItsTemporaryFileNorChangesTheUmask(): void
    {
        $directory = sys_get_temp_dir() . '/phpexec-preemptive-plant-' . getmypid();
        mkdir($directory, 0o700);
        file_put_contents($directory . '/target', 'untouched');
        symlink($directory . '/target', $directory . '/copy.php.' . getmypid() . '.tmp');
        $umask = umask();

        try {
            new \ReflectionMethod(PreemptiveLoader::class, 'write')->invoke(null, $directory . '/copy.php', '<?php');
            $target = file_get_contents($directory . '/target');
            $copy = file_get_contents($directory . '/copy.php');
            $permissions = fileperms($directory . '/copy.php');
        } finally {
            self::remove($directory);
        }

        self::assertSame('untouched', $target);
        self::assertSame('<?php', $copy);
        self::assertSame(0o600, $permissions & 0o777);
        self::assertSame($umask, umask());
    }

    public function testAFailedCacheWriteLeavesNoTemporaryFile(): void
    {
        $directory = sys_get_temp_dir() . '/phpexec-preemptive-write-' . getmypid();
        mkdir($directory . '/taken', 0o700, true);
        set_error_handler(static fn(): bool => true);

        try {
            new \ReflectionMethod(PreemptiveLoader::class, 'write')->invoke(null, $directory . '/taken', '<?php');
            self::fail('wrote over a directory');
        } catch (\RuntimeException) {
            self::assertSame([$directory . '/taken'], glob($directory . '/*'));
        } finally {
            restore_error_handler();
            self::remove($directory);
        }
    }

    /**
     * PreemptiveLoader's cache() for $file holding $code: the copy's path, and whether it was written.
     *
     * @return array{string, bool}
     */
    private static function cache(string $file, string $code, string $directory): array
    {
        $result = new \ReflectionMethod(PreemptiveLoader::class, 'cache')->invoke(null, $file, $code, $directory, 'fp');
        if (!is_array($result) || !is_string($result[0] ?? null) || !is_bool($result[1] ?? null)) {
            self::fail('cache() returned something else');
        }

        return [$result[0], $result[1]];
    }

    private static function prune(string $directory, string $file, string $keep): void
    {
        new \ReflectionMethod(PreemptiveLoader::class, 'prune')->invoke(null, $directory, $file, $keep);
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);

            return;
        }
        foreach (new \FilesystemIterator($path, \FilesystemIterator::CURRENT_AS_PATHNAME | \FilesystemIterator::SKIP_DOTS) as $entry) {
            self::remove((string) $entry);
        }
        rmdir($path);
    }

    /** @param \Closure(\Closure(): void, int): void $spin */
    private function spinning(string $name, \Closure $spin): void
    {
        $this->exec->addTask(new Task($name), function () use ($name, $spin): void {
            $spin(function () use ($name): void {
                $this->log[] = $name;
                $this->clock->advance(self::MS);
            }, 6);
        });
    }
}

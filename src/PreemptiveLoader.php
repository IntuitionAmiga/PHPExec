<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;

/**
 * Loads task code so it can be preempted. Classes in the given namespaces are found through Composer,
 * run through Instrumenter, and loaded from a cached copy. Register it after Composer's autoloader and
 * before any of those classes is first used. Code outside the namespaces, including PHP's own functions
 * and vendor packages, has no preemption points: a task is only preempted between calls into it.
 *
 * The cache holds executable PHP, so it must not be writable by anyone else: by default it is a
 * directory in the system temp directory named after the user id (phpexec-preemptive-<uid>), created
 * with mode 0700. A cache directory that is a symbolic link, or a cache directory or cached file that
 * belongs to someone else or that others can write to, is refused; the directory is checked again
 * before each load. Its parent directories must belong to the user or root, and must not be writable
 * by everyone unless they are sticky, as the system temp directory is; group write is allowed. A
 * changed file's older copies are deleted once its new one is loaded, unless another loader is busy
 * in the cache at the time; loaders coordinate through a lock file there, .lock. A
 * relative include inside an instrumented file resolves against the cache directory, not the original
 * one; use __DIR__ to build such paths.
 *
 * Exec's own namespace (PHPExec\) and anything under PhpParser\ can't be registered: the loader and
 * the scheduler depend on them.
 */
final class PreemptiveLoader
{
    /**
     * @param list<string> $namespaces such as 'App\\Tasks\\'; each is matched whole, with or without the trailing \\
     */
    public static function register(array $namespaces, ?string $cacheDirectory = null): void
    {
        if (!class_exists(ClassLoader::class, false) || ClassLoader::getRegisteredLoaders() === []) {
            throw new \LogicException("Register PreemptiveLoader after Composer's autoloader");
        }
        // Exec's own classes live directly in PHPExec\ (its tests may use namespaces below it); php-parser's
        // are all under PhpParser\.
        foreach ($namespaces as $namespace) {
            $prefix = strtolower(rtrim($namespace, '\\')) . '\\';
            if ($prefix === 'phpexec\\' || str_starts_with($prefix, 'phpparser\\')) {
                throw new \LogicException("Cannot instrument {$namespace}: PreemptiveLoader itself depends on it");
            }
        }
        $owner = self::processOwner();
        $cacheDirectory = self::trustDirectory($cacheDirectory ?? sys_get_temp_dir() . '/phpexec-preemptive-' . $owner, $owner);
        $fingerprint = self::fingerprint();
        $namespaces = array_map(static fn(string $namespace): string => rtrim($namespace, '\\') . '\\', $namespaces);
        spl_autoload_register(
            static function (string $class) use ($namespaces, $cacheDirectory, $owner, $fingerprint): void {
                foreach ($namespaces as $prefix) {
                    if (str_starts_with($class, $prefix)) {
                        self::load($class, $cacheDirectory, $owner, $fingerprint);

                        return;
                    }
                }
            },
            prepend: true,
        );
    }

    private static function load(string $class, string $cacheDirectory, int $owner, string $fingerprint): void
    {
        $file = self::find($class);
        if ($file === null) {
            return;
        }
        self::trustDirectory($cacheDirectory, $owner);
        $code = file_get_contents($file);
        if ($code === false) {
            throw new \RuntimeException("Cannot read {$file}");
        }
        // Loaders hold the lock shared from finding a copy until it is loaded, so pruning can't delete it.
        $lock = self::lock($cacheDirectory, LOCK_SH);
        try {
            [$cached, $written] = self::cache($file, $code, $cacheDirectory, $fingerprint);
            if (!self::isPrivate($cached, $owner)) {
                throw new \RuntimeException("Refusing to load {$cached}: it isn't owned by this user, or others can write to it");
            }
            require_once $cached;
        } finally {
            fclose($lock);
        }
        if ($written) {
            self::prune($cacheDirectory, $file, $cached);
        }
    }

    /**
     * The cached, instrumented copy of $file as it reads now ($code), written if need be, and whether
     * it was.
     *
     * @return array{string, bool}
     */
    private static function cache(string $file, string $code, string $cacheDirectory, string $fingerprint): array
    {
        $cached = $cacheDirectory . '/' . sha1($file) . '-' . sha1($code . "\0" . $fingerprint) . '.php';
        if (is_file($cached)) {
            return [$cached, false];
        }
        self::write($cached, Instrumenter::instrument($code, $file));

        return [$cached, true];
    }

    /**
     * Delete $file's copies other than $keep, so the cache doesn't grow with every edit. Skipped while
     * any loader holds the lock: it may be about to load one of them.
     */
    private static function prune(string $cacheDirectory, string $file, string $keep): void
    {
        $lock = self::lock($cacheDirectory, LOCK_EX | LOCK_NB);
        if ($lock === null) {
            return;
        }
        try {
            $prefix = sha1($file) . '-';
            // Not glob(): the directory's own name could hold its wildcards.
            $entries = scandir($cacheDirectory);
            foreach ($entries === false ? [] : $entries as $entry) {
                if ($entry !== basename($keep) && str_starts_with($entry, $prefix) && str_ends_with($entry, '.php')) {
                    unlink($cacheDirectory . '/' . $entry);
                }
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * The cache directory's lock file, locked with $operation. Null if LOCK_NB was given and the lock is
     * taken; throws if the lock file can't be used.
     *
     * @param int<0, 7> $operation
     * @return ($operation is LOCK_SH ? resource : resource|null)
     */
    private static function lock(string $cacheDirectory, int $operation)
    {
        $lock = fopen($cacheDirectory . '/.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException("Cannot open the lock file in {$cacheDirectory}");
        }
        if (!flock($lock, $operation)) {
            fclose($lock);
            if (($operation & LOCK_NB) !== 0) {
                return null;
            }

            throw new \RuntimeException("Cannot lock {$cacheDirectory}");
        }

        return $lock;
    }

    private static function find(string $class): ?string
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $loader->findFile($class);
            if ($file !== false) {
                $real = realpath($file);

                return $real === false ? $file : $real;
            }
        }

        return null;
    }

    /** What the cached copies depend on besides their source: the instrumenter and the parser it uses. */
    private static function fingerprint(): string
    {
        $source = new \ReflectionClass(Instrumenter::class)->getFileName();
        $instrumenter = $source === false ? false : sha1_file($source);
        if ($instrumenter === false) {
            throw new \RuntimeException('Cannot fingerprint the instrumenter for the cache key');
        }

        return $instrumenter . "\0" . (InstalledVersions::getReference('nikic/php-parser') ?? '');
    }

    /**
     * Create $directory if need be, check that it and its parents are safe, and return its real path. The
     * real path is what gets used from then on, so a symbolic link further up can't later be pointed
     * elsewhere.
     */
    private static function trustDirectory(string $directory, int $owner): string
    {
        if (is_link($directory)) {
            throw new \RuntimeException("Refusing cache directory {$directory}: it is a symbolic link");
        }
        if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new \RuntimeException("Cannot create {$directory}");
        }
        $real = realpath($directory);
        if ($real === false || !self::isPrivate($real, $owner)) {
            throw new \RuntimeException("Refusing cache directory {$directory}: it isn't owned by this user, or others can write to it");
        }
        // Someone who could rename a parent could swap in a directory of their own.
        for ($parent = dirname($real); ; $parent = dirname($parent)) {
            if (!self::isSafeParent($parent, $owner)) {
                throw new \RuntimeException("Refusing cache directory {$directory}: {$parent} isn't owned by this user or root, or everyone can write to it");
            }
            if ($parent === dirname($parent)) {
                return $real;
            }
        }
    }

    /**
     * Owned by $owner or root, and not writable by everyone unless sticky (then only owners may rename
     * entries). Group write is allowed, for systems that give each user a private group.
     */
    private static function isSafeParent(string $path, int $owner): bool
    {
        clearstatcache(true, $path);
        $permissions = fileperms($path);

        return in_array(fileowner($path), [0, $owner], true)
            && $permissions !== false
            && (($permissions & 0o002) === 0 || ($permissions & 0o1000) !== 0);
    }

    private static function isPrivate(string $path, int $owner): bool
    {
        clearstatcache(true, $path);
        $permissions = fileperms($path);

        return fileowner($path) === $owner && $permissions !== false && ($permissions & 0o022) === 0;
    }

    /** The user this process runs as, from a file it creates (posix_geteuid() may not be available). */
    private static function processOwner(): int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        $probe = tempnam(sys_get_temp_dir(), 'phpexec');
        $owner = $probe === false ? false : fileowner($probe);
        if ($probe !== false) {
            unlink($probe);
        }

        return $owner === false ? throw new \RuntimeException('Cannot tell which user this process runs as') : $owner;
    }

    /**
     * Write to a new temporary file first, so a half-written copy is never loaded. It is created owner-only
     * whatever the umask, and under a name nobody can have prepared for it.
     */
    private static function write(string $path, string $code): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $umask = umask(0o077);
        try {
            $handle = fopen($temporary, 'x');
        } finally {
            umask($umask);
        }
        $written = $handle !== false && fwrite($handle, $code) === strlen($code);
        if ($handle !== false) {
            fclose($handle);
        }
        if (!$written || !rename($temporary, $path)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new \RuntimeException("Cannot write {$path}");
        }
    }
}

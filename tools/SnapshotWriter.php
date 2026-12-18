<?php

declare(strict_types=1);

namespace LeKoala\BelgianGeography\Tools;

use RuntimeException;
use Throwable;

/**
 * Writes the generated snapshot files by staging each one in its target
 * directory and renaming it into place. Renames are atomic per file; the
 * generated segments share a snapshot_id so a reader cannot accept files from
 * different generations if it observes a mixed set between renames.
 *
 * If any write fails, the files already replaced are restored from their
 * pre-write contents (or removed when they did not exist). Rollback failures
 * are reported instead of being swallowed.
 */
final class SnapshotWriter
{
    /**
     * @param array<string, string> $files path => contents
     */
    public static function write(array $files): void
    {
        /** @var array<string, string> $staged path => temporary file */
        $staged = [];
        try {
            foreach ($files as $path => $contents) {
                $staged[$path] = self::stage($path, $contents);
            }
        } catch (Throwable $exception) {
            self::rethrow($exception, self::cleanupStaged($staged));
        }

        /** @var array<string, ?string> $backups path => previous contents or null when absent */
        $backups = [];
        try {
            foreach (array_keys($files) as $path) {
                if (!is_file($path)) {
                    $backups[$path] = null;
                    continue;
                }
                $contents = @file_get_contents($path);
                if ($contents === false) {
                    throw new RuntimeException(sprintf('Could not read %s before replacing it.', $path));
                }
                $backups[$path] = $contents;
            }
        } catch (Throwable $exception) {
            self::rethrow($exception, self::cleanupStaged($staged));
        }

        /** @var list<string> $replaced */
        $replaced = [];
        try {
            foreach ($staged as $path => $tempPath) {
                if (!@rename($tempPath, $path)) {
                    throw new RuntimeException(sprintf('Could not replace %s.', $path));
                }
                $replaced[] = $path;
                unset($staged[$path]);
            }
        } catch (Throwable $exception) {
            $failures = [];
            foreach ($replaced as $path) {
                $error = self::restore($path, $backups[$path] ?? null);
                if ($error !== null) {
                    $failures[] = $error;
                }
            }
            $failures = [...$failures, ...self::cleanupStaged($staged)];
            self::rethrow($exception, $failures);
        }
    }

    private static function stage(string $path, string $contents): string
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            throw new RuntimeException(sprintf('Could not write %s.', $path));
        }
        $tempPath = @tempnam($directory, basename($path) . '.tmp.');
        if ($tempPath === false) {
            throw new RuntimeException(sprintf('Could not stage %s.', $path));
        }
        $mode = is_file($path) ? @fileperms($path) & 0o777 : 0o666 & ~umask();
        if ($mode !== 0) {
            @chmod($tempPath, $mode);
        }
        $written = @file_put_contents($tempPath, $contents);
        if ($written === false || $written !== strlen($contents)) {
            @unlink($tempPath);
            throw new RuntimeException(sprintf('Could not write %s.', $path));
        }

        return $tempPath;
    }

    private static function restore(string $path, ?string $backup): ?string
    {
        if ($backup === null) {
            return @unlink($path) ? null : sprintf('Could not remove %s.', $path);
        }
        try {
            $tempPath = self::stage($path, $backup);
        } catch (Throwable $exception) {
            return sprintf('Could not restore %s: %s', $path, $exception->getMessage());
        }
        if (!@rename($tempPath, $path)) {
            @unlink($tempPath);

            return sprintf('Could not restore %s.', $path);
        }

        return null;
    }

    /**
     * @param array<string, string> $staged
     * @return list<string>
     */
    private static function cleanupStaged(array $staged): array
    {
        $failures = [];
        foreach ($staged as $tempPath) {
            if (is_file($tempPath) && !@unlink($tempPath)) {
                $failures[] = sprintf('Could not remove temporary file %s.', $tempPath);
            }
        }

        return $failures;
    }

    /** @param list<string> $failures */
    private static function rethrow(Throwable $exception, array $failures): never
    {
        if ($failures === []) {
            throw $exception;
        }

        throw new RuntimeException(
            $exception->getMessage() . ' Rollback failed: ' . implode(' ', $failures),
            0,
            $exception,
        );
    }
}

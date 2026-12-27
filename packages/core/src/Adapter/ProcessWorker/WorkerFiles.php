<?php

declare(strict_types=1);

namespace KnowKit\Adapter\ProcessWorker;

use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Outcome;

/** Used only after the entire cgroup is quiescent; stage is private to this host. */
final class WorkerFiles
{
    public static function relative(string $path): bool
    {
        return strlen($path) <= 1024
            && preg_match('~^[A-Za-z0-9_-][A-Za-z0-9._-]{0,127}(/[A-Za-z0-9_-][A-Za-z0-9._-]{0,127}){0,15}$~D', $path) === 1;
    }

    public static function read(string $root, string $relative, int $limit): string
    {
        clearstatcache();
        if ($limit < 1 || is_link($root) || realpath($root) !== $root) {
            throw new DomainFailure(Outcome::Denied, 'unsafe_output');
        }
        $path = SafeStageFiles::resolveNoSymlinkPath($root, $relative, self::relative(...));
        if ($path === null) {
            throw new DomainFailure(Outcome::Denied, 'unsafe_output');
        }
        $handle = SafeStageFiles::openRegular($path, $limit);
        if ($handle === null) {
            throw new DomainFailure(Outcome::Denied, 'unsafe_output');
        }
        try {
            $bytes = stream_get_contents($handle, $limit + 1);
            if ($bytes === false || strlen($bytes) > $limit) {
                throw new DomainFailure(Outcome::Incompatible, 'output_limit');
            }

            return $bytes;
        } finally {
            fclose($handle);
        }
    }

    /** @return array<string, int> */
    public static function inventory(string $root, int $limit): array
    {
        // Files are written by another process; PHP's previous stat cache is never authoritative.
        clearstatcache();
        if ($limit < 1 || is_link($root) || realpath($root) !== $root || !is_dir($root)) {
            throw new DomainFailure(Outcome::Denied, 'unsafe_output');
        }

        return SafeStageFiles::inventory(
            $root,
            32768,
            $limit,
            self::relative(...),
            // A live worker can remove entries while the budget walk is in progress.
            static function (): never {
                throw new DomainFailure(Outcome::Denied, 'unsafe_output');
            },
            static function (): never {
                throw new DomainFailure(Outcome::Incompatible, 'output_limit');
            },
        );
    }

    public static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            chmod($path, 0700);
            foreach (new \FilesystemIterator($path) as $child) {
                if ($child instanceof \SplFileInfo) {
                    self::remove($child->getPathname());
                }
            }
            rmdir($path);
            return;
        }
        unlink($path);
    }
}

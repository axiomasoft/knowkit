<?php

declare(strict_types=1);

namespace KnowKit\Adapter\ProcessWorker;

/**
 * Non-symlink regular-file helpers shared by SandboxRuntime and WorkerFiles.
 *
 * @internal
 */
final class SafeStageFiles
{
    /**
     * Validates a relative path and walks each component under $root to reject symlinks.
     *
     * @param \Closure(string): bool $isValidRelative
     */
    public static function resolveNoSymlinkPath(string $root, string $relative, \Closure $isValidRelative): ?string
    {
        if (!$isValidRelative($relative)) {
            return null;
        }
        $path = $root;
        foreach (explode('/', $relative) as $part) {
            $path .= '/' . $part;
            clearstatcache(true, $path);
            if (is_link($path)) {
                return null;
            }
        }

        return $path;
    }

    /**
     * Opens a single-link regular file whose opened inode matches lstat() and fits $maxBytes.
     *
     * @return resource|null
     */
    public static function openRegular(string $path, int $maxBytes): mixed
    {
        clearstatcache(true, $path);
        if ($path === '' || is_link($path)) {
            return null;
        }
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1 || $stat['size'] > $maxBytes) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $opened = fstat($handle);
        if ($opened === false || $opened['ino'] !== $stat['ino'] || $opened['dev'] !== $stat['dev']
            || ($opened['mode'] & 0170000) !== 0100000 || $opened['nlink'] !== 1 || $opened['size'] > $maxBytes) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** Reads a regular file verbatim, verifying byte length matches the opened inode size. */
    public static function readRegularExact(string $path, int $maxBytes): ?string
    {
        $handle = self::openRegular($path, $maxBytes);
        if ($handle === null) {
            return null;
        }
        try {
            $opened = fstat($handle);
            if ($opened === false) {
                return null;
            }
            $bytes = stream_get_contents($handle, $maxBytes + 1);
            if (!is_string($bytes) || strlen($bytes) !== $opened['size']) {
                return null;
            }

            return $bytes;
        } finally {
            fclose($handle);
        }
    }

    /** Hash the opened inode. hash_file() would follow a symlink planted in the tree. */
    public static function digestRegular(string $path): ?string
    {
        $handle = self::openRegular($path, PHP_INT_MAX);
        if ($handle === null) {
            return null;
        }
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $handle);

            return hash_final($hash);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Bounded directory walk rejecting symlinks, non-regular files, hardlinks, and invalid paths.
     *
     * @param \Closure(string): bool $isValidRelative
     * @param \Closure(): never $onUnsafe
     * @param \Closure(): never $onBudgetExceeded
     * @return array<string, int>
     */
    public static function inventory(
        string $root,
        int $maxEntries,
        int $maxTotalBytes,
        \Closure $isValidRelative,
        \Closure $onUnsafe,
        \Closure $onBudgetExceeded,
    ): array {
        $files = [];
        $count = 0;
        $total = 0;
        try {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );
            foreach ($entries as $entry) {
                if (++$count > $maxEntries || $entry->isLink()) {
                    $onUnsafe();
                }
                if ($entry->isDir()) {
                    continue;
                }
                $relative = substr($entry->getPathname(), strlen($root) + 1);
                $stat = @lstat($entry->getPathname());
                if ($stat === false || !$isValidRelative($relative) || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
                    $onUnsafe();
                }
                $files[$relative] = $stat['size'];
                $total += $stat['size'];
                if ($total > $maxTotalBytes) {
                    $onBudgetExceeded();
                }
            }
        } catch (\UnexpectedValueException) {
            $onUnsafe();
        }

        return $files;
    }
}

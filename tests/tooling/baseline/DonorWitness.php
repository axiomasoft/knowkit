<?php

declare(strict_types=1);

namespace KnowKit\Tests\Tooling;

use RuntimeException;

/**
 * Digest of a pinned donor file named by a reuse receipt.
 *
 * The local donor cache (.swissknifeman/orch/donor-cache) is git-ignored, so clean CI
 * checkouts never have it. When it is absent, the witness is the exact blob pinned by the
 * receipt URL (a 40-hex commit on a public GitHub repository), fetched over HTTPS only.
 * Either way the recorded sha256 must match; there is no skip path.
 */
final class DonorWitness
{
    private const PINNED_BLOB = '#\Ahttps://github\.com/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/blob/([0-9a-f]{40})/([A-Za-z0-9_./-]+)\z#';

    public static function sha256(string $root, string $cachePath, string $url): string
    {
        if ($cachePath === '' || str_starts_with($cachePath, '/') || str_contains($cachePath, '..')) {
            throw new RuntimeException('Invalid donor cache path: ' . $cachePath);
        }
        $rootReal = realpath($root);
        $local = realpath($root . '/' . $cachePath);
        if ($rootReal !== false && $local !== false && is_file($local)
            && str_starts_with($local, $rootReal . DIRECTORY_SEPARATOR)) {
            $hash = hash_file('sha256', $local);
            if ($hash === false) {
                throw new RuntimeException('Cannot hash donor cache file: ' . $cachePath);
            }
            return $hash;
        }

        return hash('sha256', self::pinnedBlob($url));
    }

    private static function pinnedBlob(string $url): string
    {
        if (preg_match(self::PINNED_BLOB, $url, $match) !== 1 || str_contains($match[3], '..')) {
            throw new RuntimeException('Donor witness URL is not a pinned GitHub blob: ' . $url);
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Donor witness unavailable without a local cache or the curl extension');
        }
        $raw = 'https://raw.githubusercontent.com/' . $match[1] . '/' . $match[2] . '/' . $match[3];
        $cache = sys_get_temp_dir() . '/knowkit-donor-' . hash('sha256', $raw);
        $cached = is_file($cache) ? file_get_contents($cache) : false;
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $handle = curl_init($raw);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'knowkit-tests',
        ]);
        $bytes = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if (!is_string($bytes) || $bytes === '' || $status !== 200) {
            throw new RuntimeException('Donor witness unavailable (HTTP ' . $status . '): ' . $url);
        }
        $temporary = $cache . '.' . bin2hex(random_bytes(6)) . '.part';
        if (file_put_contents($temporary, $bytes, LOCK_EX) === strlen($bytes)) {
            rename($temporary, $cache);
        }

        return $bytes;
    }
}

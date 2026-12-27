<?php
declare(strict_types=1);

namespace KnowKit\Application\Resources;

use KnowKit\Domain\{DomainFailure, Outcome};
use KnowKit\Port\{DigestVerifiedStream, ReadableStream};

/** Shared bounded digest-verified draining helper for ReadableStream implementations. */
final class BoundedStreamReader
{
    public static function readExact(
        ReadableStream $stream,
        int $expectedLength,
        string $expectedDigestHex,
        int $chunkSize = 65536,
    ): string {
        if ($expectedLength < 0 || $chunkSize < 1) {
            throw new \InvalidArgumentException('Non-negative expected length and positive chunk size required');
        }
        $bytes = '';
        try {
            while (true) {
                $remaining = $expectedLength - strlen($bytes);
                $part = $stream->read(min($chunkSize, $remaining + 1));
                $ended = $stream->eof();
                $bytes .= $part;
                if (strlen($bytes) > $expectedLength || ($part === '' && !$ended)) {
                    throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
                }
                if ($ended) {
                    break;
                }
            }
        } finally {
            $stream->close();
        }

        if (strlen($bytes) !== $expectedLength) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }
        $verified = $stream instanceof DigestVerifiedStream ? $stream->verifiedDigestHex() : null;
        if (($verified === null || !hash_equals($expectedDigestHex, $verified))
            && !hash_equals($expectedDigestHex, hash('sha256', $bytes))) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }

        return $bytes;
    }
}

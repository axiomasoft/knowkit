<?php
declare(strict_types=1);

namespace KnowKit\Adapter\LocalBlob;

/**
 * Internal streaming decoder contract for LocalBlobStore handles.
 *
 * @internal
 */
interface BlobDecoder
{
    /** @param int<1, max> $limit */
    public function read(int $limit): string;

    public function eof(): bool;

    /** True only after the decoder has cryptographically verified the exact yielded bytes at EOF. */
    public function isDigestVerified(): bool;

    /** Releases codec-specific resources (stream filters or decompression contexts) without closing the handle. */
    public function detach(): void;
}

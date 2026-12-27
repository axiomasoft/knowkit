<?php
declare(strict_types=1);

namespace KnowKit\Port;

/**
 * Optional capability interface for ReadableStream implementations that cryptographically
 * verify the SHA-256 digest of the exact bytes yielded before signaling EOF.
 */
interface DigestVerifiedStream extends ReadableStream
{
    /**
     * Returns the verified lowercase SHA-256 hex digest of the full stream ONLY after EOF
     * verification over the exact yielded bytes has succeeded; otherwise returns null.
     */
    public function verifiedDigestHex(): ?string;
}

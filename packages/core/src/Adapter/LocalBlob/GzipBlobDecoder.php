<?php
declare(strict_types=1);

namespace KnowKit\Adapter\LocalBlob;

use KnowKit\Domain\{BlobRef, DomainFailure, Outcome};

/**
 * Gzip streaming decoder using PHP's zlib.inflate stream filter.
 *
 * @internal
 */
final class GzipBlobDecoder extends CompressedBlobDecoder
{
    /** @var resource|null */
    private mixed $filter = null;

    /** @param resource $handle */
    public function __construct(
        mixed $handle,
        int $expectedLength,
        ?\Closure $authorize = null,
        ?BlobRef $ref = null,
    ) {
        BlobCompressionCodec::Gzip->assertAvailable();
        parent::__construct($handle, $expectedLength, $authorize, $ref);
        $filter = @stream_filter_append($this->handle, 'zlib.inflate', STREAM_FILTER_READ, ['window' => 31]);
        if ($filter === false) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }
        $this->filter = $filter;
    }

    protected function pullChunk(int $limit): string
    {
        $chunk = @fread($this->handle, $limit);
        if ($chunk === false) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }
        if ($chunk === '' && !feof($this->handle)) {
            throw new DomainFailure(Outcome::Incompatible, 'digest_mismatch');
        }

        return $chunk;
    }

    protected function rawEof(): bool
    {
        return feof($this->handle);
    }

    public function detach(): void
    {
        if ($this->filter !== null) {
            @stream_filter_remove($this->filter);
            $this->filter = null;
        }
    }
}

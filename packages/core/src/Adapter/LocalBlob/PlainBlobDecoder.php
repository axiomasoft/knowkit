<?php
declare(strict_types=1);

namespace KnowKit\Adapter\LocalBlob;

use KnowKit\Domain\{BlobRef, DomainFailure, Outcome};

/**
 * Uncompressed blob decoder with incremental verification for large immutable blobs.
 *
 * @internal
 */
final class PlainBlobDecoder implements BlobDecoder
{
    private const INCREMENTAL_VERIFY_THRESHOLD = 262144;

    /** @var array{dev: int, ino: int, size: int, mtime: int, ctime: int}|null */
    private ?array $initialStat = null;
    private ?\HashContext $hash = null;
    private int $bytesRead = 0;
    private bool $finalized = false;
    private bool $streamEof = false;

    /** @param resource $handle */
    public function __construct(
        private readonly mixed $handle,
        private readonly PrivateFilesystem $fs,
        private readonly BlobRef $ref,
        private readonly int $maxBytes,
        private readonly int $expectedLength,
        private readonly \Closure $authorize,
    ) {
        if (!$this->captureStat()) {
            throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
        }
        if ($this->expectedLength > self::INCREMENTAL_VERIFY_THRESHOLD) {
            $this->hash = hash_init('sha256');
        }
    }

    public function read(int $limit): string
    {
        if ($this->streamEof) {
            ($this->authorize)($this->ref);
            return '';
        }
        if ($this->hash === null || $this->statChanged()) {
            // Small blobs (<= 256 KiB) and any stat change always full-verify before releasing bytes.
            // Larger immutable 0400 blobs verify incrementally via fstat + SHA-256 finalization at EOF.
            $this->fs->verify($this->handle, $this->ref, $this->maxBytes);
            if ($this->hash !== null) {
                $this->captureStat();
            }
        }
        ($this->authorize)($this->ref);
        $chunk = fread($this->handle, $limit);
        if ($chunk === false) {
            throw new DomainFailure(Outcome::Unavailable, 'blob_io_failed');
        }
        if ($chunk !== '') {
            $this->bytesRead += strlen($chunk);
            if ($this->bytesRead > $this->expectedLength) {
                throw new DomainFailure(Outcome::Incompatible, 'blob_digest_mismatch');
            }
            if ($this->hash !== null) {
                hash_update($this->hash, $chunk);
            }
        }
        if ($this->hash !== null && ($this->bytesRead === $this->expectedLength || ($chunk === '' && feof($this->handle)))) {
            $this->finalizeHash();
        }

        return $chunk;
    }

    public function eof(): bool
    {
        return $this->streamEof || feof($this->handle);
    }

    public function detach(): void
    {
    }

    private function captureStat(): bool
    {
        $stat = fstat($this->handle);
        if ($stat === false) {
            return false;
        }
        $this->initialStat = [
            'dev' => (int) $stat['dev'],
            'ino' => (int) $stat['ino'],
            'size' => (int) $stat['size'],
            'mtime' => (int) $stat['mtime'],
            'ctime' => (int) $stat['ctime'],
        ];

        return true;
    }

    private function statChanged(): bool
    {
        if ($this->initialStat === null) {
            return true;
        }
        $stat = fstat($this->handle);
        if ($stat === false) {
            return true;
        }

        return (int) $stat['dev'] !== $this->initialStat['dev']
            || (int) $stat['ino'] !== $this->initialStat['ino']
            || (int) $stat['size'] !== $this->initialStat['size']
            || (int) $stat['mtime'] !== $this->initialStat['mtime']
            || (int) $stat['ctime'] !== $this->initialStat['ctime'];
    }

    private function finalizeHash(): void
    {
        if ($this->finalized || $this->hash === null) {
            return;
        }
        $this->finalized = true;
        $digest = hash_final($this->hash);
        $this->hash = null;
        if ($this->bytesRead !== $this->expectedLength || !hash_equals($this->ref->digest->value, $digest)) {
            throw new DomainFailure(Outcome::Incompatible, 'blob_digest_mismatch');
        }
        $this->streamEof = true;
    }
}

<?php
declare(strict_types=1);

namespace KnowKit\Tests\Storage\Blobs;

use KnowKit\Adapter\LocalBlob\{BlobCompressionCodec, LocalBlobStore, PrivateFilesystem, VerifiedStream};
use KnowKit\Application\Resources\{ReadAuthority, Upload};
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Registry\AdapterDescriptor;
use KnowKit\Tests\Contract\Ports\PortFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

#[Group('storage:blobs')]
final class CompressionTest extends TestCase
{
    public function testGzipCompressionPreservesUncompressedIdentityAndReadsTransparently(): void
    {
        BlobFixture::run(function (BlobFixture $f): void {
            $payload = str_repeat("KnowKit canonical blob payload 0123456789\n", 10);
            $gzipStore = $this->makeCodecStore($f, BlobCompressionCodec::Gzip);
            $put = new Upload($gzipStore, $f->ledger->reserveWriter(...), $f->ledger->requireAccepted(...), $f->ledger->markUncertain(...));
            $r = $f->reservation(400, 401);
            $ref = $put->put($r, new Bytes($payload));

            self::assertSame(hash('sha256', $payload), $ref->digest->value);
            self::assertSame((string) strlen($payload), $ref->byteLength->value);

            $onDisk = file_get_contents($f->path($ref));
            self::assertIsString($onDisk);
            self::assertTrue(str_starts_with($onDisk, BlobCompressionCodec::MAGIC));
            self::assertSame(BlobCompressionCodec::Gzip->value, ord($onDisk[8]));
            self::assertLessThan(strlen($payload), strlen($onDisk));

            $stream = $gzipStore->open($ref);
            $decoded = '';
            try {
                while (!$stream->eof()) {
                    $decoded .= $stream->read(65536);
                }
            } finally {
                $stream->close();
            }
            self::assertSame($payload, $decoded);

            // A store configured with None can still transparently read an existing compressed blob.
            self::assertSame($payload, BlobFixture::read($f->store->open($ref)));
        });
    }

    public function testZipBombExceedingExpectedByteLengthByOneByteAbortsClosed(): void
    {
        $root = sys_get_temp_dir() . '/knowkit-zipbomb-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        try {
            $fs = new PrivateFilesystem($root);
            $expectedLength = 100;
            $canonical = str_repeat('A', $expectedLength);
            $ref = new D\BlobRef(
                new D\TenantId(BlobFixture::id(1)),
                new D\SourceId(BlobFixture::id(2)),
                new D\Sha256(hash('sha256', $canonical)),
                new D\Uint64((string) $expectedLength),
                'local-v1',
                BlobFixture::id(500),
                'owned',
            );

            // Case 1: Exceeds expectedByteLength by exactly 1 byte (101 vs 100).
            $oneByteOver = str_repeat('A', $expectedLength + 1);
            $gzOneOver = gzencode($oneByteOver);
            self::assertIsString($gzOneOver);
            $rel1 = 'bomb1.bin';
            $h1 = $fs->open($rel1, true);
            fwrite($h1, BlobCompressionCodec::Gzip->encodeHeader($expectedLength) . $gzOneOver);
            fclose($h1);

            $open1 = $fs->open($rel1);
            try {
                new VerifiedStream($open1, $fs, $ref, 1048576, static function (): void {});
                self::fail('Expected zip-bomb abort on +1 byte');
            } catch (D\DomainFailure $e) {
                self::assertSame(D\Outcome::Incompatible, $e->outcome);
                self::assertSame('digest_mismatch', $e->errorCode);
            } finally {
                if (is_resource($open1)) {
                    fclose($open1);
                }
            }

            // Case 2: Large multi-chunk zip-bomb (256 KiB compressed zeros) claiming 100 bytes.
            $largeBomb = gzencode(str_repeat("\0", 262144));
            self::assertIsString($largeBomb);
            $rel2 = 'bomb2.bin';
            $h2 = $fs->open($rel2, true);
            fwrite($h2, BlobCompressionCodec::Gzip->encodeHeader($expectedLength) . $largeBomb);
            fclose($h2);

            $open2 = $fs->open($rel2);
            try {
                new VerifiedStream($open2, $fs, $ref, 1048576, static function (): void {});
                self::fail('Expected zip-bomb abort on multi-chunk bomb');
            } catch (D\DomainFailure $e) {
                self::assertSame(D\Outcome::Incompatible, $e->outcome);
                self::assertSame('digest_mismatch', $e->errorCode);
            } finally {
                if (is_resource($open2)) {
                    fclose($open2);
                }
            }
        } finally {
            BlobFixture::removeTree($root);
        }
    }

    public function testZstdWithoutExtensionFailsExplicitlyWithoutFallback(): void
    {
        if (extension_loaded('zstd')) {
            self::markTestSkipped('ext-zstd is loaded in this environment');
        }
        $descriptor = new AdapterDescriptor(
            new D\AdapterId('local.blob.zstd'),
            D\AdapterKind::BlobStore,
            '1.0.0',
            new JsonObject(['$id' => 'https://knowkit.test/blob-zstd.schema.json', 'type' => 'object', 'unevaluatedProperties' => false]),
            [],
            ['zstd'],
        );
        $readiness = $descriptor->extensionReadiness();
        self::assertSame(D\Readiness::Failed, $readiness['readiness']);
        self::assertSame('missing_extension:zstd', $readiness['reason']);

        try {
            $descriptor->assertExtensionsLoaded();
            self::fail('Expected missing_extension_zstd');
        } catch (D\DomainFailure $e) {
            self::assertSame(D\Outcome::Unavailable, $e->outcome);
            self::assertSame('missing_extension_zstd', $e->errorCode);
        }

        BlobFixture::run(function (BlobFixture $f): void {
            try {
                $this->makeCodecStore($f, BlobCompressionCodec::Zstd);
                self::fail('Expected missing_extension_zstd without fallback');
            } catch (D\DomainFailure $e) {
                self::assertSame(D\Outcome::Unavailable, $e->outcome);
                self::assertSame('missing_extension_zstd', $e->errorCode);
            }
        });
    }

    public function testTruncatedCompressedStreamFailsClosed(): void
    {
        $root = sys_get_temp_dir() . '/knowkit-truncated-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        try {
            $fs = new PrivateFilesystem($root);
            $expectedLength = 100;
            $canonical = str_repeat('A', $expectedLength);
            $ref = new D\BlobRef(
                new D\TenantId(BlobFixture::id(1)),
                new D\SourceId(BlobFixture::id(2)),
                new D\Sha256(hash('sha256', $canonical)),
                new D\Uint64((string) $expectedLength),
                'local-v1',
                BlobFixture::id(501),
                'owned',
            );
            $shortGz = gzencode(str_repeat('A', 50));
            self::assertIsString($shortGz);
            $h = $fs->open('short.bin', true);
            fwrite($h, BlobCompressionCodec::Gzip->encodeHeader($expectedLength) . $shortGz);
            fclose($h);

            $open = $fs->open('short.bin');
            try {
                new VerifiedStream($open, $fs, $ref, 1048576, static function (): void {});
                self::fail('Expected digest_mismatch on truncated compressed stream');
            } catch (D\DomainFailure $e) {
                self::assertSame(D\Outcome::Incompatible, $e->outcome);
                self::assertSame('digest_mismatch', $e->errorCode);
            } finally {
                if (is_resource($open)) {
                    fclose($open);
                }
            }
        } finally {
            BlobFixture::removeTree($root);
        }
    }

    private function makeCodecStore(BlobFixture $f, BlobCompressionCodec $codec): LocalBlobStore
    {
        $l = $f->ledger;
        $callbacks = [];
        foreach (['inspectWriter', 'finalizeIdentity', 'closeWriter', 'markUncertain', 'requireAccepted', 'listUnreferenced', 'quarantine', 'recoveryRef', 'reconcileWriter'] as $name) {
            $callbacks[$name] = $l->$name(...);
        }
        $authority = new ReadAuthority($f->catalog->scope(), $f->catalog->owner, $f->catalog->clock, $l->readBinding(...));

        return new LocalBlobStore(
            $f->catalog->scope()->tenantId,
            $f->root,
            'local-v1',
            1048576,
            $callbacks,
            $authority->requireAllow(...),
            $l->deletionBinding(...),
            $f->catalog->ids,
            $f->catalog->clock,
            PortFixture::validator(),
            null,
            $codec,
        );
    }

    public function testUncompressedPayloadStartingWithMagicBytesCannotSmuggleHeader(): void
    {
        BlobFixture::run(function (BlobFixture $f): void {
            $put = new Upload($f->store, $f->ledger->reserveWriter(...), $f->ledger->requireAccepted(...), $f->ledger->markUncertain(...));

            // 1) Raw uncompressed bytes starting with KKBLOB1\0 + malformed short tail.
            $shortSmuggle = BlobCompressionCodec::MAGIC . 'raw-uncompressed';
            $ref1 = $put->put($f->reservation(410, 411), new Bytes($shortSmuggle));
            self::assertSame(hash('sha256', $shortSmuggle), $ref1->digest->value);
            self::assertSame((string) strlen($shortSmuggle), $ref1->byteLength->value);
            self::assertSame($shortSmuggle, file_get_contents($f->path($ref1)));
            self::assertSame($shortSmuggle, BlobFixture::read($f->store->open($ref1)));

            // 2) Raw uncompressed bytes crafted to look like a valid KKBLOB1 gzip envelope wrapping a zip bomb!
            $fakeBomb = gzencode(str_repeat("\0", 131072));
            self::assertIsString($fakeBomb);
            $craftedEnvelope = BlobCompressionCodec::Gzip->encodeHeader(131072) . $fakeBomb;
            $ref2 = $put->put($f->reservation(412, 413), new Bytes($craftedEnvelope));
            self::assertSame(hash('sha256', $craftedEnvelope), $ref2->digest->value);
            self::assertSame((string) strlen($craftedEnvelope), $ref2->byteLength->value);
            self::assertSame($craftedEnvelope, BlobFixture::read($f->store->open($ref2)));

            // Even a Gzip-configured store opening that raw blob must return the exact raw bytes, never decompressing it.
            $gzipStore = $this->makeCodecStore($f, BlobCompressionCodec::Gzip);
            self::assertSame($craftedEnvelope, BlobFixture::read($gzipStore->open($ref2)));
        });
    }

    public function testExplicitCodecVerificationAndHeaderBoundsAndZstdSliceCap(): void
    {
        self::assertLessThanOrEqual(4096, \KnowKit\Adapter\LocalBlob\ZstdBlobDecoder::COMPRESSED_SLICE_BYTES);
        self::assertSame(67108864, D\SourceBytes::MAX_BYTES);

        $root = sys_get_temp_dir() . '/knowkit-codec-verify-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        try {
            $fs = new PrivateFilesystem($root);
            $payload = 'plain payload';
            $ref = new D\BlobRef(
                new D\TenantId(BlobFixture::id(1)),
                new D\SourceId(BlobFixture::id(2)),
                new D\Sha256(hash('sha256', $payload)),
                new D\Uint64((string) strlen($payload)),
                'local-v1',
                BlobFixture::id(502),
                'owned',
            );

            // Explicit Gzip expectedCodec must reject an uncompressed file even if raw bytes match ref.
            $hPlain = $fs->open('plain.bin', true);
            fwrite($hPlain, $payload);
            fclose($hPlain);
            $openPlain = $fs->open('plain.bin');
            try {
                VerifiedStream::verifyHandle($openPlain, $fs, $ref, 1048576, BlobCompressionCodec::Gzip);
                self::fail('Expected digest_mismatch when expectedCodec is Gzip for plain file');
            } catch (D\DomainFailure $e) {
                self::assertSame(D\Outcome::Incompatible, $e->outcome);
                self::assertSame('digest_mismatch', $e->errorCode);
            } finally {
                fclose($openPlain);
            }

            // Header claiming > SourceBytes::MAX_BYTES must be rejected even if caller passes higher $maxBytes.
            $hugeLen = D\SourceBytes::MAX_BYTES + 1;
            $hugeRef = new D\BlobRef(
                new D\TenantId(BlobFixture::id(1)),
                new D\SourceId(BlobFixture::id(2)),
                new D\Sha256(str_repeat('a', 64)),
                new D\Uint64((string) $hugeLen),
                'local-v1',
                BlobFixture::id(503),
                'owned',
            );
            $hHuge = $fs->open('huge.bin', true);
            fwrite($hHuge, BlobCompressionCodec::Gzip->encodeHeader($hugeLen) . (gzencode('x') ?: ''));
            fclose($hHuge);
            $openHuge = $fs->open('huge.bin');
            try {
                VerifiedStream::verifyHandle($openHuge, $fs, $hugeRef, $hugeLen + 1024);
                self::fail('Expected digest_mismatch for header exceeding SourceBytes::MAX_BYTES');
            } catch (D\DomainFailure $e) {
                self::assertSame(D\Outcome::Incompatible, $e->outcome);
                self::assertSame('digest_mismatch', $e->errorCode);
            } finally {
                fclose($openHuge);
            }
        } finally {
            BlobFixture::removeTree($root);
        }
    }
}

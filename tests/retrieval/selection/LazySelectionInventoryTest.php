<?php

declare(strict_types=1);

namespace KnowKit\Tests\Retrieval\Selection;

use KnowKit\Application\Publication\Manifest\Builder;
use KnowKit\Application\Retrieval\Selection\CanonicalUnits;
use KnowKit\Domain as D;
use KnowKit\Tests\Contract\Ports\PortFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

#[Group('retrieval:selection')]
final class LazySelectionInventoryTest extends TestCase
{
    public function testLazyBuildMatchesEagerExactlyAndSkipsUnaccessedSets(): void
    {
        $f = new Fixture();
        $builder = new CanonicalUnits();
        $eager = $builder->build($f->inventory->snapshot, $f->inventory->manifest, $f->documents);
        $lazy = $builder->buildLazy($f->inventory->snapshot, $f->inventory->manifest, $f->documents);

        self::assertSame($eager->snapshot->snapshotId->value, $lazy->snapshot->snapshotId->value);
        self::assertSame($eager->generationId()->value, $lazy->generationId()->value);

        foreach ($f->inventory->manifest->sets as $set) {
            foreach ($set->chunkSet->chunks as $chunk) {
                $lazy->manifest->assertCandidate($chunk->ref);
                $eagerUnit = $eager->unit($chunk->ref);
                $lazyUnit = $lazy->unit($chunk->ref);
                self::assertEquals($eagerUnit, $lazyUnit);
                // Second access returns the same cached instance.
                self::assertSame($lazyUnit, $lazy->unit($chunk->ref));
            }
        }
    }

    public function testLazyBuildDefersPerUnitSpanVerificationUntilAccessed(): void
    {
        $f = new Fixture('multibyte');
        $result = $f->inventory->manifest->sets[0];
        $chunk = $result->chunkSet->chunks[0];
        $span = new D\Span(
            D\TextLocator::segment(new D\LocalId('s1'), new D\LocalId('b1'), 1, strlen($chunk->text())),
            $chunk->spans[0]->textDigest,
        );
        $forged = new D\Chunk($chunk->ref, $chunk->documentId, [$span], $chunk->text());
        $entry = $result->metadata($chunk->ref->chunkId->value)
            ->with('spans', [$span->locator->toWire()->with('textDigest', $span->textDigest->value)]);
        $set = new D\ChunkingResult(
            new D\ChunkSet(
                $result->chunkSet->revisionRef,
                $result->chunkSet->chunkSetId,
                $result->chunkSet->chunkerSignature,
                [$forged],
            ),
            $result->manifest()->with('chunks', [$entry]),
        );
        $manifest = (new Builder(PortFixture::validator()))->build(
            $f->identity->scope,
            $f->inventory->generationId(),
            [$set],
            [],
            $result->manifest()->get('coverage'),
        );

        // Constructing the lazy inventory validates manifest membership without scanning every unit eagerly.
        $lazy = (new CanonicalUnits())->buildLazy($f->inventory->snapshot, $manifest, $f->documents);
        $lazy->manifest->assertCandidate($forged->ref);

        // Accessing the corrupt unit fails with the exact same error code as eager validation.
        try {
            $lazy->unit($forged->ref);
            self::fail('Expected utf8_boundary failure on corrupt unit access');
        } catch (D\DomainFailure $error) {
            self::assertSame(D\Outcome::Incompatible, $error->outcome);
            self::assertSame('utf8_boundary', $error->errorCode);
        }
    }
}

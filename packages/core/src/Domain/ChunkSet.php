<?php
declare(strict_types=1);

namespace KnowKit\Domain;

final readonly class ChunkSet
{
    /** @param list<Chunk> $chunks */
    public function __construct(public DocumentRevisionRef $revisionRef, public ChunkSetId $chunkSetId,
        public ParserSignature $chunkerSignature, public array $chunks)
    {
        ValueGuard::objects($chunks, Chunk::class, 1000000);
        $seen = [];
        foreach ($chunks as $chunk) {
            if (!$chunk->ref->revisionRef->equals($revisionRef) || !$chunk->ref->chunkSetId->equals($chunkSetId)
                || isset($seen[$chunk->ref->chunkId->value])) {
                throw new DomainFailure(Outcome::Incompatible, 'immutable_conflict');
            }
            $seen[$chunk->ref->chunkId->value] = true;
        }
    }

    public function equals(self $other): bool
    {
        if (!$this->revisionRef->equals($other->revisionRef)
            || !$this->chunkSetId->equals($other->chunkSetId)
            || !$this->chunkerSignature->equals($other->chunkerSignature)
            || count($this->chunks) !== count($other->chunks)) {
            return false;
        }
        foreach ($this->chunks as $index => $chunk) {
            $otherChunk = $other->chunks[$index];
            if (!$chunk->ref->equals($otherChunk->ref)
                || !$chunk->documentId->equals($otherChunk->documentId)
                || $chunk->text() !== $otherChunk->text()
                || count($chunk->spans) !== count($otherChunk->spans)) {
                return false;
            }
            foreach ($chunk->spans as $spanIndex => $span) {
                $otherSpan = $otherChunk->spans[$spanIndex];
                if (!$span->textDigest->equals($otherSpan->textDigest)
                    || !$span->locator->equals($otherSpan->locator)) {
                    return false;
                }
            }
        }
        return true;
    }
}

<?php
declare(strict_types=1);

namespace KnowKit\Registry;

use KnowKit\Domain\AdapterKind;
use KnowKit\Port\{
    AccessPolicy,
    BlobStore,
    Chunker,
    Clock,
    DocumentParser,
    EgressPolicy,
    EmbeddingProvider,
    JobQueue,
    LexicalIndex,
    Outbox,
    Reranker,
    SourceConnector,
    SourceReader,
    Tokenizer,
    VectorIndex,
};

/** Single canonical mapping between AdapterKind and its core Port interface. */
final class PortContracts
{
    /** @return class-string */
    public static function interfaceFor(AdapterKind $kind): string
    {
        return match ($kind) {
            AdapterKind::Parser => DocumentParser::class,
            AdapterKind::Chunker => Chunker::class,
            AdapterKind::Lexical => LexicalIndex::class,
            AdapterKind::Vector => VectorIndex::class,
            AdapterKind::Embedding => EmbeddingProvider::class,
            AdapterKind::Reranker => Reranker::class,
            AdapterKind::SourceConnector => SourceConnector::class,
            AdapterKind::SourceReader => SourceReader::class,
            AdapterKind::BlobStore => BlobStore::class,
            AdapterKind::AccessPolicy => AccessPolicy::class,
            AdapterKind::EgressPolicy => EgressPolicy::class,
            AdapterKind::Jobs => JobQueue::class,
            AdapterKind::Outbox => Outbox::class,
            AdapterKind::Clock => Clock::class,
            AdapterKind::Tokenizer => Tokenizer::class,
        };
    }
}

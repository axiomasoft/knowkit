<?php

declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

use KnowKit\Domain\ResourceRef;

/**
 * Optional backend extension allowing pre-read resolution of underlying documents for citation resources.
 */
interface CitationDocumentResolver
{
    /**
     * Resolve the underlying document/source ResourceRefs backing a citation resource before verbatim read.
     *
     * @return list<ResourceRef>
     */
    public function resolveCitationDocuments(AuthenticatedMcpContext $context, string $kb, string $citationId): array;
}

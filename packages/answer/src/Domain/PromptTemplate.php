<?php

declare(strict_types=1);

namespace KnowKit\Answer\Domain;

use KnowKit\Answer\Application\GroundingPromptComposer;

/**
 * Immutable host-configured grounding prompt template.
 * Any change to id, version, systemPolicy, or layout is reflected in the pinned ProfileRef.
 */
final readonly class PromptTemplate
{
    public function __construct(
        public string $id,
        public string $version,
        public string $systemPolicy,
        public string $layout,
    ) {
        Guard::reference($id);
        Guard::reference($version);
        Guard::utf8($systemPolicy, 16384, false);
        Guard::utf8($layout, 256, false);
    }

    public static function defaultV1(): self
    {
        return new self(
            id: 'grounding',
            version: '1',
            systemPolicy: GroundingPromptComposer::POLICY,
            layout: GroundingPromptComposer::LAYOUT,
        );
    }
}

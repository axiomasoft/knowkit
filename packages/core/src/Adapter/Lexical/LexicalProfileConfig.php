<?php

declare(strict_types=1);

namespace KnowKit\Adapter\Lexical;

/**
 * Strictly allowlisted PostgreSQL full-text search profile configuration.
 * All SQL identifiers and regconfig names are checked against fixed allowlists before SQL generation.
 */
final readonly class LexicalProfileConfig
{
    /** @var list<string> */
    public const ALLOWED_REGCONFIGS = [
        'pg_catalog.simple',
        'pg_catalog.english',
        'pg_catalog.russian',
        'pg_catalog.german',
        'pg_catalog.french',
        'pg_catalog.spanish',
        'pg_catalog.italian',
        'pg_catalog.portuguese',
        'pg_catalog.dutch',
        'pg_catalog.swedish',
        'pg_catalog.turkish',
        'pg_catalog.arabic',
    ];

    /** @var list<string> */
    public const ALLOWED_RANK_FUNCTIONS = [
        'ts_rank',
        'ts_rank_cd',
    ];

    public function __construct(
        public string $profileId = 'postgres-fts-simple-v1',
        public string $regconfig = 'pg_catalog.simple',
        public string $rankFunction = 'ts_rank',
        public int $rankNormalization = 0,
    ) {
        if (preg_match('/\A[a-z0-9][a-z0-9._-]{0,79}\z/D', $profileId) !== 1) {
            throw new \InvalidArgumentException('Safe lexical profileId required');
        }
        if (!in_array($regconfig, self::ALLOWED_REGCONFIGS, true)) {
            throw new \InvalidArgumentException('Allowlisted pg_catalog regconfig required: ' . $regconfig);
        }
        if (!in_array($rankFunction, self::ALLOWED_RANK_FUNCTIONS, true)) {
            throw new \InvalidArgumentException('Allowlisted PostgreSQL rank function required: ' . $rankFunction);
        }
        if ($rankNormalization < 0 || $rankNormalization > 63) {
            throw new \InvalidArgumentException('rankNormalization bitmask must be between 0 and 63');
        }
    }
}

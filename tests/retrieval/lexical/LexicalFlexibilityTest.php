<?php

declare(strict_types=1);

namespace KnowKit\Tests\Retrieval\Lexical;

require_once __DIR__ . '/bootstrap.php';

use KnowKit\Adapter\Lexical\{LexicalProfileConfig, PdoLexicalIndex, SearchSql};
use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain as D;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('retrieval:lexical')]
final class LexicalFlexibilityTest extends TestCase
{
    public function testLexicalProfileConfigValidatesAllowlistsStrictly(): void
    {
        $default = new LexicalProfileConfig();
        self::assertSame('postgres-fts-simple-v1', $default->profileId);
        self::assertSame('pg_catalog.simple', $default->regconfig);
        self::assertSame('ts_rank', $default->rankFunction);
        self::assertSame(0, $default->rankNormalization);

        $custom = new LexicalProfileConfig(
            profileId: 'postgres-fts-english-cd-v1',
            regconfig: 'pg_catalog.english',
            rankFunction: 'ts_rank_cd',
            rankNormalization: 32,
        );
        self::assertSame('pg_catalog.english', $custom->regconfig);
        self::assertSame('ts_rank_cd', $custom->rankFunction);
        self::assertSame(32, $custom->rankNormalization);

        foreach ([
            ['bad profile!', 'pg_catalog.simple', 'ts_rank', 0],
            ['ok-id', 'pg_catalog.klingon', 'ts_rank', 0],
            ['ok-id', "pg_catalog.simple'; DROP TABLE sources;--", 'ts_rank', 0],
            ['ok-id', 'pg_catalog.simple', 'pg_sleep', 0],
            ['ok-id', 'pg_catalog.simple', 'ts_rank', -1],
            ['ok-id', 'pg_catalog.simple', 'ts_rank', 64],
        ] as [$pid, $reg, $fn, $norm]) {
            try {
                new LexicalProfileConfig($pid, $reg, $fn, $norm);
                self::fail("Expected InvalidArgumentException for $pid / $reg / $fn / $norm");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPdoLexicalIndexWithCustomProfileConfigAndPgBouncerUncachedConnection(): void
    {
        LexicalFixture::run(function (LexicalFixture $f): void {
            $baseDb = $f->catalog->db;
            // Create a Connection with statementCacheLimit = 0 (PgBouncer transaction-pooling mode).
            $uncachedDb = new Connection($baseDb->pdo, $baseDb->schema, statementCacheLimit: 0);

            $config = new LexicalProfileConfig(
                profileId: 'postgres-fts-english-cd-v1',
                regconfig: 'pg_catalog.english',
                rankFunction: 'ts_rank_cd',
                rankNormalization: 1,
            );
            $sql = SearchSql::select($uncachedDb, $config);
            self::assertStringContainsString("websearch_to_tsquery('pg_catalog.english'", $sql);
            self::assertStringContainsString('ts_rank_cd(', $sql);
            self::assertStringContainsString(',1)', $sql);
            // Security invariant: lifecycle_state='active' guard MUST remain present.
            self::assertStringContainsString("src.lifecycle_state='active'", $sql);

            // Live Postgres search with ts_rank_cd + normalization + uncached Connection (PgBouncer mode).
            $liveConfig = new LexicalProfileConfig(
                profileId: 'postgres-fts-simple-v1',
                regconfig: 'pg_catalog.simple',
                rankFunction: 'ts_rank_cd',
                rankNormalization: 1,
            );
            $uncachedTx = new \KnowKit\Adapter\Postgres\Catalog\PdoCatalogTransaction($uncachedDb);
            $index = new PdoLexicalIndex(
                $uncachedDb,
                $uncachedTx,
                \KnowKit\Tests\Contract\Ports\PortFixture::validator(),
                new \KnowKit\Adapter\Lexical\CanonicalChunkSets($f->sets),
                $f->catalog->ids,
                $liveConfig,
            );
            self::assertSame('postgres-fts-simple-v1', $index->profileConfig()->profileId);

            $scope = $f->scope();
            $hits = $index->search($scope, new D\Query('gravity'), 10);
            self::assertSame(['allowed', 'tie'], $f->names($hits));

            // Negative statementCacheLimit is rejected.
            $this->expectException(\InvalidArgumentException::class);
            new Connection($baseDb->pdo, $baseDb->schema, statementCacheLimit: -1);
        });
    }
}

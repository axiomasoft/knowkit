<?php

declare(strict_types=1);

namespace KnowKit\Tests\Semantic\Vector;

require_once __DIR__ . '/bootstrap.php';

use KnowKit\Domain as D;
use KnowKit\PgVector\Domain\{DistanceMetric, QueryVector, SearchPolicy};
use KnowKit\PgVector\Vector\SearchSql;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('semantic:vector')]
final class PgVectorFlexibilityTest extends TestCase
{
    public function testSearchPolicyAndDistanceMetricValidationAndSqlGeneration(): void
    {
        self::assertSame('OPERATOR(public.<->)', DistanceMetric::L2->operator('public'));
        self::assertSame('OPERATOR(public.<=>)', DistanceMetric::Cosine->operator('public'));
        self::assertSame('OPERATOR(public.<#>)', DistanceMetric::InnerProduct->operator('public'));
        self::assertFalse(DistanceMetric::L2->allowsNegativeDistance());
        self::assertTrue(DistanceMetric::InnerProduct->allowsNegativeDistance());

        $policy = new SearchPolicy(
            metric: DistanceMetric::Cosine,
            hnswM: 24,
            hnswEfConstruction: 128,
            minRecallBps: 9500,
            extensionSchema: 'extensions',
        );
        self::assertSame(DistanceMetric::Cosine, $policy->metric);
        self::assertSame(24, $policy->hnswM);
        self::assertSame(128, $policy->hnswEfConstruction);
        self::assertSame(9500, $policy->minRecallBps);
        self::assertSame('extensions', $policy->extensionSchema);

        // SQL injection in extensionSchema MUST be rejected.
        foreach (['public; DROP TABLE x', '1bad', 'bad-schema', ''] as $badSchema) {
            try {
                new SearchPolicy(extensionSchema: $badSchema);
                self::fail("Expected InvalidArgumentException for schema: $badSchema");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testCosineAndInnerProductMetricsExecuteOnLivePgVector(): void
    {
        Fixture::run(function (Fixture $f): void {
            $db = $f->lexical->catalog->db;

            // Verify SQL generation respects storage format table delegation, operator, and extension schema.
            $cosPolicy = new SearchPolicy(metric: DistanceMetric::Cosine, extensionSchema: 'public');
            $sqlCos = SearchSql::exact($db, 'float32', $cosPolicy);
            self::assertStringContainsString('OPERATOR(public.<=>)', $sqlCos);
            self::assertStringContainsString('vector_documents', $sqlCos);

            $ipPolicy = new SearchPolicy(metric: DistanceMetric::InnerProduct, extensionSchema: 'public');
            $sqlIp = SearchSql::exact($db, 'halfvec', $ipPolicy);
            self::assertStringContainsString('OPERATOR(public.<#>)', $sqlIp);
            self::assertStringContainsString('vector_documents_halfvec', $sqlIp);

            // Live pgvector InnerProduct query returns negative inner-product distances (<#>) and succeeds cleanly!
            $ipIndex = $f->index(policy: $ipPolicy);
            $f->queryResponse = static fn (D\AuthorizedSearchScope $scope, D\Query $q, D\EmbeddingSpace $space): QueryVector =>
                QueryVector::bind(new D\Vector([1.0, 0.0, 0.0], $space), $space->queryRole, $scope, $q);

            $result = $ipIndex->search($f->scope(), new D\Query('inner product query'), 2, Fixture::space());
            self::assertCount(2, $result->candidates);

            // Live pgvector Cosine query executes cleanly too.
            $cosIndex = $f->index(policy: $cosPolicy);
            $cosResult = $cosIndex->search($f->scope(), new D\Query('cosine query'), 2, Fixture::space());
            self::assertCount(2, $cosResult->candidates);
        });
    }
}

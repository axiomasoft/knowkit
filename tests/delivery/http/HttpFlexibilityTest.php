<?php

declare(strict_types=1);

namespace KnowKit\Tests\Delivery\Http;

require_once __DIR__ . '/Fixture.php';

use KnowKit\Application\Access\AccessContext;
use KnowKit\Domain as D;
use KnowKit\Http\Server as H;
use KnowKit\Http\Server\Limits\{RequestQuotas, ServerLimits};
use KnowKit\Port\{QuotaGate, QuotaLease};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('delivery:http')]
final class HttpFlexibilityTest extends TestCase
{
    public function testCustomQuotaGateOperationPoliciesServerLimitsObserverAndBasePath(): void
    {
        // 1. Custom QuotaGate + custom per-operation policy on RequestQuotas.
        $quotaCalls = [];
        $customGate = new class ($quotaCalls) implements QuotaGate {
            /** @param list<array{lane: string, concurrent: int, perMinute: int}> $calls */
            public function __construct(private array &$calls) {}

            public function acquire(D\TenantId $tenant, string $lane, int $concurrent, int $perMinute): QuotaLease
            {
                $this->calls[] = ['lane' => $lane, 'concurrent' => $concurrent, 'perMinute' => $perMinute];
                if ($concurrent === 99) {
                    throw new D\DomainFailure(D\Outcome::Unavailable, 'quota_exceeded');
                }
                return new class () implements QuotaLease {
                    public function release(): void {}
                };
            }
        };

        $quotas = new RequestQuotas(
            store: $customGate,
            operationPolicies: [
                'search' => ['lane' => 'search', 'concurrent' => 7, 'perMinute' => 123],
                'createKnowledgeBase' => ['lane' => 'ingest', 'concurrent' => 99, 'perMinute' => 10],
            ],
        );

        // 2. Post-auth HttpObserver spy (verifying it runs on auth success, isolates exceptions, and never runs when unauthenticated).
        $observed = [];
        $observer = new class ($observed) implements H\HttpObserver {
            /** @param list<string> $observed */
            public function __construct(private array &$observed) {}

            public function beforeExecute(AccessContext $context, H\Route $route, D\Ulid $requestId): void
            {
                $this->observed[] = 'before:' . $route->operation;
                throw new \RuntimeException('observer failure must be isolated');
            }

            public function afterResponse(AccessContext $context, H\Route $route, D\Ulid $requestId, int $status, int $durationMs): void
            {
                $this->observed[] = 'after:' . $route->operation . ':' . $status;
            }
        };

        // 3. ServerLimits (tight default body limit + custom retryAfterSeconds) + custom basePath '/api/v2'.
        $limits = new ServerLimits(
            defaultBodyBytes: 128,
            operationBodyBytes: ['addVersion' => 512],
            retryAfterSeconds: 17,
        );
        $contract = new H\Contract(basePath: '/api/v2');

        $f = new Fixture();
        $server = new H\Server(
            authenticator: $f,
            application: $f,
            contract: $contract,
            commands: new H\CommandFactory(Fixture::validator(), $f),
            ids: $f,
            quotas: $quotas,
            limits: $limits,
            observer: $observer,
        );

        // Authorized search under custom basePath '/api/v2' succeeds despite throwing observer!
        $ok = $server->handle(Fixture::request('/api/v2/search', ['query' => 'ok']));
        self::assertSame(200, $ok->status);
        self::assertSame([['lane' => 'search', 'concurrent' => 7, 'perMinute' => 123]], $quotaCalls);
        self::assertSame(['before:search', 'after:search:200'], $observed);

        // Tight body limit (128 bytes) rejects oversized search request with 413.
        $tooLarge = $server->handle(Fixture::request('/api/v2/search', ['query' => str_repeat('a', 200)]));
        self::assertSame(413, $tooLarge->status);

        // Quota exceeded returns 429 with custom Retry-After: 17!
        $limited = $server->handle(Fixture::request(
            '/api/v2/knowledge-bases',
            ['name' => 'KB', 'policyRef' => 'p:1', 'defaultRetrievalProfile' => 'postgres-fts-simple-v1'],
            ['Idempotency-Key' => 'k1', 'Expected-Epoch' => '0'],
        ));
        self::assertSame(429, $limited->status);
        self::assertSame('17', $limited->headers['Retry-After'] ?? null);

        // Security invariant: unauthenticated request MUST NOT invoke HttpObserver!
        $f->authenticated = false;
        $beforeCount = count($observed);
        $unauth = $server->handle(Fixture::request('/api/v2/search', ['query' => 'ok']));
        self::assertSame(401, $unauth->status);
        self::assertSame($beforeCount, count($observed));
    }

    public function testContractRejectsUnsafeBasePathsAndCachesPerKey(): void
    {
        $c1 = new H\Contract('/v1');
        $c2 = new H\Contract('/v1');
        $c3 = new H\Contract('/api/v2');
        self::assertSame($c1->document, $c2->document);
        self::assertSame('/api/v2', $c3->basePath);
        self::assertStringStartsWith('/api/v2/', $c3->routes()[0]->path);

        foreach (['v1', '/v1/', '/v1/../admin', '/v1?x=1', '/v1 bad', '/'] as $bad) {
            try {
                new H\Contract(basePath: $bad);
                self::fail("Expected InvalidArgumentException for basePath: $bad");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

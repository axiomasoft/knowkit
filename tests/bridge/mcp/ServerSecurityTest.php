<?php
declare(strict_types=1);

namespace KnowKit\Tests\Bridge\Mcp;

use KnowKit\Application\Access\DenyAll;
use KnowKit\Application\Access\ReceiptFactory;
use KnowKit\Application\Access\ScopedAllowPolicy;
use KnowKit\Bridge\Mcp\Server\AuthenticatedMcpContext;
use KnowKit\Bridge\Mcp\Server\CanonicalToolRegistry;
use KnowKit\Bridge\Mcp\Server\DirectivePromptHandler;
use KnowKit\Bridge\Mcp\Server\McpBackend;
use KnowKit\Bridge\Mcp\Server\McpScopeAuthenticator;
use KnowKit\Bridge\Mcp\Server\ResourceTemplateHandler;
use KnowKit\Bridge\Mcp\Server\StatelessMcpServer;
use KnowKit\Conformance\SchemaLoader;
use KnowKit\Domain\ActorId;
use KnowKit\Domain\Contract\HashDomain;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\Decimal;
use KnowKit\Domain\DecisionReceipt;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\InstanceId;
use KnowKit\Domain\KbId;
use KnowKit\Domain\Layers\DirectiveArtifact;
use KnowKit\Domain\Layers\DisclosureMode;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\QueryGrant;
use KnowKit\Domain\ResourceRef;
use KnowKit\Domain\Scope;
use KnowKit\Domain\Sha256;
use KnowKit\Domain\TenantId;
use KnowKit\Domain\Ulid;
use KnowKit\Domain\UtcInstant;
use KnowKit\Port\AccessPolicy;
use KnowKit\Port\Clock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/packages/core/conformance/autoload.php';

#[Group('bridge:mcp-server')]
final class ServerSecurityTest extends TestCase
{
    private const TENANT_ID = '01J00000000000000000000001';
    private const FOREIGN_TENANT_ID = '01J99999999999999999999999';
    private const KB_ID = '01J00000000000000000000002';
    private const ACTOR_ID = '01J00000000000000000000003';
    private const REVISION_ID = '01J00000000000000000000004';
    private const DIRECTIVE_ID = '01J00000000000000000000005';
    private const CITATION_ID = '01J00000000000000000000007';

    public function testNoToolExposesScopeOrTenantFieldsInSchema(): void
    {
        $registry = CanonicalToolRegistry::withDefaultTools($this->dummyBackend());
        $forbidden = ['tenantId', 'actorId', 'scope', 'grants', 'hostScopeHash'];

        foreach ($registry->listTools() as $tool) {
            self::assertFalse($tool['inputSchema']['additionalProperties']);
            foreach ($forbidden as $field) {
                self::assertArrayNotHasKey($field, $tool['inputSchema']['properties']);
            }
        }
    }

    public function testToolCallWithoutAccessPolicyIsDenied(): void
    {
        $this->assertAllCallsDenied($this->createServer(DisclosureMode::VerbatimAllowed));
    }

    public function testRejectsTenantIdSpoofingInToolArguments(): void
    {
        $server = $this->createServer(DisclosureMode::VerbatimAllowed);
        $response = $server->handle([
            'jsonrpc' => '2.0',
            'id' => 'req-attack-1',
            'method' => 'tools/call',
            'params' => [
                'name' => 'knowkit.search_layered',
                'arguments' => [
                    'query' => 'salaries',
                    'tenantId' => self::FOREIGN_TENANT_ID,
                ],
            ],
        ], ['authorization' => 'Bearer valid']);

        self::assertSame(-32602, $response['error']['code']);
        self::assertSame('unknown_field', $response['error']['message']);
        self::assertSame('unknown_field', $response['error']['data']['knowkitCode']);
        self::assertSame('tenantId', $response['error']['data']['field']);
    }

    public function testRejectsVerbatimReadUnitsAndCitationResourceUnderDerivedOnly(): void
    {
        $server = $this->createServer(DisclosureMode::DerivedOnly);
        $headers = ['authorization' => 'Bearer valid'];

        $readUnitsResp = $server->handle([
            'jsonrpc' => '2.0',
            'id' => 'req-attack-2',
            'method' => 'tools/call',
            'params' => [
                'name' => 'knowkit.read_units',
                'arguments' => [
                    'revisionId' => self::REVISION_ID,
                    'unitIds' => ['unit-1'],
                ],
            ],
        ], $headers);

        self::assertSame(-32003, $readUnitsResp['error']['code']);
        self::assertSame('verbatim_disclosure_forbidden', $readUnitsResp['error']['message']);
        self::assertSame('denied', $readUnitsResp['error']['data']['outcome']);

        $discloseR3Resp = $server->handle([
            'jsonrpc' => '2.0',
            'id' => 'req-attack-3',
            'method' => 'tools/call',
            'params' => [
                'name' => 'knowkit.disclose_evidence',
                'arguments' => [
                    'selectionToken' => str_repeat('a', 64),
                    'resolutionTier' => 'R3',
                ],
            ],
        ], $headers);
        self::assertSame(-32003, $discloseR3Resp['error']['code']);
        self::assertSame('verbatim_disclosure_forbidden', $discloseR3Resp['error']['message']);

        $citationResourceResp = $server->handle([
            'jsonrpc' => '2.0',
            'id' => 'req-attack-4',
            'method' => 'resources/read',
            'params' => [
                'uri' => 'knowkit://support_faq/' . self::KB_ID . '/citation/' . self::CITATION_ID,
            ],
        ], $headers);
        self::assertSame(-32003, $citationResourceResp['error']['code']);
        self::assertSame('verbatim_disclosure_forbidden', $citationResourceResp['error']['message']);
    }

    public function testAuthenticatesBeforeParsingBusinessArgumentsAndEnforcesFreshAccessPolicy(): void
    {
        $unauthServer = $this->createServer(DisclosureMode::VerbatimAllowed, failAuth: true);
        $unauthResp = $unauthServer->handle([
            'jsonrpc' => '2.0',
            'id' => 'req-unauth',
            'method' => 'tools/call',
            'params' => ['name' => 'knowkit.search_layered', 'arguments' => ['tenantId' => 'bad']],
        ], []);
        self::assertSame(-32003, $unauthResp['error']['code']);
        self::assertSame('unauthenticated', $unauthResp['error']['message']);

        $deniedPolicy = new class() implements AccessPolicy {
            public function authorizeQuery(Scope $scope): QueryGrant
            {
                throw new DomainFailure(Outcome::Denied, 'policy_denied');
            }

            public function decide(Scope $scope, ResourceRef $resource, Operation $operation): DecisionReceipt
            {
                throw new DomainFailure(Outcome::Denied, 'policy_denied');
            }
        };

        $policyDeniedServer = $this->createServer(DisclosureMode::VerbatimAllowed, policy: $deniedPolicy);
        $policyResp = $policyDeniedServer->handle([
            'jsonrpc' => '2.0',
            'id' => 'req-policy',
            'method' => 'tools/call',
            'params' => [
                'name' => 'knowkit.disclose_evidence',
                'arguments' => ['selectionToken' => str_repeat('a', 64), 'resolutionTier' => 'R1'],
            ],
        ], ['authorization' => 'Bearer valid']);
        self::assertSame(-32003, $policyResp['error']['code']);
        self::assertSame('policy_denied', $policyResp['error']['message']);
    }

    public function testDenyAllPolicyReceiptsRejectAllToolsAndResourceRead(): void
    {
        $validator = SchemaLoader::load(dirname(__DIR__, 3) . '/schemas');
        $clock = $this->fixedClock('2026-11-27T12:00:00Z');
        $denyAll = new DenyAll(new ReceiptFactory($validator, $clock));
        $server = $this->createServer(DisclosureMode::VerbatimAllowed, policy: $denyAll, clock: $clock);
        $this->assertAllCallsDenied($server);
    }

    private function assertAllCallsDenied(StatelessMcpServer $server): void
    {
        $headers = ['authorization' => 'Bearer valid'];
        $requests = [
            'knowkit.verify_grounding' => [
                'jsonrpc' => '2.0',
                'id' => 'deny-verify',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'knowkit.verify_grounding',
                    'arguments' => ['selectionToken' => 'selection', 'responseText' => 'answer', 'citations' => []],
                ],
            ],
            'knowkit.disclose_evidence' => [
                'jsonrpc' => '2.0',
                'id' => 'deny-disclose',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'knowkit.disclose_evidence',
                    'arguments' => ['selectionToken' => str_repeat('a', 64), 'resolutionTier' => 'R1'],
                ],
            ],
            'knowkit.navigate_outline' => [
                'jsonrpc' => '2.0',
                'id' => 'deny-navigate',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'knowkit.navigate_outline',
                    'arguments' => ['revisionId' => self::REVISION_ID],
                ],
            ],
            'knowkit.read_units' => [
                'jsonrpc' => '2.0',
                'id' => 'deny-read-units',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'knowkit.read_units',
                    'arguments' => ['revisionId' => self::REVISION_ID, 'unitIds' => ['unit-1']],
                ],
            ],
            'knowkit.search_layered' => [
                'jsonrpc' => '2.0',
                'id' => 'deny-search',
                'method' => 'tools/call',
                'params' => [
                    'name' => 'knowkit.search_layered',
                    'arguments' => ['query' => 'salaries'],
                ],
            ],
            'resources/list' => [
                'jsonrpc' => '2.0',
                'id' => 'deny-resource-list',
                'method' => 'resources/list',
                'params' => [],
            ],
            'resources/read' => [
                'jsonrpc' => '2.0',
                'id' => 'deny-resource-read',
                'method' => 'resources/read',
                'params' => [
                    'uri' => 'knowkit://support_faq/' . self::KB_ID . '/outline/' . self::REVISION_ID,
                ],
            ],
            'prompts/list' => [
                'jsonrpc' => '2.0',
                'id' => 'deny-prompts-list',
                'method' => 'prompts/list',
                'params' => [],
            ],
            'prompts/get' => [
                'jsonrpc' => '2.0',
                'id' => 'deny-prompts-get',
                'method' => 'prompts/get',
                'params' => ['name' => 'knowkit.directive.' . self::DIRECTIVE_ID . '.v1'],
            ],
        ];

        foreach ($requests as $label => $request) {
            $resp = $server->handle($request, $headers);
            self::assertSame(-32003, $resp['error']['code'], $label);
            self::assertSame('policy_denied', $resp['error']['message'], $label);
            self::assertSame('denied', $resp['error']['data']['outcome'], $label);
        }
    }

    public function testRejectsCrossInstanceResourceReadAndCrossTenantPrompt(): void
    {
        $clock = $this->fixedClock('2026-11-27T12:00:00Z');
        $policy = $this->allowPolicy(DisclosureMode::VerbatimAllowed, $clock);
        $server = $this->createServer(DisclosureMode::VerbatimAllowed, policy: $policy, clock: $clock);
        $headers = ['authorization' => 'Bearer valid'];

        $crossInstance = $server->handle([
            'jsonrpc' => '2.0',
            'id' => 'req-cross-inst',
            'method' => 'resources/read',
            'params' => [
                'uri' => 'knowkit://enterprise_kb/' . self::KB_ID . '/outline/' . self::REVISION_ID,
            ],
        ], $headers);
        self::assertSame(-32003, $crossInstance['error']['code']);
        self::assertSame('scope_mismatch', $crossInstance['error']['message']);

        $crossTenantPrompt = $server->handle([
            'jsonrpc' => '2.0',
            'id' => 'req-cross-prompt',
            'method' => 'prompts/get',
            'params' => ['name' => 'knowkit.directive.' . self::DIRECTIVE_ID . '.v1'],
        ], $headers);
        self::assertSame(-32003, $crossTenantPrompt['error']['code']);
        self::assertSame('prompt_not_found', $crossTenantPrompt['error']['message']);
    }

    public function testStaleOrExpiredQueryGrantAndReceiptFailClosedInMcpHandlers(): void
    {
        $issueClock = $this->fixedClock('2026-11-27T12:00:00Z');
        $staleClock = $this->fixedClock('2026-11-27T12:00:10Z');
        $expiredClock = $this->fixedClock('2026-11-27T12:10:00Z');
        $allowAtIssue = $this->allowPolicy(DisclosureMode::VerbatimAllowed, $issueClock);
        $headers = ['authorization' => 'Bearer valid'];

        // Stale receipt (> 5s after checkedAt) rejects search, resources/list, and prompts/list.
        $staleServer = $this->createServer(DisclosureMode::VerbatimAllowed, policy: $allowAtIssue, clock: $staleClock);
        foreach ([
            ['method' => 'tools/call', 'params' => ['name' => 'knowkit.search_layered', 'arguments' => ['query' => 'refunds']]],
            ['method' => 'resources/list', 'params' => []],
            ['method' => 'prompts/list', 'params' => []],
        ] as $call) {
            $resp = $staleServer->handle(['jsonrpc' => '2.0', 'id' => 'stale', ...$call], $headers);
            self::assertSame(-32003, $resp['error']['code']);
            self::assertSame('POLICY_CHANGED', $resp['error']['message']);
        }

        // Stale grantEpoch and expired QueryGrant (even with fresh receipt) fail closed in knowkit.search_layered.
        $validator = SchemaLoader::load(dirname(__DIR__, 3) . '/schemas');
        foreach ([
            ['grantEpoch' => '999', 'expiresAt' => '2026-11-27T12:05:00Z'],
            ['grantEpoch' => '1', 'expiresAt' => '2026-11-27T11:59:59Z'],
        ] as $badGrantSpec) {
            $badGrantPolicy = new class($allowAtIssue, $validator, $badGrantSpec['grantEpoch'], $badGrantSpec['expiresAt']) implements AccessPolicy {
                public function __construct(
                    private readonly AccessPolicy $inner,
                    private readonly \KnowKit\Domain\Contract\ContractValidator $validator,
                    private readonly string $grantEpoch,
                    private readonly string $expiresAt,
                ) {}

                public function authorizeQuery(Scope $scope): QueryGrant
                {
                    return new QueryGrant(new JsonObject([
                        'allowedCollectionIds' => [],
                        'allowedSourceVersionIds' => [],
                        'grantEpoch' => $this->grantEpoch,
                        'policyBindingDigest' => str_repeat('a', 64),
                        'expiresAt' => $this->expiresAt,
                    ]), $this->validator);
                }

                public function decide(Scope $scope, ResourceRef $resource, Operation $operation): DecisionReceipt
                {
                    return $this->inner->decide($scope, $resource, $operation);
                }
            };
            $badGrantServer = $this->createServer(DisclosureMode::VerbatimAllowed, policy: $badGrantPolicy, clock: $issueClock);
            $resp = $badGrantServer->handle([
                'jsonrpc' => '2.0',
                'id' => 'grant-check',
                'method' => 'tools/call',
                'params' => ['name' => 'knowkit.search_layered', 'arguments' => ['query' => 'refunds']],
            ], $headers);
            self::assertSame(-32003, $resp['error']['code']);
            self::assertSame('POLICY_CHANGED', $resp['error']['message']);
        }

        // Expired clock also fails closed with POLICY_CHANGED.
        $expiredServer = $this->createServer(DisclosureMode::VerbatimAllowed, policy: $allowAtIssue, clock: $expiredClock);
        $expiredResp = $expiredServer->handle([
            'jsonrpc' => '2.0',
            'id' => 'expired',
            'method' => 'tools/call',
            'params' => ['name' => 'knowkit.search_layered', 'arguments' => ['query' => 'refunds']],
        ], $headers);
        self::assertSame(-32003, $expiredResp['error']['code']);
        self::assertSame('POLICY_CHANGED', $expiredResp['error']['message']);
    }

    public function testCitationResourceRejectsInvalidIdsAndAuthorizesSpecificCitation(): void
    {
        $clock = $this->fixedClock('2026-11-27T12:00:00Z');
        $inner = $this->allowPolicy(DisclosureMode::VerbatimAllowed, $clock);
        $seen = [];
        $recordingPolicy = new class($inner, $seen) implements AccessPolicy {
            /** @param list<ResourceRef> $seen */
            public function __construct(
                private readonly AccessPolicy $inner,
                public array &$seen,
            ) {}

            public function authorizeQuery(Scope $scope): QueryGrant
            {
                return $this->inner->authorizeQuery($scope);
            }

            public function decide(Scope $scope, ResourceRef $resource, Operation $operation): DecisionReceipt
            {
                $this->seen[] = $resource;

                return $this->inner->decide($scope, $resource, $operation);
            }
        };

        $server = $this->createServer(DisclosureMode::VerbatimAllowed, policy: $recordingPolicy, clock: $clock);
        $headers = ['authorization' => 'Bearer valid'];

        foreach ([
            'knowkit://support_faq/' . self::KB_ID . '/citation/../secret',
            'knowkit://support_faq/' . self::KB_ID . '/citation/not-a-ulid',
            'knowkit://support_faq/' . self::KB_ID . "/citation/bad\nid",
        ] as $badUri) {
            $resp = $server->handle([
                'jsonrpc' => '2.0',
                'id' => 'bad-cit',
                'method' => 'resources/read',
                'params' => ['uri' => $badUri],
            ], $headers);
            self::assertSame(-32602, $resp['error']['code'], $badUri);
            self::assertSame('invalid_resource_uri', $resp['error']['message'], $badUri);
        }
        self::assertSame([], $seen);

        $okResp = $server->handle([
            'jsonrpc' => '2.0',
            'id' => 'ok-cit',
            'method' => 'resources/read',
            'params' => ['uri' => 'knowkit://support_faq/' . self::KB_ID . '/citation/' . self::CITATION_ID],
        ], $headers);
        self::assertArrayHasKey('result', $okResp);
        self::assertCount(1, $seen);
        self::assertSame('resource', $seen[0]->kind);
        self::assertSame(self::CITATION_ID, $seen[0]->id->value);
    }

    public function testUncaughtBackendThrowableReturnsSanitizedInternalError(): void
    {
        $clock = $this->fixedClock('2026-11-27T12:00:00Z');
        $policy = $this->allowPolicy(DisclosureMode::VerbatimAllowed, $clock);
        $throwingBackend = new class() implements McpBackend {
            public function navigateOutline(AuthenticatedMcpContext $context, string $revisionId, int $maxDepth, int $limit): array
            {
                throw new \RuntimeException('DB_PASSWORD=super_secret_leak_value');
            }

            public function searchLayered(AuthenticatedMcpContext $context, string $query, ?string $stackId, int $topK): array
            {
                throw new \RuntimeException('DB_PASSWORD=super_secret_leak_value');
            }

            public function discloseEvidence(AuthenticatedMcpContext $context, string $selectionToken, ResolutionTier $tier, int $maxFragments): array { return []; }
            public function readUnits(AuthenticatedMcpContext $context, string $revisionId, array $unitIds): array { return []; }
            public function verifyGrounding(AuthenticatedMcpContext $context, string $selectionToken, string $responseText, array $citations): array { return []; }
            public function listResources(AuthenticatedMcpContext $context): array { return []; }
            public function readOutlineResource(AuthenticatedMcpContext $context, string $kb, string $revision): array { return []; }
            public function readDigestResource(AuthenticatedMcpContext $context, string $kb, string $artifactId): array { return []; }
            public function readCitationResource(AuthenticatedMcpContext $context, string $kb, string $citationId): array { return []; }
        };

        $server = $this->createServer(DisclosureMode::VerbatimAllowed, policy: $policy, clock: $clock, backend: $throwingBackend);
        $headers = ['authorization' => 'Bearer valid'];
        $req = [
            'jsonrpc' => '2.0',
            'id' => 'boom-1',
            'method' => 'tools/call',
            'params' => ['name' => 'knowkit.search_layered', 'arguments' => ['query' => 'refunds']],
        ];

        $resp = $server->handle($req, $headers);
        self::assertSame(-32603, $resp['error']['code']);
        self::assertSame('internal_error', $resp['error']['message']);
        self::assertSame(['knowkitCode' => 'internal_error'], $resp['error']['data']);
        self::assertStringNotContainsString('super_secret_leak_value', json_encode($resp, JSON_THROW_ON_ERROR));

        $raw = $server->handleJson(json_encode($req, JSON_THROW_ON_ERROR), $headers);
        self::assertStringContainsString('"internal_error"', $raw);
        self::assertStringNotContainsString('super_secret_leak_value', $raw);
    }

    private function fixedClock(string $iso): Clock
    {
        return new class($iso) implements Clock {
            public function __construct(private readonly string $iso) {}

            public function now(): UtcInstant
            {
                return new UtcInstant($this->iso);
            }
        };
    }

    private function allowPolicy(DisclosureMode $mode, Clock $clock): AccessPolicy
    {
        return new ScopedAllowPolicy(
            InstanceId::fromString('support_faq'),
            new TenantId(self::TENANT_ID),
            new Ulid(self::KB_ID),
            new Sha256(str_repeat('a', 64)),
            $clock,
            SchemaLoader::load(dirname(__DIR__, 3) . '/schemas'),
            $mode,
        );
    }

    private function createServer(
        DisclosureMode $mode,
        bool $failAuth = false,
        ?AccessPolicy $policy = null,
        ?Clock $clock = null,
        ?McpBackend $backend = null,
    ): StatelessMcpServer {
        $scope = new Scope(
            new TenantId(self::TENANT_ID),
            new KbId(self::KB_ID),
            new ActorId(self::ACTOR_ID),
            'support.answer',
            new Decimal('1'),
            new Sha256(str_repeat('a', 64)),
        );
        $context = new AuthenticatedMcpContext(
            InstanceId::fromString('support_faq'),
            $scope,
            ['mcp:support'],
            $mode,
        );
        $auth = new class($context, $failAuth) implements McpScopeAuthenticator {
            public function __construct(
                private readonly AuthenticatedMcpContext $ctx,
                private readonly bool $failAuth,
            ) {}

            public function authenticate(array $transportHeaders): AuthenticatedMcpContext
            {
                if ($this->failAuth || !isset($transportHeaders['authorization'])) {
                    throw new DomainFailure(Outcome::Denied, 'unauthenticated');
                }

                return $this->ctx;
            }
        };

        $foreignDirective = new DirectiveArtifact(
            tenantId: new TenantId(self::FOREIGN_TENANT_ID),
            directiveId: new Ulid(self::DIRECTIVE_ID),
            version: 1,
            title: 'Foreign Directive',
            contentFormat: 'compact_markdown',
            body: 'Foreign rules',
            bodyDigest: new Sha256(hash('sha256', 'Foreign rules')),
            lockedRules: new JsonObject(['refund.max_days' => 999]),
            promotedBy: new ActorId(self::ACTOR_ID),
            promotedAt: new UtcInstant('2026-11-27T10:00:00Z'),
            derivedFrom: [],
            approvalDigest: new Sha256(str_repeat('b', 64)),
        );

        $backend ??= $this->dummyBackend();

        return new StatelessMcpServer(
            $auth,
            CanonicalToolRegistry::withDefaultTools($backend, $policy, $clock),
            new ResourceTemplateHandler($backend, $policy, $clock),
            new DirectivePromptHandler([$foreignDirective], $policy, $clock),
        );
    }

    private function dummyBackend(): McpBackend
    {
        return new class() implements McpBackend {
            public function navigateOutline(AuthenticatedMcpContext $context, string $revisionId, int $maxDepth, int $limit): array
            {
                return [];
            }

            public function searchLayered(AuthenticatedMcpContext $context, string $query, ?string $stackId, int $topK): array
            {
                return ['selectionToken' => str_repeat('a', 64), 'candidatesMeta' => []];
            }

            public function discloseEvidence(AuthenticatedMcpContext $context, string $selectionToken, ResolutionTier $tier, int $maxFragments): array
            {
                return ['fragments' => []];
            }

            public function readUnits(AuthenticatedMcpContext $context, string $revisionId, array $unitIds): array
            {
                return ['units' => []];
            }

            public function verifyGrounding(AuthenticatedMcpContext $context, string $selectionToken, string $responseText, array $citations): array
            {
                return ['grounded' => true];
            }

            public function listResources(AuthenticatedMcpContext $context): array
            {
                return [];
            }

            public function readOutlineResource(AuthenticatedMcpContext $context, string $kb, string $revision): array
            {
                return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}'];
            }

            public function readDigestResource(AuthenticatedMcpContext $context, string $kb, string $artifactId): array
            {
                return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}'];
            }

            public function readCitationResource(AuthenticatedMcpContext $context, string $kb, string $citationId): array
            {
                return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}'];
            }
        };
    }
}

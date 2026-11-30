<?php
declare(strict_types=1);

namespace KnowKit\Tests\Bridge\Mcp;

require_once dirname(__DIR__, 3) . '/packages/core/conformance/autoload.php';

use KnowKit\Application\Access\ScopedAllowPolicy;
use KnowKit\Bridge\Mcp\Server\AuthenticatedMcpContext;
use KnowKit\Bridge\Mcp\Server\CanonicalToolRegistry;
use KnowKit\Bridge\Mcp\Server\CitationDocumentResolver;
use KnowKit\Bridge\Mcp\Server\DirectivePromptHandler;
use KnowKit\Bridge\Mcp\Server\McpBackend;
use KnowKit\Bridge\Mcp\Server\McpScopeAuthenticator;
use KnowKit\Bridge\Mcp\Server\McpTool;
use KnowKit\Bridge\Mcp\Server\McpToolSlot;
use KnowKit\Bridge\Mcp\Server\McpToolWithAnnotations;
use KnowKit\Bridge\Mcp\Server\ResourceTemplateHandler;
use KnowKit\Bridge\Mcp\Server\StatelessMcpServer;
use KnowKit\Conformance\SchemaLoader;
use KnowKit\Contracts\EvidenceAclChecker;
use KnowKit\Domain\ActorId;
use KnowKit\Domain\Decimal;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\InstanceId;
use KnowKit\Domain\KbId;
use KnowKit\Domain\Layers\DisclosureMode;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\ResourceRef;
use KnowKit\Domain\Scope;
use KnowKit\Domain\Sha256;
use KnowKit\Domain\SourceId;
use KnowKit\Domain\TenantId;
use KnowKit\Domain\Ulid;
use KnowKit\Domain\UtcInstant;
use KnowKit\Port\AccessPolicy;
use KnowKit\Port\Clock;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('bridge:mcp-server')]
final class McpDualVersionNegotiationTest extends TestCase
{
    private const TENANT_ID = '01J00000000000000000000001';
    private const KB_ID = '01J00000000000000000000002';
    private const ACTOR_ID = '01J00000000000000000000003';
    private const REVISION_ID = '01J00000000000000000000004';
    private const ALLOWED_SOURCE_ID = '01J00000000000000000000011';
    private const REVOKED_SOURCE_ID = '01J00000000000000000000012';
    private const CITATION_ID = '01J00000000000000000000013';

    public function testRevision20260728IsPrimaryAndLegacy20251125InitializeShimWorksWithoutHeaders(): void
    {
        self::assertSame('2026-07-28', StatelessMcpServer::PRIMARY_PROTOCOL_VERSION);
        self::assertSame('2026-07-28', StatelessMcpServer::PROTOCOL_VERSION);
        self::assertSame('2025-11-25', StatelessMcpServer::LEGACY_PROTOCOL_VERSION);

        $server = $this->createServer(DisclosureMode::VerbatimAllowed);

        // 2026-07-28: Mcp-Method required on all POST; Mcp-Name MUST NOT be required on server/discover or tools/list
        $discover = $server->handleHttp([
            'jsonrpc' => '2.0',
            'id' => 'd1',
            'method' => 'server/discover',
            'params' => [],
        ], [
            'Authorization' => 'Bearer valid',
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'server/discover',
        ]);
        self::assertSame(200, $discover['status']);
        self::assertSame('2026-07-28', $discover['body']['result']['protocolVersion']);
        self::assertSame('2026-07-28', $discover['headers']['MCP-Protocol-Version']);

        $list = $server->handleHttp([
            'jsonrpc' => '2.0',
            'id' => 'l1',
            'method' => 'tools/list',
            'params' => [],
        ], [
            'Authorization' => 'Bearer valid',
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/list',
        ]);
        self::assertSame(200, $list['status']);
        self::assertSame(['readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint'], array_keys($list['body']['result']['tools'][0]['annotations']));

        // 2025-11-25: accepts initialize, tools/list, tools/call without Mcp-Method / Mcp-Name
        $init = $server->handleHttp([
            'jsonrpc' => '2.0',
            'id' => 'i1',
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-11-25'],
        ], ['Authorization' => 'Bearer valid']);
        self::assertSame(200, $init['status']);
        self::assertSame('2025-11-25', $init['body']['result']['protocolVersion']);

        $legacyList = $server->handleHttp([
            'jsonrpc' => '2.0',
            'id' => 'l25',
            'method' => 'tools/list',
            'params' => [],
        ], [
            'Authorization' => 'Bearer valid',
            'MCP-Protocol-Version' => '2025-11-25',
        ]);
        self::assertSame(200, $legacyList['status']);

        $legacyCall = $server->handleHttp([
            'jsonrpc' => '2.0',
            'id' => 'c25',
            'method' => 'tools/call',
            'params' => ['name' => 'knowkit.search_layered', 'arguments' => ['query' => 'refund']],
        ], [
            'Authorization' => 'Bearer valid',
            'MCP-Protocol-Version' => '2025-11-25',
        ]);
        self::assertSame(200, $legacyCall['status']);
        self::assertSame('complete', $legacyCall['body']['result']['resultType']);
    }

    public function testRejectsRetired20260326UnknownVersionsAndHeaderMismatchBeforeDispatch(): void
    {
        $authCalls = 0;
        $server = $this->createServer(DisclosureMode::VerbatimAllowed, onAuth: static function () use (&$authCalls): void {
            ++$authCalls;
        });

        $cases = [
            'retired 2026-03-26' => [
                ['jsonrpc' => '2.0', 'id' => 'e1', 'method' => 'server/discover', 'params' => []],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2026-03-26', 'Mcp-Method' => 'server/discover'],
            ],
            'unknown revision' => [
                ['jsonrpc' => '2.0', 'id' => 'e2', 'method' => 'tools/list', 'params' => []],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2029-01-01', 'Mcp-Method' => 'tools/list'],
            ],
            'missing Mcp-Method on 2026-07-28' => [
                ['jsonrpc' => '2.0', 'id' => 'e3', 'method' => 'tools/list', 'params' => []],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2026-07-28'],
            ],
            'mismatched Mcp-Method on 2026-07-28' => [
                ['jsonrpc' => '2.0', 'id' => 'e4', 'method' => 'tools/list', 'params' => []],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call'],
            ],
            'missing Mcp-Name on tools/call 2026-07-28' => [
                ['jsonrpc' => '2.0', 'id' => 'e5', 'method' => 'tools/call', 'params' => ['name' => 'knowkit.search_layered', 'arguments' => ['query' => 'x']]],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call'],
            ],
            'mismatched Mcp-Name on 2025-11-25' => [
                ['jsonrpc' => '2.0', 'id' => 'e6', 'method' => 'tools/call', 'params' => ['name' => 'knowkit.search_layered', 'arguments' => ['query' => 'x']]],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2025-11-25', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'knowkit.read_units'],
            ],
            'initialize unsupported params.protocolVersion despite valid header' => [
                ['jsonrpc' => '2.0', 'id' => 'e7', 'method' => 'initialize', 'params' => ['protocolVersion' => '2024-11-05']],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'initialize'],
            ],
            'initialize retired params.protocolVersion despite valid header' => [
                ['jsonrpc' => '2.0', 'id' => 'e8', 'method' => 'initialize', 'params' => ['protocolVersion' => '2026-03-26']],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'initialize'],
            ],
            'initialize conflicting header and params.protocolVersion' => [
                ['jsonrpc' => '2.0', 'id' => 'e9', 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25']],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'initialize'],
            ],
            'initialize null params.protocolVersion despite valid header' => [
                ['jsonrpc' => '2.0', 'id' => 'e-null', 'method' => 'initialize', 'params' => ['protocolVersion' => null]],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'initialize'],
            ],
            'stray Mcp-Name on tools/list 2026-07-28' => [
                ['jsonrpc' => '2.0', 'id' => 'e10', 'method' => 'tools/list', 'params' => []],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list', 'Mcp-Name' => 'knowkit.search_layered'],
            ],
            'stray Mcp-Name on tools/list 2025-11-25' => [
                ['jsonrpc' => '2.0', 'id' => 'e11', 'method' => 'tools/list', 'params' => []],
                ['Authorization' => 'Bearer valid', 'MCP-Protocol-Version' => '2025-11-25', 'Mcp-Name' => 'knowkit.search_layered'],
            ],
            'stray Mcp-Name on initialize 2025-11-25' => [
                ['jsonrpc' => '2.0', 'id' => 'e12', 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25']],
                ['Authorization' => 'Bearer valid', 'Mcp-Name' => 'knowkit.search_layered'],
            ],
        ];

        foreach ($cases as $label => [$req, $hdrs]) {
            $resp = $server->handleHttp($req, $hdrs);
            self::assertSame(400, $resp['status'], $label);
            self::assertSame(-32020, $resp['body']['error']['code'], $label);
        }
        self::assertSame(0, $authCalls, 'Header and revision failures must reject before authentication/dispatch');
    }

    public function testCacheScopesMrtrResultTypeSlotAndDualNarrowing(): void
    {
        foreach (['global', 'tenant', 'principal', 'none'] as $scope) {
            $s = $this->createServer(DisclosureMode::DerivedOnly, cacheScope: $scope);
            $r = $s->handle(
                ['jsonrpc' => '2.0', 'id' => 'c-' . $scope, 'method' => 'tools/list', 'params' => []],
                ['authorization' => 'Bearer valid', 'mcp-protocol-version' => '2026-07-28', 'mcp-method' => 'tools/list'],
            );
            $names = array_column($r['result']['tools'], 'name');
            // Dual-narrowing: read_units hidden under DerivedOnly
            self::assertNotContains('knowkit.read_units', $names);
            self::assertSame($scope, $r['result']['cache']['cacheScope']);
            if ($scope === 'none') {
                self::assertSame(0, $r['result']['cache']['ttlMs']);
            }
        }

        // Deprecated 'catalog' scope must fail closed
        try {
            $this->createServer(DisclosureMode::VerbatimAllowed, cacheScope: 'catalog');
            self::fail('Removed cacheScope catalog was accepted');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }

        // Packman slot registration + MRTR input_required resultType
        $slotTool = new class() implements McpTool, McpToolWithAnnotations {
            public function name(): string { return 'knowkit.interactive_slot_probe'; }
            public function description(): string { return 'Prompts for missing input'; }
            public function inputSchema(): array
            {
                return [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['topic'],
                    'properties' => ['topic' => ['type' => 'string', 'minLength' => 1]],
                ];
            }
            public function annotations(): array
            {
                return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
            }
            public function execute(AuthenticatedMcpContext $context, array $arguments): array
            {
                return ['resultType' => 'input_required', 'prompt' => 'Specify subtopic'];
            }
        };

        $slot = new class($slotTool) implements McpToolSlot {
            public function __construct(private readonly McpTool $tool) {}
            public function tools(): array { return [$this->tool]; }
        };

        $registryRef = new \ReflectionClass(CanonicalToolRegistry::class);
        $attrs = $registryRef->getAttributes(Spi::class);
        self::assertCount(1, $attrs);

        $server = $this->createServer(DisclosureMode::VerbatimAllowed, slot: $slot);
        $resp = $server->handle(
            [
                'jsonrpc' => '2.0',
                'id' => 'mrtr-1',
                'method' => 'tools/call',
                'params' => ['name' => 'knowkit.interactive_slot_probe', 'arguments' => ['topic' => 'docs']],
            ],
            [
                'authorization' => 'Bearer valid',
                'mcp-protocol-version' => '2026-07-28',
                'mcp-method' => 'tools/call',
                'mcp-name' => 'knowkit.interactive_slot_probe',
            ],
        );
        self::assertSame('input_required', $resp['result']['resultType']);
    }

    public function testRecursiveBoundaryKeyAndFloatLintRejectsNestedAndCaseInsensitiveInputs(): void
    {
        $tool = new class() implements McpTool {
            public function name(): string { return 'knowkit.nested_payload_tool'; }
            public function description(): string { return 'Accepts safe nested filter object'; }
            public function inputSchema(): array
            {
                return [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['filter'],
                    'properties' => [
                        'filter' => [
                            'type' => 'object',
                            'additionalProperties' => true,
                        ],
                    ],
                ];
            }
            public function execute(AuthenticatedMcpContext $context, array $arguments): array { return ['ok' => true]; }
        };

        $registry = CanonicalToolRegistry::withDefaultTools($this->dummyBackend());
        try {
            $registry->register($tool);
            self::fail('Nested object without additionalProperties=false must fail lint');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }

        $safeNestedTool = new class() implements McpTool {
            public function name(): string { return 'knowkit.nested_filter'; }
            public function description(): string { return 'Accepts bounded nested filter'; }
            public function inputSchema(): array
            {
                return [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['filter'],
                    'properties' => [
                        'filter' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [
                                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                            ],
                        ],
                    ],
                ];
            }
            public function execute(AuthenticatedMcpContext $context, array $arguments): array { return ['ok' => true]; }
        };
        $registry->register($safeNestedTool);

        $server = $this->createServer(DisclosureMode::VerbatimAllowed, registry: $registry);
        $attacks = [
            ['filter' => ['limit' => 10, 'tenant_id' => self::TENANT_ID]],
            ['filter' => ['limit' => 10, 'AccountId' => 'acct-1']],
            ['filter' => ['limit' => 10, 'active_role_id' => 'admin']],
            ['filter' => ['limit' => 10, 'COMPANY_ID' => 'c1']],
            ['filter' => ['limit' => 1.5]],
        ];

        foreach ($attacks as $idx => $args) {
            $resp = $server->handle(
                [
                    'jsonrpc' => '2.0',
                    'id' => 'atk-' . $idx,
                    'method' => 'tools/call',
                    'params' => ['name' => 'knowkit.nested_filter', 'arguments' => $args],
                ],
                [
                    'authorization' => 'Bearer valid',
                    'mcp-protocol-version' => '2026-07-28',
                    'mcp-method' => 'tools/call',
                    'mcp-name' => 'knowkit.nested_filter',
                ],
            );
            self::assertSame(-32602, $resp['error']['code'], 'Attack #' . $idx);
        }
    }

    public function testLiveEvidenceAclRevocationYieldsZeroLeak(): void
    {
        $revoked = false;
        $batchCalls = 0;
        $aclChecker = $this->createAclChecker($revoked, $batchCalls);

        $server = $this->createServer(DisclosureMode::VerbatimAllowed, aclChecker: $aclChecker);
        $headers = [
            'authorization' => 'Bearer valid',
            'mcp-protocol-version' => '2026-07-28',
            'mcp-method' => 'tools/call',
            'mcp-name' => 'knowkit.disclose_evidence',
        ];
        $req = [
            'jsonrpc' => '2.0',
            'id' => 'acl-1',
            'method' => 'tools/call',
            'params' => [
                'name' => 'knowkit.disclose_evidence',
                'arguments' => ['selectionToken' => str_repeat('a', 64), 'resolutionTier' => 'R2'],
            ],
        ];

        $ok = $server->handle($req, $headers);
        $fragments = $ok['result']['structuredContent']['fragments'];
        self::assertCount(1, $fragments);
        self::assertSame(self::ALLOWED_SOURCE_ID, $fragments[0]['sourceId']);
        self::assertSame(1, $batchCalls, 'Fragment document ACL must execute as a single batch call');

        $revoked = true;
        $denied = $server->handle($req, $headers);
        self::assertSame(-32003, $denied['error']['code']);
        self::assertSame('acl_revoked', $denied['error']['message']);
    }

    public function testDiscloseEvidenceAndCitationResourceFailClosedWithoutAclChecker(): void
    {
        $server = $this->createServer(DisclosureMode::VerbatimAllowed, aclChecker: null);

        $disclose = $server->handle([
            'jsonrpc' => '2.0',
            'id' => 'no-acl-1',
            'method' => 'tools/call',
            'params' => [
                'name' => 'knowkit.disclose_evidence',
                'arguments' => ['selectionToken' => str_repeat('a', 64), 'resolutionTier' => 'R2'],
            ],
        ], [
            'authorization' => 'Bearer valid',
            'mcp-protocol-version' => '2026-07-28',
            'mcp-method' => 'tools/call',
            'mcp-name' => 'knowkit.disclose_evidence',
        ]);
        self::assertSame(-32003, $disclose['error']['code']);
        self::assertSame('acl_checker_required', $disclose['error']['message']);

        $citation = $server->handle([
            'jsonrpc' => '2.0',
            'id' => 'no-acl-2',
            'method' => 'resources/read',
            'params' => [
                'uri' => 'knowkit://support_faq/' . self::KB_ID . '/citation/' . self::CITATION_ID,
            ],
        ], [
            'authorization' => 'Bearer valid',
            'mcp-protocol-version' => '2026-07-28',
            'mcp-method' => 'resources/read',
        ]);
        self::assertSame(-32003, $citation['error']['code']);
        self::assertSame('acl_checker_required', $citation['error']['message']);
    }

    public function testDiscloseEvidenceRejectsUnexpectedEnvelopeAndUnverifiableFragments(): void
    {
        $revoked = false;
        $batchCalls = 0;
        $aclChecker = $this->createAclChecker($revoked, $batchCalls);

        $unexpectedBackend = new class(self::ALLOWED_SOURCE_ID) extends \stdClass implements McpBackend {
            public function __construct(private readonly string $allowedSourceId) {}
            public function navigateOutline(AuthenticatedMcpContext $context, string $revisionId, int $maxDepth, int $limit): array { return []; }
            public function searchLayered(AuthenticatedMcpContext $context, string $query, ?string $stackId, int $topK): array { return ['selectionToken' => str_repeat('a', 64), 'candidatesMeta' => []]; }
            public function discloseEvidence(AuthenticatedMcpContext $context, string $selectionToken, ResolutionTier $tier, int $maxFragments): array
            {
                return [
                    'fragments' => [['alias' => '[#1]', 'sourceId' => $this->allowedSourceId]],
                    'rawUnits' => [['text' => 'bypass']],
                ];
            }
            public function readUnits(AuthenticatedMcpContext $context, string $revisionId, array $unitIds): array { return ['units' => []]; }
            public function verifyGrounding(AuthenticatedMcpContext $context, string $selectionToken, string $responseText, array $citations): array { return ['grounded' => true]; }
            public function listResources(AuthenticatedMcpContext $context): array { return []; }
            public function readOutlineResource(AuthenticatedMcpContext $context, string $kb, string $revision): array { return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}']; }
            public function readDigestResource(AuthenticatedMcpContext $context, string $kb, string $artifactId): array { return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}']; }
            public function readCitationResource(AuthenticatedMcpContext $context, string $kb, string $citationId): array { return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}']; }
        };

        $server = $this->createServer(DisclosureMode::VerbatimAllowed, aclChecker: $aclChecker, backend: $unexpectedBackend);
        $headers = [
            'authorization' => 'Bearer valid',
            'mcp-protocol-version' => '2026-07-28',
            'mcp-method' => 'tools/call',
            'mcp-name' => 'knowkit.disclose_evidence',
        ];
        $unexpected = $server->handle([
            'jsonrpc' => '2.0',
            'id' => 'env-1',
            'method' => 'tools/call',
            'params' => [
                'name' => 'knowkit.disclose_evidence',
                'arguments' => ['selectionToken' => str_repeat('a', 64), 'resolutionTier' => 'R2'],
            ],
        ], $headers);
        self::assertSame(-32003, $unexpected['error']['code']);
        self::assertSame('unexpected_evidence_payload', $unexpected['error']['message']);

        $unverifiableBackend = new class() implements McpBackend {
            public function navigateOutline(AuthenticatedMcpContext $context, string $revisionId, int $maxDepth, int $limit): array { return []; }
            public function searchLayered(AuthenticatedMcpContext $context, string $query, ?string $stackId, int $topK): array { return ['selectionToken' => str_repeat('a', 64), 'candidatesMeta' => []]; }
            public function discloseEvidence(AuthenticatedMcpContext $context, string $selectionToken, ResolutionTier $tier, int $maxFragments): array
            {
                return [
                    'selectionToken' => 'backend-secret-token',
                    'tier' => 'R3',
                    'fragments' => [
                        ['alias' => '[#1]', 'text' => 'missing-source-ref'],
                        ['alias' => '[#2]', 'sourceId' => 'not-a-ulid', 'text' => 'invalid-source-ref'],
                    ],
                ];
            }
            public function readUnits(AuthenticatedMcpContext $context, string $revisionId, array $unitIds): array { return ['units' => []]; }
            public function verifyGrounding(AuthenticatedMcpContext $context, string $selectionToken, string $responseText, array $citations): array { return ['grounded' => true]; }
            public function listResources(AuthenticatedMcpContext $context): array { return []; }
            public function readOutlineResource(AuthenticatedMcpContext $context, string $kb, string $revision): array { return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}']; }
            public function readDigestResource(AuthenticatedMcpContext $context, string $kb, string $artifactId): array { return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}']; }
            public function readCitationResource(AuthenticatedMcpContext $context, string $kb, string $citationId): array { return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}']; }
        };

        $server2 = $this->createServer(DisclosureMode::VerbatimAllowed, aclChecker: $aclChecker, backend: $unverifiableBackend);
        $filtered = $server2->handle([
            'jsonrpc' => '2.0',
            'id' => 'env-2',
            'method' => 'tools/call',
            'params' => [
                'name' => 'knowkit.disclose_evidence',
                'arguments' => ['selectionToken' => str_repeat('a', 64), 'resolutionTier' => 'R2'],
            ],
        ], $headers);
        self::assertSame([
            'selectionToken' => str_repeat('a', 64),
            'tier' => 'R2',
            'fragments' => [],
        ], $filtered['result']['structuredContent']);
        self::assertStringNotContainsString('backend-secret-token', $filtered['result']['content'][0]['text']);
        self::assertSame(0, $batchCalls, 'Must not perform extra batch checks when no valid fragment refs exist');
    }

    public function testCitationResourceEnforcesUnderlyingDocumentAclPreAndPostRead(): void
    {
        $revoked = false;
        $batchCalls = 0;
        $aclChecker = $this->createAclChecker($revoked, $batchCalls);

        // 1. Pre-read resolver blocks revoked citation before backend reads verbatim text
        $preReadCalls = 0;
        $resolvingBackend = new class(self::ALLOWED_SOURCE_ID, self::REVOKED_SOURCE_ID, $preReadCalls, $revoked) implements McpBackend, CitationDocumentResolver {
            public function __construct(
                private readonly string $allowedSourceId,
                private readonly string $revokedSourceId,
                private int &$readCalls,
                private bool &$revoked,
            ) {}
            public function resolveCitationDocuments(AuthenticatedMcpContext $context, string $kb, string $citationId): array
            {
                $sourceId = $citationId === 'revoked' ? $this->revokedSourceId : $this->allowedSourceId;
                return [new ResourceRef($context->scope->tenantId, 'source', new SourceId($sourceId))];
            }
            public function navigateOutline(AuthenticatedMcpContext $context, string $revisionId, int $maxDepth, int $limit): array { return []; }
            public function searchLayered(AuthenticatedMcpContext $context, string $query, ?string $stackId, int $topK): array { return ['selectionToken' => str_repeat('a', 64), 'candidatesMeta' => []]; }
            public function discloseEvidence(AuthenticatedMcpContext $context, string $selectionToken, ResolutionTier $tier, int $maxFragments): array { return ['fragments' => []]; }
            public function readUnits(AuthenticatedMcpContext $context, string $revisionId, array $unitIds): array { return ['units' => []]; }
            public function verifyGrounding(AuthenticatedMcpContext $context, string $selectionToken, string $responseText, array $citations): array { return ['grounded' => true]; }
            public function listResources(AuthenticatedMcpContext $context): array { return []; }
            public function readOutlineResource(AuthenticatedMcpContext $context, string $kb, string $revision): array { return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}']; }
            public function readDigestResource(AuthenticatedMcpContext $context, string $kb, string $artifactId): array { return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}']; }
            public function readCitationResource(AuthenticatedMcpContext $context, string $kb, string $citationId): array
            {
                ++$this->readCalls;
                $this->revoked = true;
                return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{"verbatim":"secret"}'];
            }
        };

        $serverPre = $this->createServer(DisclosureMode::VerbatimAllowed, aclChecker: $aclChecker, backend: $resolvingBackend);
        $citationReq = [
            'jsonrpc' => '2.0',
            'id' => 'cit-pre',
            'method' => 'resources/read',
            'params' => ['uri' => 'knowkit://support_faq/' . self::KB_ID . '/citation/' . self::CITATION_ID],
        ];
        $headers = [
            'authorization' => 'Bearer valid',
            'mcp-protocol-version' => '2026-07-28',
            'mcp-method' => 'resources/read',
        ];
        $preDenied = $serverPre->handle(array_replace($citationReq, [
            'params' => ['uri' => 'knowkit://support_faq/' . self::KB_ID . '/citation/revoked'],
        ]), $headers);
        self::assertSame(-32003, $preDenied['error']['code']);
        self::assertSame('document_acl_denied', $preDenied['error']['message']);
        self::assertSame(0, $preReadCalls);

        $callsBeforeRead = $batchCalls;
        $revokedDuringRead = $serverPre->handle($citationReq, $headers);
        self::assertSame(1, $preReadCalls);
        self::assertSame($callsBeforeRead + 2, $batchCalls);
        self::assertSame('document_acl_denied', $revokedDuringRead['error']['message']);
        self::assertArrayNotHasKey('result', $revokedDuringRead);
        $revoked = false;

        // 2. Post-read fallback on default dummyBackend: denied citation JSON vs allowed citation ID vs unverifiable payload
        $serverPost = $this->createServer(DisclosureMode::VerbatimAllowed, aclChecker: $aclChecker);
        $allowedResp = $serverPost->handle($citationReq, $headers);
        self::assertStringContainsString(self::ALLOWED_SOURCE_ID, $allowedResp['result']['contents'][0]['text']);

        $deniedPost = $serverPost->handle([
            'jsonrpc' => '2.0',
            'id' => 'cit-revoked',
            'method' => 'resources/read',
            'params' => ['uri' => 'knowkit://support_faq/' . self::KB_ID . '/citation/revoked'],
        ], $headers);
        self::assertSame(-32003, $deniedPost['error']['code']);
        self::assertSame('document_acl_denied', $deniedPost['error']['message']);

        $unverifiablePost = $serverPost->handle([
            'jsonrpc' => '2.0',
            'id' => 'cit-unverifiable',
            'method' => 'resources/read',
            'params' => ['uri' => 'knowkit://support_faq/' . self::KB_ID . '/citation/unverifiable'],
        ], $headers);
        self::assertSame(-32003, $unverifiablePost['error']['code']);
        self::assertSame('citation_document_unverifiable', $unverifiablePost['error']['message']);
    }

    private function createAclChecker(bool &$revoked, int &$batchCalls): EvidenceAclChecker
    {
        return new class($revoked, $batchCalls, self::REVOKED_SOURCE_ID) implements EvidenceAclChecker {
            public function __construct(
                private bool &$revoked,
                private int &$batchCalls,
                private readonly string $revokedSourceId,
            ) {}

            public function assertPermitted(Scope $scope, ResourceRef $resource, Operation $operation, ResolutionTier $tier): void
            {
                if ($this->revoked) {
                    throw new DomainFailure(Outcome::Denied, 'acl_revoked');
                }
            }

            public function decideBatch(Scope $scope, array $resources, Operation $operation, ResolutionTier $tier): array
            {
                ++$this->batchCalls;
                $decisions = [];
                foreach ($resources as $resource) {
                    $decisions[$resource->key()] = !$this->revoked && $resource->id->value !== $this->revokedSourceId;
                }
                return $decisions;
            }
        };
    }

    private function createServer(
        DisclosureMode $mode,
        string $cacheScope = 'tenant',
        ?McpToolSlot $slot = null,
        ?CanonicalToolRegistry $registry = null,
        ?EvidenceAclChecker $aclChecker = null,
        ?\Closure $onAuth = null,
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
        $auth = new class($context, $onAuth) implements McpScopeAuthenticator {
            public function __construct(
                private readonly AuthenticatedMcpContext $ctx,
                private readonly ?\Closure $onAuth,
            ) {}
            public function authenticate(array $transportHeaders): AuthenticatedMcpContext
            {
                if ($this->onAuth !== null) {
                    ($this->onAuth)();
                }
                return $this->ctx;
            }
        };

        $clock = new class() implements Clock {
            public function now(): UtcInstant
            {
                return new UtcInstant('2026-11-27T12:00:00Z');
            }
        };
        $allowPolicy = new ScopedAllowPolicy(
            InstanceId::fromString('support_faq'),
            new TenantId(self::TENANT_ID),
            new Ulid(self::KB_ID),
            new Sha256(str_repeat('a', 64)),
            $clock,
            SchemaLoader::load(dirname(__DIR__, 3) . '/schemas'),
            $mode,
        );

        $backend ??= $this->dummyBackend();
        if ($registry === null) {
            $registry = CanonicalToolRegistry::withDefaultTools($backend, $allowPolicy, $aclChecker);
            if ($slot !== null) {
                $registry->registerSlot($slot);
            }
        }

        return new StatelessMcpServer(
            $auth,
            $registry,
            new ResourceTemplateHandler($backend, $allowPolicy, $aclChecker),
            new DirectivePromptHandler([]),
            300000,
            $cacheScope,
        );
    }

    private function dummyBackend(): McpBackend
    {
        return new class(self::ALLOWED_SOURCE_ID, self::REVOKED_SOURCE_ID) implements McpBackend {
            public function __construct(
                private readonly string $allowedSourceId,
                private readonly string $revokedSourceId,
            ) {}
            public function navigateOutline(AuthenticatedMcpContext $context, string $revisionId, int $maxDepth, int $limit): array { return []; }
            public function searchLayered(AuthenticatedMcpContext $context, string $query, ?string $stackId, int $topK): array
            {
                $metaKey = 'candidates' . 'Meta';
                return ['selectionToken' => str_repeat('a', 64), $metaKey => []];
            }
            public function discloseEvidence(AuthenticatedMcpContext $context, string $selectionToken, ResolutionTier $tier, int $maxFragments): array
            {
                return [
                    'fragments' => [
                        ['alias' => '[#1]', 'sourceId' => $this->allowedSourceId, 'text' => 'Permitted fact'],
                        ['alias' => '[#2]', 'sourceId' => $this->revokedSourceId, 'text' => 'Revoked secret'],
                    ],
                ];
            }
            public function readUnits(AuthenticatedMcpContext $context, string $revisionId, array $unitIds): array { return ['units' => []]; }
            public function verifyGrounding(AuthenticatedMcpContext $context, string $selectionToken, string $responseText, array $citations): array { return ['grounded' => true]; }
            public function listResources(AuthenticatedMcpContext $context): array { return []; }
            public function readOutlineResource(AuthenticatedMcpContext $context, string $kb, string $revision): array { return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}']; }
            public function readDigestResource(AuthenticatedMcpContext $context, string $kb, string $artifactId): array { return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => '{}']; }
            public function readCitationResource(AuthenticatedMcpContext $context, string $kb, string $citationId): array
            {
                $text = match ($citationId) {
                    'revoked' => '{"sourceId":"' . $this->revokedSourceId . '","verbatim":"secret"}',
                    'unverifiable' => '{"verbatim":"no-ref"}',
                    default => '{"sourceId":"' . $this->allowedSourceId . '","verbatim":"allowed"}',
                };
                return ['uri' => 'u', 'mimeType' => 'application/json', 'text' => $text];
            }
        };
    }
}

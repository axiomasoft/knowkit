<?php

declare(strict_types=1);

namespace KnowKit\Tests\Bridge\Mcp;

require_once dirname(__DIR__, 3) . '/packages/core/conformance/autoload.php';
require_once dirname(__DIR__, 2) . '/contract/ports/bootstrap.php';

use KnowKit\Application\Access\ScopedAllowPolicy;
use KnowKit\Bridge\Mcp\Client\{McpSourceConnector, ScriptedMcpTransport};
use KnowKit\Bridge\Mcp\Server\{
    AuthenticatedMcpContext,
    CanonicalToolRegistry,
    DirectivePromptHandler,
    McpBackend,
    McpMiddleware,
    McpPromptProvider,
    McpResourceProvider,
    McpResourceTemplate,
    McpScopeAuthenticator,
    McpToolDefinition,
    ResourceTemplateHandler,
    StatelessMcpServer,
};
use KnowKit\Conformance\SchemaLoader;
use KnowKit\ContextCompilers\Domain\CitationAliasMap;
use KnowKit\Domain\{
    ActorId,
    AdapterId,
    ConnectorRequest,
    Decimal,
    DomainFailure,
    InstanceId,
    KbId,
    Operation,
    Outcome,
    ResourceRef,
    Scope,
    Sha256,
    TenantId,
    Ulid,
    UtcInstant,
};
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\Layers\{DirectiveArtifact, DisclosureMode, ResolutionTier};
use KnowKit\Port\Clock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('bridge:mcp-server')]
final class McpFlexibilityTest extends TestCase
{
    private const TENANT_ID = '01J00000000000000000000001';
    private const KB_ID = '01J00000000000000000000002';
    private const ACTOR_ID = '01J00000000000000000000003';
    private const DIRECTIVE_ID = '01J00000000000000000000005';
    private const ARTIFACT_ID = '01J00000000000000000000006';

    public function testCustomResourceTemplatePassesThroughMcpPolicyGuardAndDirectiveResolver(): void
    {
        $clock = $this->clock();
        $policy = $this->allowPolicy(DisclosureMode::VerbatimAllowed, $clock);
        $backend = $this->backend();

        $template = new McpResourceTemplate(
            kind: 'glossary',
            name: 'Glossary Entry',
            description: 'Custom glossary resource enforced via McpPolicyGuard',
            mimeType: 'application/json',
            tier: ResolutionTier::R1Digest,
            operation: Operation::Disclose,
            resourceFactory: static fn (AuthenticatedMcpContext $ctx, string $id): ResourceRef =>
                new ResourceRef($ctx->scope->tenantId, 'document_revision', new \KnowKit\Domain\DocumentRevisionId($id)),
            requireDirectRead: true,
            reader: static fn (AuthenticatedMcpContext $ctx, string $id, string $uri): array => [
                'uri' => $uri,
                'mimeType' => 'application/json',
                'text' => json_encode(['glossaryId' => $id, 'term' => 'Idempotency'], JSON_THROW_ON_ERROR),
            ],
            idParam: 'entryId',
        );

        $resources = (new ResourceTemplateHandler($backend, $policy, $clock))->withTemplate($template);
        self::assertInstanceOf(McpResourceProvider::class, $resources);
        self::assertCount(4, $resources->templates());

        // Dynamic directive prompt resolver per tenant/scope!
        $directive = $this->directive();
        $prompts = DirectivePromptHandler::fromResolver(
            static fn (AuthenticatedMcpContext $ctx): array => [$directive],
            $policy,
            $clock,
        );
        self::assertInstanceOf(McpPromptProvider::class, $prompts);

        // Extra custom tool registered via CanonicalToolRegistry::withDefaultTools(..., extraTools: [...]).
        $extraTool = new class () implements \KnowKit\Bridge\Mcp\Server\McpTool {
            public function name(): string { return 'host.echo_metric'; }
            public function description(): string { return 'Host extension metric tool'; }
            public function inputSchema(): array
            {
                return [
                    'type' => 'object',
                    'required' => ['metric'],
                    'properties' => ['metric' => ['type' => 'string']],
                    'additionalProperties' => false,
                ];
            }
            public function execute(AuthenticatedMcpContext $context, array $arguments): array
            {
                return ['metric' => $arguments['metric'], 'ok' => true];
            }
        };
        $tools = CanonicalToolRegistry::withDefaultTools($backend, $policy, $clock, [$extraTool]);
        self::assertCount(6, $tools->listTools());

        // Post-auth middleware spy.
        $middlewareEvents = [];
        $middleware = new class ($middlewareEvents) implements McpMiddleware {
            /** @param list<string> $events */
            public function __construct(private array &$events) {}

            public function handle(AuthenticatedMcpContext $context, string $method, array $params, \Closure $next): array
            {
                $this->events[] = 'before:' . $method;
                $result = $next($context, $method, $params);
                $this->events[] = 'after:' . $method;
                return $result;
            }
        };

        $server = new StatelessMcpServer(
            authenticator: $this->authenticator(DisclosureMode::VerbatimAllowed),
            tools: $tools,
            resources: $resources,
            prompts: $prompts,
            middlewares: [$middleware],
        );
        $headers = ['authorization' => 'Bearer ok-token'];

        // 1. Built-in initialize & ping JSON-RPC handshake.
        $init = $server->handle(['jsonrpc' => '2.0', 'id' => 'init-1', 'method' => 'initialize', 'params' => []], $headers);
        self::assertSame(StatelessMcpServer::PROTOCOL_VERSION, $init['result']['protocolVersion']);
        self::assertArrayHasKey('capabilities', $init['result']);

        $ping = $server->handle(['jsonrpc' => '2.0', 'id' => 'ping-1', 'method' => 'ping', 'params' => []], $headers);
        self::assertSame(['status' => 'ok'], $ping['result']);

        // 2. Custom resource template authorized read succeeds.
        $uri = 'knowkit://main/' . self::KB_ID . '/glossary/' . self::ARTIFACT_ID;
        $read = $server->handle(['jsonrpc' => '2.0', 'id' => 'r-1', 'method' => 'resources/read', 'params' => ['uri' => $uri]], $headers);
        self::assertStringContainsString('Idempotency', $read['result']['contents'][0]['text']);

        // 3. Dynamic directive prompt succeeds.
        $prompt = $server->handle(['jsonrpc' => '2.0', 'id' => 'p-1', 'method' => 'prompts/get', 'params' => ['name' => 'knowkit.directive.' . self::DIRECTIVE_ID . '.v1']], $headers);
        self::assertNotEmpty($prompt['result']['messages']);

        // 4. Extra custom tool executes cleanly.
        $toolRes = $server->handle([
            'jsonrpc' => '2.0',
            'id' => 't-1',
            'method' => 'tools/call',
            'params' => ['name' => 'host.echo_metric', 'arguments' => ['metric' => 'latency_ms']],
        ], $headers);
        self::assertFalse($toolRes['result']['isError']);
        self::assertSame('latency_ms', $toolRes['result']['structuredContent']['metric']);

        // Middleware ran for all authenticated methods.
        self::assertContains('before:initialize', $middlewareEvents);
        self::assertContains('before:resources/read', $middlewareEvents);

        // 5. Security invariant: Middleware MUST NOT execute when authentication fails!
        $beforeCount = count($middlewareEvents);
        $unauth = $server->handle(['jsonrpc' => '2.0', 'id' => 'bad', 'method' => 'ping', 'params' => []], []);
        self::assertArrayHasKey('error', $unauth);
        self::assertSame($beforeCount, count($middlewareEvents), 'Middleware must not run on unauthenticated requests');

        // 6. Security invariant: Custom resource template MUST fail closed when DisclosureMode is SummaryOnly!
        $restrictedPolicy = $this->allowPolicy(DisclosureMode::SummaryOnly, $clock);
        $restrictedResources = (new ResourceTemplateHandler($backend, $restrictedPolicy, $clock))->withTemplate($template);
        $restrictedServer = new StatelessMcpServer(
            authenticator: $this->authenticator(DisclosureMode::SummaryOnly),
            tools: $tools,
            resources: $restrictedResources,
            prompts: $prompts,
        );
        $denied = $restrictedServer->handle(['jsonrpc' => '2.0', 'id' => 'r-deny', 'method' => 'resources/read', 'params' => ['uri' => $uri]], $headers);
        self::assertArrayHasKey('error', $denied);
    }

    public function testCustomResourceAndPromptProvidersPlugDirectlyIntoStatelessMcpServer(): void
    {
        $customResources = new class () implements McpResourceProvider {
            public function templates(): array
            {
                return [[
                    'uriTemplate' => 'custom://{id}',
                    'name' => 'Custom',
                    'description' => 'Custom provider',
                    'mimeType' => 'text/plain',
                ]];
            }

            public function list(AuthenticatedMcpContext $context): array
            {
                return [];
            }

            public function read(AuthenticatedMcpContext $context, string $uri): array
            {
                return ['contents' => [['uri' => $uri, 'mimeType' => 'text/plain', 'text' => 'hello:' . $uri]]];
            }
        };

        $customPrompts = new class () implements McpPromptProvider {
            public function list(AuthenticatedMcpContext $context): array
            {
                return [['name' => 'custom.prompt', 'description' => 'Custom prompt', 'arguments' => []]];
            }

            public function get(AuthenticatedMcpContext $context, string $name): array
            {
                return ['description' => 'Custom prompt', 'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'hi']]]];
            }
        };

        $server = new StatelessMcpServer(
            authenticator: $this->authenticator(DisclosureMode::VerbatimAllowed),
            tools: CanonicalToolRegistry::withDefaultTools($this->backend()),
            resources: $customResources,
            prompts: $customPrompts,
        );
        $headers = ['authorization' => 'Bearer ok-token'];
        $res = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => 'custom://42']], $headers);
        self::assertSame('hello:custom://42', $res['result']['contents'][0]['text']);

        $pr = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'prompts/get', 'params' => ['name' => 'custom.prompt']], $headers);
        self::assertSame('hi', $pr['result']['messages'][0]['content']['text']);
    }

    public function testMcpSourceConnectorRespectsMaxPagesAndCustomClock(): void
    {
        $transport = (new ScriptedMcpTransport())
            ->enqueue('mcp:docs', 'resources/list', [
                'pinnedRevision' => 'rev-1',
                'resources' => [],
                'nextCursor' => 'page-2',
            ])
            ->enqueue('mcp:docs', 'resources/list', [
                'pinnedRevision' => 'rev-1',
                'resources' => [],
                'nextCursor' => 'page-3',
            ]);

        $connector = new McpSourceConnector(
            new AdapterId('mcp_connector'),
            $transport,
            maxPages: 1,
            clock: $this->clock(),
        );

        $scope = new Scope(
            new TenantId(self::TENANT_ID),
            new KbId(self::KB_ID),
            new ActorId(self::ACTOR_ID),
            'ingest.sync',
            new Decimal('0'),
            new Sha256(str_repeat('a', 64)),
        );

        $snapshot = $connector->inventory($scope, new ConnectorRequest('mcp:docs', 'all'));
        self::assertFalse($snapshot->complete);
        self::assertContains('pagination_incomplete', $snapshot->failures);
        self::assertNotNull($snapshot->receipt);
        self::assertContains('crawl_capped', $snapshot->receipt->reasons);
        self::assertSame('2026-06-01T12:00:00Z', $snapshot->observedAt->value);
    }

    private function clock(): Clock
    {
        return new class () implements Clock {
            public function now(): UtcInstant
            {
                return new UtcInstant('2026-06-01T12:00:00Z');
            }
        };
    }

    private function allowPolicy(DisclosureMode $mode, Clock $clock): ScopedAllowPolicy
    {
        return new ScopedAllowPolicy(
            InstanceId::fromString('main'),
            new TenantId(self::TENANT_ID),
            new Ulid(self::KB_ID),
            new Sha256(str_repeat('a', 64)),
            $clock,
            SchemaLoader::load(dirname(__DIR__, 3) . '/schemas'),
            $mode,
        );
    }

    private function authenticator(DisclosureMode $mode): McpScopeAuthenticator
    {
        return new class ($mode) implements McpScopeAuthenticator {
            public function __construct(private DisclosureMode $mode) {}

            public function authenticate(array $headers): AuthenticatedMcpContext
            {
                if (($headers['authorization'] ?? '') !== 'Bearer ok-token') {
                    throw new DomainFailure(Outcome::Denied, 'unauthenticated');
                }
                return new AuthenticatedMcpContext(
                    InstanceId::fromString('main'),
                    new Scope(
                        new TenantId('01J00000000000000000000001'),
                        new KbId('01J00000000000000000000002'),
                        new ActorId('01J00000000000000000000003'),
                        'mcp.query',
                        new Decimal('0'),
                        new Sha256(str_repeat('a', 64)),
                    ),
                    ['mcp:support'],
                    $this->mode,
                );
            }
        };
    }

    private function directive(): DirectiveArtifact
    {
        return new DirectiveArtifact(
            tenantId: new TenantId(self::TENANT_ID),
            directiveId: new Ulid(self::DIRECTIVE_ID),
            version: 1,
            title: 'Support Rules',
            contentFormat: 'compact_markdown',
            body: 'Always be concise and grounded.',
            bodyDigest: new Sha256(hash('sha256', 'Always be concise and grounded.')),
            lockedRules: new JsonObject(['tone' => 'concise']),
            promotedBy: new ActorId(self::ACTOR_ID),
            promotedAt: new UtcInstant('2026-06-01T10:00:00Z'),
            derivedFrom: [],
            approvalDigest: new Sha256(str_repeat('b', 64)),
        );
    }

    private function backend(): McpBackend
    {
        return new class () implements McpBackend {
            public function navigateOutline(AuthenticatedMcpContext $context, string $revisionId, int $maxDepth, int $limit): array { return ['revisionId' => $revisionId, 'nodes' => []]; }
            public function searchLayered(AuthenticatedMcpContext $context, string $query, ?string $stackId, int $topK): array { return ['selectionToken' => 'tok', 'candidatesMeta' => []]; }
            public function discloseEvidence(AuthenticatedMcpContext $context, string $selectionToken, ResolutionTier $tier, int $maxFragments): array { return ['fragments' => [], 'aliases' => new CitationAliasMap([])]; }
            public function readUnits(AuthenticatedMcpContext $context, string $revisionId, array $unitIds): array { return ['units' => []]; }
            public function verifyGrounding(AuthenticatedMcpContext $context, string $selectionToken, string $responseText, array $citations): array { return ['verified' => true]; }
            public function listResources(AuthenticatedMcpContext $context): array { return []; }
            public function readOutlineResource(AuthenticatedMcpContext $context, string $kb, string $revision): array { return ['uri' => 'knowkit://outline', 'mimeType' => 'application/json', 'text' => '{}']; }
            public function readDigestResource(AuthenticatedMcpContext $context, string $kb, string $artifactId): array { return ['uri' => 'knowkit://digest', 'mimeType' => 'application/json', 'text' => '{}']; }
            public function readCitationResource(AuthenticatedMcpContext $context, string $kb, string $citationId): array { return ['uri' => 'knowkit://citation', 'mimeType' => 'application/json', 'text' => '{}']; }
        };
    }
}

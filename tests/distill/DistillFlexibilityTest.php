<?php

declare(strict_types=1);

namespace KnowKit\Tests\Distill;

use KnowKit\Application\Access\{AccessContext, HostIdentity, PolicyChecks, ReceiptFactory};
use KnowKit\Application\Artifacts\AtomicSpanGuard;
use KnowKit\Distill\Adapter\OpenAiCompatibleDistillTransport;
use KnowKit\Distill\Application\{DefaultDistillPromptBuilder, R1DigestDistiller, R2PropositionDistiller};
use KnowKit\Distill\Domain\{DistillJobKinds, DistillOutput, DistillProfile, DistillRequest};
use KnowKit\Distill\Port\DistillPromptBuilder;
use KnowKit\Distill\Testing\ScriptedDistillTransport;
use KnowKit\Domain\Access\PolicyContext;
use KnowKit\Domain\Artifacts\ProtectedAtom;
use KnowKit\Domain\Contract\{ContractValidator, HashDomain, Jcs, JsonObject, SchemaSet, StrictJson};
use KnowKit\Domain\{
    ActorId,
    Decision,
    DecisionReceipt,
    Decimal,
    DocumentRevisionId,
    DocumentRevisionRef,
    DomainFailure,
    EgressRequest,
    ExactSourceRef,
    Fingerprint,
    IrDigest,
    IrDocument,
    JobType,
    KbId,
    Operation,
    Outcome,
    ParserSignature,
    QueryGrant,
    ResourceRef,
    Scope,
    Sha256,
    SourceDigest,
    SourceId,
    SourceVersionId,
    TenantId,
    UtcInstant,
};
use KnowKit\Port\{AccessPolicy, AtomVerifier, Clock, EgressPolicy};
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\{RequestInterface, ResponseInterface};

#[Group('distill:contracts')]
final class DistillFlexibilityTest extends TestCase
{
    public function testCustomPromptBuilderAtomVerifierAndSmallDocumentFloorBytesOnR1AndR2(): void
    {
        [$validator, $policy, $context, $binding, $revision, $ir, $profile] = $this->fixture();
        $nonce = substr($revision->irDigest->value, 0, 8);
        $m0 = "@@KK_ATOM_{$nonce}_0@@";

        $promptBuilderCalls = 0;
        $customBuilder = new class ($promptBuilderCalls) implements DistillPromptBuilder {
            public function __construct(private int &$calls) {}

            public function build(
                JobType $jobType,
                DistillProfile $profile,
                DocumentRevisionRef $revisionRef,
                array $maskedBlocks,
            ): string {
                ++$this->calls;
                return Jcs::canonicalize(new JsonObject([
                    'customPromptVersion' => 'v2',
                    'job' => $jobType->value,
                    'blocks' => $maskedBlocks,
                ]));
            }
        };

        $verifier = new class () implements AtomVerifier {
            public function equivalent(ProtectedAtom $source, ProtectedAtom $derived): bool
            {
                return $source->equals($derived);
            }
        };

        // 1. Custom promptBuilder + custom AtomVerifier + default floor on R1.
        $r1Out = json_encode(['blocks' => [['blockId' => 'b1', 'text' => 'Short ' . $m0]]], JSON_THROW_ON_ERROR);
        $t1 = new ScriptedDistillTransport($profile, [new DistillOutput(true, $r1Out, 50, 20)]);
        $r1 = new R1DigestDistiller($policy, $validator, $t1, new AtomicSpanGuard(), $verifier, 4096, $customBuilder);
        $digest = $r1->distill($context, $ir, $revision, $profile, static fn (): JsonObject => $binding);
        self::assertSame(1, $promptBuilderCalls);
        self::assertStringContainsString('"customPromptVersion":"v2"', $t1->recordedRequests()[0]->promptBytes);
        self::assertStringContainsString('E = mc^2', $digest->blocks[0]->text);

        // 2. Setting smallDocumentFloorBytes: 0 enforces r1MaxRatioBps even on tiny documents!
        $bloatedR1 = json_encode([
            'blocks' => [['blockId' => 'b1', 'text' => str_repeat('verbose prose ', 20) . $m0]],
        ], JSON_THROW_ON_ERROR);
        $tStrict = new ScriptedDistillTransport($profile, [new DistillOutput(true, $bloatedR1, 50, 100)]);
        $r1Strict = new R1DigestDistiller($policy, $validator, $tStrict, new AtomicSpanGuard(), null, smallDocumentFloorBytes: 0);
        try {
            $r1Strict->distill($context, $ir, $revision, $profile, static fn (): JsonObject => $binding);
            self::fail('Expected limit_exceeded when smallDocumentFloorBytes=0');
        } catch (DomainFailure $e) {
            self::assertSame('limit_exceeded', $e->errorCode);
        }

        // 3. Custom promptBuilder + AtomVerifier + smallDocumentFloorBytes on R2.
        $r2Out = json_encode([
            'propositions' => [['propositionId' => 'p1', 'statement' => 'Prop ' . $m0, 'blockIds' => ['b1']]],
        ], JSON_THROW_ON_ERROR);
        $t2 = new ScriptedDistillTransport($profile, [new DistillOutput(true, $r2Out, 50, 20)]);
        $r2 = new R2PropositionDistiller($policy, $validator, $t2, new AtomicSpanGuard(), $verifier, 4096, $customBuilder);
        $props = $r2->distill($context, $ir, $revision, $profile, static fn (): JsonObject => $binding);
        self::assertSame(2, $promptBuilderCalls);
        self::assertStringContainsString('"customPromptVersion":"v2"', $t2->recordedRequests()[0]->promptBytes);
        self::assertStringContainsString('E = mc^2', $props->propositions[0]->statement);
    }

    public function testOpenAiCompatibleDistillTransportGuardsAndParsesResponse(): void
    {
        $psr17 = new Psr17Factory();
        $noopClient = new class ($psr17) implements ClientInterface {
            public function __construct(private Psr17Factory $psr17) {}
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->psr17->createResponse(500);
            }
        };

        // Security guards: reject non-HTTPS, embedded creds, CR/LF headers, and forbidden header overrides.
        foreach ([
            'http://insecure.example.com/v1/chat/completions',
            'https://user:pass@api.example.com/v1/chat/completions',
            'https://api.example.com/v1/chat/completions#frag',
            "https://api.example.com/v1/chat\ncompletions",
        ] as $badEndpoint) {
            try {
                new OpenAiCompatibleDistillTransport($noopClient, $psr17, $psr17, $badEndpoint, static fn (): string => 'sk-test');
                self::fail("Expected InvalidArgumentException for endpoint: $badEndpoint");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([
            ['Authorization' => 'Bearer evil'],
            ['Host' => 'evil.example'],
            ['X-Bad' => "val\r\nX-Inject: 1"],
        ] as $badHeaders) {
            try {
                new OpenAiCompatibleDistillTransport(
                    $noopClient,
                    $psr17,
                    $psr17,
                    'https://api.example.com/v1/chat/completions',
                    static fn (): string => 'sk-test',
                    extraHeaders: $badHeaders,
                );
                self::fail('Expected InvalidArgumentException for unsafe header');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Valid mocked PSR-18 exchange with custom extraHeaders + custom authHeader + secret redaction.
        $captured = null;
        $okClient = new class ($captured, $psr17) implements ClientInterface {
            public function __construct(private ?RequestInterface &$captured, private Psr17Factory $psr17) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->captured = $request;
                $payload = json_encode([
                    'choices' => [[
                        'index' => 0,
                        'finish_reason' => 'stop',
                        'message' => ['role' => 'assistant', 'content' => '{"blocks":[]}'],
                    ]],
                    'usage' => ['prompt_tokens' => 42, 'completion_tokens' => 11],
                ], JSON_THROW_ON_ERROR);

                return $this->psr17->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->psr17->createStream($payload));
            }
        };

        $transport = new OpenAiCompatibleDistillTransport(
            client: $okClient,
            requests: $psr17,
            streams: $psr17,
            endpoint: 'https://api.example.com/v1/chat/completions',
            credentialProvider: static fn (): string => 'sk-distill-secret-999',
            extraHeaders: ['X-Distill-Route' => 'eu'],
            authHeader: static fn (string $secret): array => ['api-key', $secret],
        );

        self::assertFalse($transport->isFixture());
        self::assertStringNotContainsString('sk-distill-secret-999', print_r($transport, true));

        [, , , , $revision, , $profile] = $this->fixture();
        $req = new DistillRequest(DistillJobKinds::r1Digest(), $profile, $revision, '{"job":"distill_r1_digest","blocks":[]}');
        $out = $transport->send($req);

        self::assertTrue($out->complete);
        self::assertSame('{"blocks":[]}', $out->text);
        self::assertSame(42, $out->inputTokens);
        self::assertSame(11, $out->outputTokens);
        self::assertFalse($out->fixture);
        self::assertNotNull($captured);
        self::assertSame('eu', $captured->getHeaderLine('X-Distill-Route'));
        self::assertSame('sk-distill-secret-999', $captured->getHeaderLine('api-key'));
        self::assertSame('', $captured->getHeaderLine('Authorization'));

        // Fail-closed on non-200 HTTP response.
        $failingTransport = new OpenAiCompatibleDistillTransport(
            $noopClient,
            $psr17,
            $psr17,
            'https://api.example.com/v1/chat/completions',
            static fn (): string => 'sk-distill-secret-999',
        );
        $failedOut = $failingTransport->send($req);
        self::assertFalse($failedOut->complete);
        self::assertNull($failedOut->text);

        // Non-serializable guard.
        $this->expectException(\LogicException::class);
        serialize($transport);
    }

    /** @return array{0: ContractValidator, 1: PolicyChecks, 2: AccessContext, 3: JsonObject, 4: DocumentRevisionRef, 5: IrDocument, 6: DistillProfile} */
    private function fixture(): array
    {
        $schemas = [];
        foreach (glob(dirname(__DIR__, 2) . '/schemas/*.schema.json') ?: [] as $file) {
            $wire = StrictJson::decode((string) file_get_contents($file));
            if ($wire instanceof JsonObject && is_string($wire->get('$id'))) {
                $schemas[$wire->get('$id')] = $wire;
            }
        }
        $validator = new ContractValidator(new SchemaSet($schemas));
        $clock = new class () implements Clock {
            public function now(): UtcInstant { return new UtcInstant('2026-11-27T12:00:00Z'); }
        };
        $scope = new Scope(
            new TenantId('01JSC420000000000000000000'),
            new KbId('01JKB000000000000000000001'),
            new ActorId('01JAC000000000000000000001'),
            'distill.run',
            new Decimal('1'),
            new Sha256(str_repeat('a', 64)),
        );
        $policyContext = new PolicyContext($scope, 'distill-worker');
        $binding = new JsonObject([
            'tenantPolicyEpoch' => '1',
            'kbPolicyEpoch' => '1',
            'sources' => [],
        ]);
        $host = new class ($policyContext) implements HostIdentity {
            public function __construct(private PolicyContext $p) {}
            public function current(): PolicyContext { return $this->p; }
        };
        $context = AccessContext::fromHost($host);
        $receipts = new ReceiptFactory($validator, $clock);
        $access = new class ($receipts, $binding) implements AccessPolicy {
            public function __construct(private ReceiptFactory $r, private JsonObject $b) {}
            public function authorizeQuery(Scope $scope): QueryGrant { throw new \LogicException('Unused'); }
            public function decide(Scope $scope, ResourceRef $resource, Operation $operation): DecisionReceipt
            {
                return $this->r->issue(Decision::Allow, $scope, [$resource], $operation, $this->b, 'owner:1');
            }
        };
        $egress = new class ($receipts, $binding) implements EgressPolicy {
            public function __construct(private ReceiptFactory $r, private JsonObject $b) {}
            public function mayEgress(Scope $scope, EgressRequest $request): DecisionReceipt
            {
                $resources = [new ResourceRef($scope->tenantId, 'knowledge_base', $scope->kbId)];
                foreach ($request->toWire()->get('items') as $item) {
                    foreach ($item->get('sourceVersionRefs') as $ref) {
                        $resources[] = new ResourceRef($scope->tenantId, 'source_version', new SourceVersionId($ref->get('sourceVersionId')));
                    }
                }
                return $this->r->issue(Decision::Allow, $scope, $resources, Operation::Ingest, $this->b, 'owner:1');
            }
        };

        $text = "Physics notes about mass-energy equivalence.\nE = mc^2";
        $irWire = new JsonObject([
            'schemaVersion' => 'ir-1.0',
            'tenantId' => $scope->tenantId->value,
            'sourceVersionId' => '01JSV000000000000000000001',
            'parserSignature' => new JsonObject(['name' => 'text', 'version' => '1', 'profileDigest' => str_repeat('a', 64)]),
            'pages' => [new JsonObject([
                'pageId' => 'page-1',
                'physicalNo' => 1,
                'printedLabel' => null,
                'text' => $text,
                'textDigest' => hash('sha256', $text),
                'status' => 'ok',
            ])],
            'segments' => [],
            'blocks' => [
                new JsonObject([
                    'blockId' => 'b1',
                    'kind' => 'text',
                    'parentId' => null,
                    'order' => 0,
                    'origin' => 'source',
                    'spans' => [new JsonObject([
                        'kind' => 'page',
                        'blockId' => 'b1',
                        'pageId' => 'page-1',
                        'physicalNo' => 1,
                        'printedLabel' => null,
                        'byteStart' => 0,
                        'byteEnd' => 44,
                    ])],
                    'provenance' => new JsonObject(['kind' => 'verbatim', 'supportingRefs' => []]),
                ]),
                new JsonObject([
                    'blockId' => 'b2',
                    'kind' => 'formula',
                    'parentId' => null,
                    'order' => 1,
                    'origin' => 'source',
                    'spans' => [new JsonObject([
                        'kind' => 'page',
                        'blockId' => 'b2',
                        'pageId' => 'page-1',
                        'physicalNo' => 1,
                        'printedLabel' => null,
                        'byteStart' => 45,
                        'byteEnd' => strlen($text),
                    ])],
                    'provenance' => new JsonObject(['kind' => 'verbatim', 'supportingRefs' => []]),
                ]),
            ],
            'assets' => [],
            'coverage' => new JsonObject([
                'state' => 'complete',
                'counts' => new JsonObject(['processed' => 1, 'empty' => 0, 'failed' => 0, 'skipped' => 0]),
                'missingFeatures' => [],
                'diagnostics' => [],
            ]),
        ]);
        $ir = new IrDocument($irWire, $validator);
        $revision = new DocumentRevisionRef(
            new ExactSourceRef(
                $scope->tenantId,
                new SourceId('01JSR000000000000000000001'),
                new SourceVersionId('01JSV000000000000000000001'),
                new SourceDigest(str_repeat('1', 64)),
            ),
            new DocumentRevisionId('01JDR000000000000000000001'),
            new IrDigest(hash('sha256', $ir->canonical())),
            new ParserSignature('text', '1', new Fingerprint(str_repeat('a', 64))),
        );
        $profile = new DistillProfile(
            providerId: 'openai',
            accountId: 'acct-1',
            region: 'us-east',
            modelId: 'gpt-4.1-mini',
            tokenizerId: 'o200k',
            production: false,
        );

        return [$validator, new PolicyChecks($access, $egress, $clock), $context, $binding, $revision, $ir, $profile];
    }
}

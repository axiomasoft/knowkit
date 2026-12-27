<?php

declare(strict_types=1);

namespace KnowKit\Tests\Answer\Grounding;

require_once __DIR__ . '/bootstrap.php';

use KnowKit\Answer\Adapter\OpenAiCompatibleTransport;
use KnowKit\Answer\Adapter\Psr18\{Deployment, HostHttpPolicy, HttpLimits, OpenAiWireRequestEncoder};
use KnowKit\Answer\Application\{GroundedAnswerBuilder, GroundingEvidenceReader, GroundingPromptComposer};
use KnowKit\Answer\Domain as A;
use KnowKit\Answer\Port\{ContextEnvelopeProvider, CredentialResolver, OutputVerifier, WireRequestEncoder};
use KnowKit\Answer\Profile\ProfileMode;
use KnowKit\Domain as D;
use KnowKit\Tests\Answer\Contracts\Fixture;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\{RequestInterface, ResponseInterface};

#[Group('answer:grounding')]
final class AnswerFlexibilityTest extends TestCase
{
    public function testPromptTemplateDefaultPreservesExactGoldenDigestAndCustomChangesProfileRef(): void
    {
        $f = new GroundingFixture();
        $defaultComposer = new GroundingPromptComposer();
        $explicitDefaultComposer = new GroundingPromptComposer(promptTemplate: A\PromptTemplate::defaultV1());
        $customTemplate = new A\PromptTemplate(
            id: 'custom-policy',
            version: '2',
            systemPolicy: 'Answer strictly from citations with concise bullet points.',
            layout: 'custom-layout-v2',
        );
        $customComposer = new GroundingPromptComposer(promptTemplate: $customTemplate);

        $request = $f->request();
        $reader = new GroundingEvidenceReader($f, $f, $f, $f->validator, Fixture::profile());
        $evidence = $reader->read($request, $f->binding);
        self::assertNotNull($evidence);

        $p1 = $defaultComposer->compose($request, $f->binding, $evidence);
        $p2 = $explicitDefaultComposer->compose($request, $f->binding, $evidence);
        $p3 = $customComposer->compose($request, $f->binding, $evidence);

        // Exact BC golden digest for defaultV1!
        self::assertSame($p1->template->digest->value, $p2->template->digest->value);
        self::assertSame($p1->bytes, $p2->bytes);
        // Custom PromptTemplate changes both rendered bytes and ProfileRef digest.
        self::assertNotSame($p1->template->digest->value, $p3->template->digest->value);
        self::assertStringContainsString('concise bullet points', $p3->bytes);
    }

    public function testCustomWireRequestEncoderContextEnvelopeProviderAndOutputVerifier(): void
    {
        $f = new GroundingFixture();
        $encoderCalls = 0;
        $customEncoder = new class ($encoderCalls) implements WireRequestEncoder {
            public function __construct(private int &$calls) {}

            public function encode(A\ResolvedModelBinding $binding, array $messages): string
            {
                ++$this->calls;
                return (new OpenAiWireRequestEncoder(maxRequestBytes: 65536))->encode($binding, $messages);
            }

            public function layout(): string
            {
                return 'custom-wire-v1';
            }
        };

        $envelopeCalls = 0;
        $envelopeProvider = new class ($envelopeCalls) implements ContextEnvelopeProvider {
            public function __construct(private int &$calls) {}

            public function envelopeFor(
                A\AnswerRequest $request,
                A\ResolvedModelBinding $binding,
                A\GroundingEvidence $evidence,
            ): ?\KnowKit\ContextCompilers\Domain\CompiledContextEnvelope {
                ++$this->calls;
                return null;
            }
        };

        $verifierCalls = 0;
        $refusingVerifier = new class ($verifierCalls) implements OutputVerifier {
            public function __construct(private int &$calls) {}

            public function verify(
                A\AnswerRequest $request,
                A\GroundingEvidence $evidence,
                A\AnsweredContent $content,
            ): ?A\RefusalReason {
                ++$this->calls;
                return A\RefusalReason::InvalidOutput;
            }
        };

        $service = GroundedAnswerBuilder::create()
            ->withLedger($f->ledger)
            ->withPayloads($f)
            ->withBindings($f)
            ->withEvidenceReader(new GroundingEvidenceReader($f, $f, $f, $f->validator, Fixture::profile()))
            ->withAuthorization($f)
            ->withEgress(new \KnowKit\Answer\Application\CurrentModelEgress($f, $f, $f->validator))
            ->withBudget($f)
            ->withTransport($f)
            ->withValidator($f->validator)
            ->withClock($f)
            ->withRequestEncoder($customEncoder)
            ->withContextEnvelopeProvider($envelopeProvider)
            ->withOutputVerifier($refusingVerifier)
            ->withEgressLeadSeconds(10)
            ->withMode(ProfileMode::Test)
            ->build();

        $outcome = $service->answer($f->request(), $f->token());
        self::assertSame(1, $encoderCalls);
        self::assertSame(1, $envelopeCalls);
        self::assertSame(1, $verifierCalls);
        // OutputVerifier refused the otherwise valid-citation answer!
        self::assertSame(A\OutcomeCode::Refused, $outcome->code);
        self::assertSame(A\RefusalReason::InvalidOutput, $outcome->reason);

        // Security invariant: OutputVerifier MUST NOT run (and cannot rescue) when CitationValidator fails!
        $f2 = new GroundingFixture();
        $f2->outputText = 'Uncited fabricated claim with zero citations.';
        $rescueCalls = 0;
        $permissiveVerifier = new class ($rescueCalls) implements OutputVerifier {
            public function __construct(private int &$calls) {}

            public function verify(
                A\AnswerRequest $request,
                A\GroundingEvidence $evidence,
                A\AnsweredContent $content,
            ): ?A\RefusalReason {
                ++$this->calls;
                return null;
            }
        };
        $service2 = GroundedAnswerBuilder::create()
            ->withLedger($f2->ledger)
            ->withPayloads($f2)
            ->withBindings($f2)
            ->withEvidenceReader(new GroundingEvidenceReader($f2, $f2, $f2, $f2->validator, Fixture::profile()))
            ->withAuthorization($f2)
            ->withEgress(new \KnowKit\Answer\Application\CurrentModelEgress($f2, $f2, $f2->validator))
            ->withBudget($f2)
            ->withTransport($f2)
            ->withValidator($f2->validator)
            ->withClock($f2)
            ->withOutputVerifier($permissiveVerifier)
            ->withMode(ProfileMode::Test)
            ->build();

        $outcome2 = $service2->answer($f2->request(), $f2->token());
        self::assertSame(0, $rescueCalls, 'OutputVerifier must never execute after CitationValidator refusal');
        self::assertSame(A\OutcomeCode::Refused, $outcome2->code);

        // Throwing OutputVerifier MUST fail closed!
        $f3 = new GroundingFixture();
        $throwingVerifier = new class () implements OutputVerifier {
            public function verify(A\AnswerRequest $request, A\GroundingEvidence $evidence, A\AnsweredContent $content): ?A\RefusalReason
            {
                throw new \RuntimeException('verifier crashed');
            }
        };
        $service3 = GroundedAnswerBuilder::create()
            ->withLedger($f3->ledger)
            ->withPayloads($f3)
            ->withBindings($f3)
            ->withEvidenceReader(new GroundingEvidenceReader($f3, $f3, $f3, $f3->validator, Fixture::profile()))
            ->withAuthorization($f3)
            ->withEgress(new \KnowKit\Answer\Application\CurrentModelEgress($f3, $f3, $f3->validator))
            ->withBudget($f3)
            ->withTransport($f3)
            ->withValidator($f3->validator)
            ->withClock($f3)
            ->withOutputVerifier($throwingVerifier)
            ->withMode(ProfileMode::Test)
            ->build();
        $outcome3 = $service3->answer($f3->request(), $f3->token());
        self::assertSame(A\OutcomeCode::Refused, $outcome3->code);
    }

    public function testDeploymentExtraHeadersCustomAuthHeaderAndSecurityGuards(): void
    {
        $f = new GroundingFixture();
        $binding = Fixture::binding([
            'transport' => new A\TransportDescriptor('openai-compatible-psr18', '1', true),
        ]);

        // Forbidden overrides and CR/LF control characters MUST be rejected!
        foreach ([
            ['Host' => 'evil.example'],
            ['Content-Length' => '10'],
            ['Transfer-Encoding' => 'chunked'],
            ['Authorization' => 'Bearer stolen'],
            ['X-Custom' => "line1\r\nInjected: yes"],
            ["Bad Header\n" => 'val'],
        ] as $badHeaders) {
            try {
                new Deployment($binding, 'https://api.example.com/v1/chat/completions', extraHeaders: $badHeaders);
                self::fail('Expected InvalidArgumentException for forbidden/malformed headers');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Valid extraHeaders + custom authHeader closure wired through OpenAiCompatibleTransport.
        $capturedRequest = null;
        $psr17 = new Psr17Factory();
        $client = new class ($capturedRequest, $psr17, $binding->model) implements ClientInterface {
            public function __construct(
                private ?RequestInterface &$captured,
                private Psr17Factory $psr17,
                private string $model,
            ) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->captured = $request;
                $body = json_encode([
                    'object' => 'chat.completion',
                    'model' => $this->model,
                    'choices' => [[
                        'index' => 0,
                        'finish_reason' => 'stop',
                        'message' => ['role' => 'assistant', 'content' => 'Grounded answer [1].'],
                    ]],
                    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
                ], JSON_THROW_ON_ERROR);

                return $this->psr17->createResponse(200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->psr17->createStream($body));
            }
        };

        $deployment = new Deployment(
            binding: $binding,
            endpoint: 'https://api.example.com/v1/chat/completions',
            extraHeaders: ['X-Tenant-Route' => 'eu-west', 'api-version' => '2026-01-01'],
            authHeader: static fn (A\Credential $cred): array => ['api-key', $cred->reveal()],
        );

        $credResolver = new class () implements CredentialResolver {
            public function resolve(D\Scope $scope, D\CredentialRef $ref, A\ResolvedModelBinding $binding): ?A\Credential
            {
                return new A\Credential('sk-test-azure-secret-123');
            }
        };
        $httpPolicy = new class () implements HostHttpPolicy {
            public function prepare(ClientInterface $client, Deployment $deployment, HttpLimits $limits): bool
            {
                return true;
            }
        };

        $transport = new OpenAiCompatibleTransport(
            clock: $f,
            client: $client,
            requests: $psr17,
            streams: $psr17,
            credentials: $credResolver,
            policy: $httpPolicy,
            deployment: $deployment,
        );

        $composer = new GroundingPromptComposer();
        $req = $f->request();
        $evidence = (new GroundingEvidenceReader($f, $f, $f, $f->validator, Fixture::profile()))->read($req, $binding);
        self::assertNotNull($evidence);
        $prompt = $composer->compose($req, $binding, $evidence);
        $transportRequest = $prompt->request(
            new A\InvocationRef($req->scope->tenantId, new A\InvocationKey('inv-flex-1')),
            new A\EgressDecisionRef('egress:1', 'policy:v1', $f->date(), $f->date()->modify('+30 seconds')),
            $f->date()->modify('+30 seconds'),
        );
        $result = $transport->send($transportRequest, $f->token());

        self::assertSame(A\DispatchCertainty::Sent, $result->certainty);
        self::assertNotNull($capturedRequest);
        self::assertSame('eu-west', $capturedRequest->getHeaderLine('X-Tenant-Route'));
        self::assertSame('2026-01-01', $capturedRequest->getHeaderLine('api-version'));
        self::assertSame('sk-test-azure-secret-123', $capturedRequest->getHeaderLine('api-key'));
        self::assertSame('', $capturedRequest->getHeaderLine('Authorization'));
    }
}

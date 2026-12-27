<?php

declare(strict_types=1);

namespace KnowKit\Answer\Adapter;

use DateTimeImmutable;
use KnowKit\Answer\Adapter\Psr18\Deployment;
use KnowKit\Answer\Adapter\Psr18\HostHttpPolicy;
use KnowKit\Answer\Adapter\Psr18\HttpLimits;
use KnowKit\Answer\Adapter\Psr18\OpenAiRequest;
use KnowKit\Answer\Adapter\Psr18\OpenAiResponse;
use KnowKit\Answer\Domain as A;
use KnowKit\Answer\Port\CredentialResolver;
use KnowKit\Answer\Port\ModelTransport;
use KnowKit\Answer\Profile\Readiness;
use KnowKit\Port\Clock;
use KnowKit\Port\Tokenizer;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/** One host-configured, non-streaming chat-completions POST. Never retries or discovers endpoints. */
final readonly class OpenAiCompatibleTransport implements ModelTransport
{
    /** @param null|\Closure(A\ResolvedModelBinding): Deployment $deploymentResolver Optional per-request deployment resolver for multi-tenant hosts. */
    public function __construct(
        private Clock $clock,
        private ?ClientInterface $client = null,
        private ?RequestFactoryInterface $requests = null,
        private ?StreamFactoryInterface $streams = null,
        private ?CredentialResolver $credentials = null,
        private ?HostHttpPolicy $policy = null,
        private ?Deployment $deployment = null,
        private ?Tokenizer $tokenizer = null,
        private ?\Closure $deploymentResolver = null,
    ) {
        if ($deployment !== null && $deploymentResolver !== null) {
            throw new \InvalidArgumentException('Provide either deployment or deploymentResolver, not both');
        }
    }

    public function descriptor(): A\TransportDescriptor
    {
        return new A\TransportDescriptor('openai-compatible-psr18', '1', true);
    }

    /** Metadata only. No credential resolution, policy invocation, DNS or provider IO. */
    public function readiness(): Readiness
    {
        if (($this->deployment === null && $this->deploymentResolver === null) || $this->policy === null) {
            return new Readiness(A\UnavailableComponent::Transport);
        }
        if ($this->client === null || $this->requests === null || $this->streams === null) {
            return new Readiness(A\UnavailableComponent::HttpClient);
        }
        if ($this->credentials === null || ($this->deployment !== null && !$this->deployment->binding->credentialRef->present)) {
            return new Readiness(A\UnavailableComponent::Credentials);
        }

        return new Readiness(null);
    }

    private function deploymentFor(A\TransportRequest $request): Deployment
    {
        if ($this->deploymentResolver !== null) {
            /** @var mixed $resolved */
            $resolved = ($this->deploymentResolver)($request->identity->binding);
            if (!$resolved instanceof Deployment) {
                throw new A\TransportUnavailable(A\UnavailableComponent::Transport);
            }
            return $resolved;
        }
        if ($this->deployment === null) {
            throw new A\TransportUnavailable(A\UnavailableComponent::Transport);
        }

        return $this->deployment;
    }

    public function send(A\TransportRequest $request, A\CancellationToken $cancellation): A\TransportResult
    {
        $unavailable = $this->readiness()->unavailable;
        if ($unavailable !== null) {
            throw new A\TransportUnavailable($unavailable);
        }
        $started = hrtime(true);
        try {
            $deployment = $this->deploymentFor($request);
            $this->requireRequest($request, $deployment);
            if ($this->stopped($request, $cancellation)) {
                return $this->notSent();
            }
            $http = $this->prepare($request, $deployment, $started);
            if ($http === null || $this->stopped($request, $cancellation) || $this->elapsed($deployment, $started)) {
                return $this->notSent();
            }
            // Host credential/policy callbacks may outlive the pinned capability lease.
            $request->identity->binding->requireCurrent($this->now());
        } catch (A\TransportUnavailable $unavailable) {
            throw $unavailable;
        } catch (\Throwable) {
            return $this->notSent();
        }

        return $this->exchange($http, $request, $deployment, $cancellation, $started);
    }

    private function exchange(
        \Psr\Http\Message\RequestInterface $http,
        A\TransportRequest $request,
        Deployment $deployment,
        A\CancellationToken $cancellation,
        int $started,
    ): A\TransportResult {
        // From the first sendRequest instruction onward, failure cannot prove non-dispatch.
        try {
            if ($this->client === null) {
                return OpenAiResponse::unknown();
            }
            $response = $this->client->sendRequest($http);
            $bytes = $this->read($response->getBody(), $request, $deployment, $cancellation, $started);
            if ($bytes === null || $this->stopped($request, $cancellation) || $this->elapsed($deployment, $started)) {
                return OpenAiResponse::unknown();
            }

            return OpenAiResponse::parse($response, $bytes, $deployment);
        } catch (\Throwable) {
            return OpenAiResponse::unknown();
        }
    }

    private function read(
        \Psr\Http\Message\StreamInterface $body,
        A\TransportRequest $request,
        Deployment $deployment,
        A\CancellationToken $cancellation,
        int $started,
    ): ?string {
        $limit = $deployment->http->responseBytes;
        try {
            $bytes = '';
            while (!self::isEof($body)) {
                if ($this->stopped($request, $cancellation) || $this->elapsed($deployment, $started)) {
                    return null;
                }
                $chunk = $body->read(max(1, min(8192, $limit + 1 - strlen($bytes))));
                if ($chunk === '') {
                    if (self::isEof($body)) {
                        break;
                    }

                    return null;
                }
                if (strlen($bytes) + strlen($chunk) > $limit) {
                    return null;
                }
                $bytes .= $chunk;
            }

            return $bytes;
        } finally {
            $body->close();
        }
    }

    /** @phpstan-impure */
    private static function isEof(\Psr\Http\Message\StreamInterface $body): bool
    {
        return $body->eof();
    }

    private function requireRequest(A\TransportRequest $request, Deployment $deployment): void
    {
        if (!$deployment->binding->credentialRef->present) {
            throw new A\TransportUnavailable(A\UnavailableComponent::Credentials);
        }
        $binding = $request->identity->binding;
        if (!$binding->equals($deployment->binding) || !$binding->transport->equals($this->descriptor())) {
            throw new \InvalidArgumentException('Pinned deployment mismatch');
        }
        $binding->requireCurrent($this->now());
        OpenAiRequest::requireExact($request);
        $binding->assertInput($request->bytes, '', $deployment->limits, $this->tokenizer);
    }

    private function prepare(A\TransportRequest $request, Deployment $deployment, int $started): ?\Psr\Http\Message\RequestInterface
    {
        if ($this->policy === null || $this->client === null
            || $this->requests === null || $this->streams === null || $this->credentials === null) {
            return null;
        }
        $binding = $request->identity->binding;
        $credential = $this->credentials->resolve($binding->scope, $binding->credentialRef, $binding);
        if ($credential === null) {
            throw new A\TransportUnavailable(A\UnavailableComponent::Credentials);
        }
        if (preg_match('/^[\x21-\x7e]+$/D', $credential->reveal()) !== 1) {
            throw new A\TransportUnavailable(A\UnavailableComponent::Credentials);
        }
        $remaining = (int) floor(((float) $request->identity->deadline->format('U.u') - (float) $this->now()->format('U.u')) * 1000);
        $total = min($remaining, $deployment->http->totalMilliseconds - (int) ceil((hrtime(true) - $started) / 1000000), $deployment->limits->deadlineSeconds * 1000);
        if ($total < 1 || !$this->policy->prepare($this->client, $deployment, new HttpLimits(
            min($total, $deployment->http->connectMilliseconds),
            $total,
            $deployment->http->responseBytes,
        ))) {
            return null;
        }

        $authName = 'Authorization';
        $authValue = 'Bearer ' . $credential->reveal();
        if ($deployment->authHeader !== null) {
            /** @var mixed $pair */
            $pair = ($deployment->authHeader)($credential);
            if (
                !is_array($pair)
                || count($pair) !== 2
                || !array_key_exists(0, $pair)
                || !array_key_exists(1, $pair)
                || !is_string($pair[0])
                || !is_string($pair[1])
            ) {
                throw new A\TransportUnavailable(A\UnavailableComponent::Credentials);
            }
            try {
                Deployment::validateHeader($pair[0], $pair[1], true);
            } catch (\InvalidArgumentException) {
                throw new A\TransportUnavailable(A\UnavailableComponent::Credentials);
            }
            [$authName, $authValue] = $pair;
        }

        $http = $this->requests->createRequest('POST', $deployment->endpoint)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json');
        foreach ($deployment->extraHeaders as $headerName => $headerValue) {
            $http = $http->withHeader($headerName, $headerValue);
        }

        return $http
            ->withHeader($authName, $authValue)
            ->withBody($this->streams->createStream($request->bytes));
    }

    /** Live host observations must not be treated as memoized values.
     * @phpstan-impure
     */
    private function stopped(A\TransportRequest $request, A\CancellationToken $cancellation): bool
    {
        $now = $this->now();

        return $cancellation->isCancelled() || $request->identity->deadline <= $now
            || $request->identity->egressDecision->checkedAt > $now || $request->identity->egressDecision->expiresAt <= $now;
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->clock->now()->value);
    }

    private function notSent(): A\TransportResult
    {
        return new A\TransportResult(A\DispatchCertainty::KnownNotSent, null, false, new A\UsageObservation());
    }

    private function elapsed(Deployment $deployment, int $started): bool
    {
        $limit = min($deployment->http->totalMilliseconds, $deployment->limits->deadlineSeconds * 1000);

        return (hrtime(true) - $started) / 1000000 >= $limit;
    }

    public function __debugInfo(): array
    {
        return ['descriptor' => $this->descriptor(), 'configured' => $this->readiness()->configured()];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Transport collaborators cannot be serialized');
    }
}

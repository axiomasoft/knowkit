<?php

declare(strict_types=1);

namespace KnowKit\Distill\Adapter;

use KnowKit\Distill\Domain\{DistillOutput, DistillRequest};
use KnowKit\Distill\Port\DistillModelTransport;
use KnowKit\Domain\Contract\{Jcs, JsonObject, StrictJson};
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\{RequestFactoryInterface, StreamFactoryInterface, StreamInterface};

/**
 * Production PSR-18 OpenAI-compatible chat-completions transport for distillation.
 *
 * Enforces explicit HTTPS endpoints, strict header/CR-LF validation, non-leaking credential
 * callbacks, bounded response reads, and fail-closed JSON extraction. Callers must still
 * invoke through GatedDistillGateway / PolicyChecks::transmit().
 */
final readonly class OpenAiCompatibleDistillTransport implements DistillModelTransport
{
    public const DEFAULT_MAX_RESPONSE_BYTES = 524288;

    public const DEFAULT_SYSTEM_PROMPT = 'You are a deterministic document distiller. Return only the requested JSON object while preserving all @@KK_ATOM_*@@ placeholders verbatim.';

    /** @var list<string> */
    private const FORBIDDEN_HEADERS = ['host', 'content-length', 'transfer-encoding', 'authorization', 'content-type'];

    /** @var array<string, string> */
    private array $extraHeaders;

    private string $endpointHost;

    /**
     * @param string $endpoint Explicit HTTPS endpoint URL (no embedded credentials, fragment, or control chars).
     * @param \Closure(DistillRequest): string $credentialProvider Secret token resolver called per request.
     * @param array<string, string> $extraHeaders Optional extra HTTP headers (no CR/LF/control chars or forbidden overrides).
     * @param (\Closure(string): array{0: string, 1: string})|null $authHeader Optional custom auth header formatter.
     */
    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        private string $endpoint,
        private \Closure $credentialProvider,
        private string $systemPrompt = self::DEFAULT_SYSTEM_PROMPT,
        private int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        array $extraHeaders = [],
        private ?\Closure $authHeader = null,
    ) {
        $url = parse_url($endpoint);
        if (
            !is_array($url)
            || ($url['scheme'] ?? null) !== 'https'
            || empty($url['host'])
            || isset($url['user'])
            || isset($url['pass'])
            || isset($url['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $endpoint) === 1
        ) {
            throw new \InvalidArgumentException('Explicit HTTPS endpoint required');
        }
        $this->endpointHost = $url['host'];

        if (trim($systemPrompt) === '' || strlen($systemPrompt) > 32768 || preg_match('//u', $systemPrompt) !== 1) {
            throw new \InvalidArgumentException('Valid non-empty UTF-8 systemPrompt up to 32768 bytes required');
        }
        if ($maxResponseBytes < 1 || $maxResponseBytes > 16777216) {
            throw new \InvalidArgumentException('maxResponseBytes must be 1..16777216');
        }
        if (count($extraHeaders) > 32) {
            throw new \InvalidArgumentException('Bounded extraHeaders required');
        }

        $validatedHeaders = [];
        foreach ($extraHeaders as $name => $value) {
            /** @var int|string $name */
            /** @var mixed $value */
            if (!is_string($name) || !is_string($value)) {
                throw new \InvalidArgumentException('HTTP header names and values must be strings');
            }
            self::validateHeader($name, $value, false);
            $validatedHeaders[$name] = $value;
        }
        $this->extraHeaders = $validatedHeaders;
    }

    public function isFixture(): bool
    {
        return false;
    }

    public function send(DistillRequest $request): DistillOutput
    {
        try {
            /** @var mixed $secret */
            $secret = ($this->credentialProvider)($request);
            if (!is_string($secret) || preg_match('/^[\x21-\x7e]+$/D', $secret) !== 1) {
                return self::incomplete();
            }

            $authName = 'Authorization';
            $authValue = 'Bearer ' . $secret;
            if ($this->authHeader !== null) {
                /** @var mixed $pair */
                $pair = ($this->authHeader)($secret);
                if (
                    !is_array($pair)
                    || count($pair) !== 2
                    || !array_key_exists(0, $pair)
                    || !array_key_exists(1, $pair)
                    || !is_string($pair[0])
                    || !is_string($pair[1])
                ) {
                    return self::incomplete();
                }
                self::validateHeader($pair[0], $pair[1], true);
                [$authName, $authValue] = $pair;
            }

            $bodyBytes = Jcs::canonicalize(new JsonObject([
                'model' => $request->profile->modelId,
                'stream' => false,
                'temperature' => 0,
                'messages' => [
                    new JsonObject(['role' => 'system', 'content' => $this->systemPrompt]),
                    new JsonObject(['role' => 'user', 'content' => $request->promptBytes]),
                ],
            ]));

            $http = $this->requests->createRequest('POST', $this->endpoint)
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Accept', 'application/json');
            foreach ($this->extraHeaders as $name => $value) {
                $http = $http->withHeader($name, $value);
            }
            $http = $http
                ->withHeader($authName, $authValue)
                ->withBody($this->streams->createStream($bodyBytes));

            $response = $this->client->sendRequest($http);
            if ($response->getStatusCode() !== 200) {
                return self::incomplete();
            }
            $mediaType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
            if ($mediaType !== 'application/json') {
                return self::incomplete();
            }

            $raw = $this->readBounded($response->getBody(), $this->maxResponseBytes);
            if ($raw === null) {
                return self::incomplete();
            }

            return $this->parseResponse($raw);
        } catch (\Throwable) {
            return self::incomplete();
        }
    }

    public static function validateHeader(string $name, string $value, bool $allowAuthorization = false): void
    {
        if (preg_match('/\A[!#$%&\'*+\-.^_`|~0-9A-Za-z]{1,128}\z/D', $name) !== 1) {
            throw new \InvalidArgumentException('Invalid HTTP header name');
        }
        $lower = strtolower($name);
        if (in_array($lower, self::FORBIDDEN_HEADERS, true) && !($allowAuthorization && $lower === 'authorization')) {
            throw new \InvalidArgumentException('Forbidden HTTP header override: ' . $name);
        }
        if ($value === '' || strlen($value) > 4096 || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException('Invalid HTTP header value');
        }
    }

    private function readBounded(StreamInterface $body, int $limit): ?string
    {
        try {
            $bytes = '';
            while (!self::isEof($body)) {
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
    private static function isEof(StreamInterface $body): bool
    {
        return $body->eof();
    }

    private function parseResponse(string $raw): DistillOutput
    {
        $decoded = StrictJson::decode($raw, $this->maxResponseBytes);
        if (!$decoded instanceof JsonObject || $decoded->get('error') !== null) {
            return self::incomplete();
        }

        $choices = $decoded->get('choices');
        if (!is_array($choices) || count($choices) !== 1 || !($choices[0] ?? null) instanceof JsonObject) {
            return self::incomplete();
        }
        $choice = $choices[0];
        if ($choice->get('finish_reason') !== 'stop') {
            return self::incomplete();
        }
        $message = $choice->get('message');
        if (
            !$message instanceof JsonObject
            || $message->get('role') !== 'assistant'
            || $message->get('refusal') !== null
            || $message->get('tool_calls') !== null
            || $message->get('function_call') !== null
        ) {
            return self::incomplete();
        }
        $content = $message->get('content');
        if (!is_string($content) || trim($content) === '' || preg_match('//u', $content) !== 1) {
            return self::incomplete();
        }

        $inputTokens = 0;
        $outputTokens = 0;
        $usage = $decoded->get('usage');
        if ($usage instanceof JsonObject) {
            $prompt = $usage->get('prompt_tokens');
            $completion = $usage->get('completion_tokens');
            if (is_int($prompt) && $prompt >= 0) {
                $inputTokens = $prompt;
            }
            if (is_int($completion) && $completion >= 0) {
                $outputTokens = $completion;
            }
        }

        return new DistillOutput(
            complete: true,
            text: $content,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            fixture: false,
        );
    }

    private static function incomplete(): DistillOutput
    {
        return new DistillOutput(complete: false, text: null, fixture: false);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'endpointHost' => $this->endpointHost,
            'maxResponseBytes' => $this->maxResponseBytes,
            'extraHeaderCount' => count($this->extraHeaders),
            'customAuthHeader' => $this->authHeader !== null,
        ];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('OpenAiCompatibleDistillTransport cannot be serialized');
    }
}

<?php

declare(strict_types=1);

namespace KnowKit\Http\Client;

use KnowKit\Http\Server\Request;
use KnowKit\Http\Server\Response;

/** Native PHP HTTP(S), verified TLS defaults, bounded buffers and no redirects. */
final readonly class StreamTransport implements Transport
{
    /** RFC 9110 §5.3 comma-combinable list headers permitted to appear multiple times. */
    private const MULTI_VALUE_HEADERS = [
        'accept',
        'accept-encoding',
        'allow',
        'cache-control',
        'connection',
        'link',
        'proxy-authenticate',
        'vary',
        'via',
        'warning',
        'www-authenticate',
    ];

    /**
     * Read bodies are capped at 8 MiB and then base64-encoded. Citation and metadata
     * documents are each capped at 256 KiB. The remainder is envelope framing.
     */
    public const MAX_RESPONSE_BYTES = 11184812 + 262144 + 262144 + 65536;

    /** @var array<string, string> */
    private array $authenticationHeaders;

    /**
     * Host-owned authentication headers only; operation headers belong to Client.
     *
     * @param array<string, mixed> $authenticationHeaders
     */
    public function __construct(
        private string $baseUrl,
        #[\SensitiveParameter] array $authenticationHeaders = [],
        bool $allowInsecureLoopbackAuth = false,
    ) {
        $parts = parse_url($baseUrl);
        if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $baseUrl) || str_ends_with($baseUrl, '/')) {
            throw new \InvalidArgumentException('HTTP base URL required without credentials or trailing slash');
        }
        $validated = [];
        foreach ($authenticationHeaders as $name => $value) {
            if (!in_array(strtolower($name), ['authorization', 'cookie'], true)
                || !is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new \InvalidArgumentException('Host authentication headers required');
            }
            $validated[$name] = $value;
        }
        if ($validated !== [] && $parts['scheme'] !== 'https') {
            $host = strtolower(trim($parts['host'], '[]'));
            $isLoopback = $host === 'localhost'
                || $host === '::1'
                || (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.'));
            if (!$allowInsecureLoopbackAuth || !$isLoopback) {
                throw new \InvalidArgumentException('Authentication headers require HTTPS transport');
            }
        }
        $this->authenticationHeaders = $validated;
    }

    public function send(Request $request, int $timeoutMs): Response
    {
        if ($timeoutMs < 1 || preg_match('/^[A-Z]+$/D', $request->method) !== 1
            || strlen($request->target) > 2048
            || preg_match('~^/v1/[a-zA-Z0-9/._-]+$~D', $request->target) !== 1
            || self::hasUnsafePathSegment($request->target)) {
            throw new \InvalidArgumentException('Bounded versioned request required');
        }
        $headers = $this->headers($request);
        $deadline = hrtime(true) + $timeoutMs * 1000000;
        $context = stream_context_create([
            'http' => [
                'method' => $request->method,
                'header' => implode("\r\n", $headers),
                'content' => $request->read(1403000),
                'timeout' => $timeoutMs / 1000,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'protocol_version' => 1.1,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
                'disable_compression' => true,
            ],
        ]);
        $stream = @fopen($this->baseUrl . $request->target, 'rb', false, $context);
        if ($stream === false) {
            throw new TransportFailure(timedOut: hrtime(true) >= $deadline);
        }
        try {
            $body = $this->body(stream: $stream, deadline: $deadline);
            $metadata = stream_get_meta_data($stream);
            [$status, $responseHeaders] = $this->responseHeaders($metadata['wrapper_data'] ?? []);

            return new Response(status: $status, body: $body, headers: $responseHeaders);
        } finally {
            fclose($stream);
        }
    }

    private static function hasUnsafePathSegment(string $target): bool
    {
        foreach (explode('/', ltrim($target, '/')) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function headers(Request $request): array
    {
        $headers = ['Connection: close'];
        foreach ($this->authenticationHeaders as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        foreach (['Content-Type', 'Accept', 'KnowKit-Schema-Version', 'Request-ID',
            'Idempotency-Key', 'Expected-Epoch', 'Expected-Revision'] as $name) {
            $value = $request->header($name);
            if ($value !== null) {
                $headers[] = $name . ': ' . $value;
            }
        }

        return $headers;
    }

    /** @param resource $stream */
    private function body(mixed $stream, int $deadline): string
    {
        $body = '';
        $nextTimeoutUpdate = 0;
        while (!feof($stream)) {
            $now = hrtime(true);
            $remaining = $deadline - $now;
            if ($remaining <= 0) {
                throw new TransportFailure(timedOut: true);
            }
            if ($now >= $nextTimeoutUpdate || $remaining < 250_000_000) {
                $microseconds = max(1, (int) ceil($remaining / 1000));
                stream_set_timeout($stream, intdiv($microseconds, 1000000), $microseconds % 1000000);
                $nextTimeoutUpdate = $now + 100_000_000;
            }
            $part = @fread($stream, max(1, min(65536, self::MAX_RESPONSE_BYTES + 1 - strlen($body))));
            $metadata = stream_get_meta_data($stream);
            if ($metadata['timed_out']) {
                throw new TransportFailure(timedOut: true);
            }
            if ($part === false || ($part === '' && !feof($stream))) {
                throw new TransportFailure();
            }
            $body .= $part;
            if (strlen($body) > self::MAX_RESPONSE_BYTES) {
                throw new ProtocolFailure();
            }
        }

        return $body;
    }

    /**
     * @param list<string> $lines
     * @return array{0: int, 1: array<string, string>}
     */
    private function responseHeaders(array $lines): array
    {
        $status = 0;
        $headers = [];
        foreach ($lines as $line) {
            if (preg_match('~^HTTP/\S+ ([1-5][0-9]{2})(?: |$)~', $line, $match)) {
                $status = (int) $match[1];
                $headers = [];
                continue;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) !== 2 || preg_match('/^[!#$%&\x27*+.^_`|~0-9a-z-]+$/Di', $parts[0]) !== 1) {
                throw new ProtocolFailure();
            }
            $name = strtolower($parts[0]);
            $value = trim($parts[1]);
            if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new ProtocolFailure();
            }
            if (isset($headers[$name])) {
                if (!in_array($name, self::MULTI_VALUE_HEADERS, true)) {
                    throw new ProtocolFailure();
                }
                $headers[$name] .= ', ' . $value;
            } else {
                $headers[$name] = $value;
            }
        }
        if ($status < 200 || ($status >= 300 && $status < 400)) {
            throw new ProtocolFailure();
        }

        return [$status, $headers];
    }

    public function __debugInfo(): array
    {
        return ['transport' => 'http'];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('StreamTransport cannot be serialized');
    }
}

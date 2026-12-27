<?php

declare(strict_types=1);

namespace KnowKit\Answer\Adapter\Psr18;

use KnowKit\Answer\Domain\AnswerLimits;
use KnowKit\Answer\Domain\Credential;
use KnowKit\Answer\Domain\ResolvedModelBinding;

/** Trusted explicit endpoint, never inferred from a provider name or model input. */
final readonly class Deployment
{
    /** @var list<string> */
    private const FORBIDDEN_HEADERS = ['host', 'content-length', 'transfer-encoding', 'authorization'];

    /**
     * @param array<string, string> $extraHeaders Optional extra HTTP headers (no CR/LF/control chars or forbidden overrides).
     * @param (\Closure(Credential): array{0: string, 1: string})|null $authHeader Optional custom auth header formatter.
     */
    public function __construct(
        public ResolvedModelBinding $binding,
        public string $endpoint,
        public AnswerLimits $limits = new AnswerLimits(),
        public HttpLimits $http = new HttpLimits(5000, 60000, 131072),
        public array $extraHeaders = [],
        public ?\Closure $authHeader = null,
    ) {
        $url = parse_url($endpoint);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https' || empty($url['host'])
            || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $endpoint) === 1) {
            throw new \InvalidArgumentException('Explicit HTTPS endpoint required');
        }
        if (count($extraHeaders) > 32) {
            throw new \InvalidArgumentException('Bounded extraHeaders required');
        }
        foreach ($extraHeaders as $name => $value) {
            /** @var int|string $name */
            /** @var mixed $value */
            if (!is_string($name) || !is_string($value)) {
                throw new \InvalidArgumentException('HTTP header names and values must be strings');
            }
            self::validateHeader($name, $value, false);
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
}

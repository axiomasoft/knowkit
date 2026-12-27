<?php

declare(strict_types=1);

namespace KnowKit\Http\Server\Limits;

/** Immutable HTTP server request body size and Retry-After limits. */
final readonly class ServerLimits
{
    public const DEFAULT_BODY_BYTES = 262144;
    public const HARD_MAX_BODY_BYTES = 67108864;
    public const DEFAULT_RETRY_AFTER_SECONDS = 60;

    /** @param array<string, int> $operationBodyBytes */
    public function __construct(
        public int $defaultBodyBytes = self::DEFAULT_BODY_BYTES,
        public array $operationBodyBytes = ['addVersion' => 1403000],
        public int $retryAfterSeconds = self::DEFAULT_RETRY_AFTER_SECONDS,
    ) {
        if ($defaultBodyBytes < 1 || $defaultBodyBytes > self::HARD_MAX_BODY_BYTES) {
            throw new \InvalidArgumentException(
                'defaultBodyBytes must be between 1 and ' . self::HARD_MAX_BODY_BYTES,
            );
        }
        if ($retryAfterSeconds < 1 || $retryAfterSeconds > 3600) {
            throw new \InvalidArgumentException('retryAfterSeconds must be between 1 and 3600');
        }
        foreach ($operationBodyBytes as $operation => $limit) {
            /** @var int|string $operation */
            /** @var mixed $limit */
            if (!is_string($operation) || $operation === '' || !is_int($limit) || $limit < 1 || $limit > self::HARD_MAX_BODY_BYTES) {
                throw new \InvalidArgumentException('Invalid operation body byte limit');
            }
        }
    }

    public function bodyLimitFor(string $operation): int
    {
        return $this->operationBodyBytes[$operation] ?? $this->defaultBodyBytes;
    }
}

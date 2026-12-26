<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Catalog;

/** Bounded PostgreSQL lock, statement, and wall-clock deadline settings for catalog transactions. */
final readonly class TransactionTimeouts
{
    public function __construct(
        public string $lockTimeout = '500ms',
        public string $statementTimeout = '2s',
        public int $deadlineNs = 2_000_000_000,
    ) {
        self::assertBounded($lockTimeout);
        self::assertBounded($statementTimeout);
        if ($deadlineNs < 1_000_000 || $deadlineNs > 60_000_000_000) {
            throw new \InvalidArgumentException('Bounded transaction timeout required');
        }
    }

    private static function assertBounded(string $interval): void
    {
        if (preg_match('/\A([1-9][0-9]{0,4})(ms|s)\z/D', $interval, $match) !== 1) {
            throw new \InvalidArgumentException('Bounded transaction timeout required');
        }
        $ms = (int) $match[1] * ($match[2] === 's' ? 1000 : 1);
        if ($ms < 1 || $ms > 60_000) {
            throw new \InvalidArgumentException('Bounded transaction timeout required');
        }
    }
}

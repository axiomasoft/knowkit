<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Reconciliation;

/** Typed snapshot of a reconciliation run checkpoint. */
final readonly class RecoveryCheckpoint
{
    public function __construct(
        public string $stage,
        public ?string $cursor,
        public int $count,
        public string $digest,
        public string $sequence,
        public string $revision,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            stage: (string) $row['stage'],
            cursor: $row['cursor'] === null ? null : (string) $row['cursor'],
            count: (int) $row['scanned'],
            digest: (string) $row['digest'],
            sequence: (string) $row['recovery_sequence'],
            revision: (string) $row['revision'],
        );
    }

    /** @return array{stage: string, cursor: ?string, count: int, digest: string, sequence: string, revision: string} */
    public function toArray(): array
    {
        return [
            'stage' => $this->stage,
            'cursor' => $this->cursor,
            'count' => $this->count,
            'digest' => $this->digest,
            'sequence' => $this->sequence,
            'revision' => $this->revision,
        ];
    }
}

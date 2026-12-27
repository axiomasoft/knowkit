<?php

declare(strict_types=1);

namespace KnowKit\TrainingExport\Adapter;

use KnowKit\Domain\{DomainFailure, Outcome, ProfileId};
use KnowKit\TrainingExport\Port\PiiRedactor;

/**
 * Fail-closed composite PII redactor: applies every child redactor in sequence
 * and rejects any output flagged as containing residual PII by ANY child redactor.
 */
final readonly class CompositePiiRedactor implements PiiRedactor
{
    /** @var list<PiiRedactor> */
    private array $redactors;

    /** @param array<PiiRedactor> $redactors */
    public function __construct(
        private ProfileId $profileId,
        array $redactors,
    ) {
        if ($redactors === []) {
            throw new \InvalidArgumentException('CompositePiiRedactor requires at least one child redactor');
        }
        $normalized = [];
        foreach ($redactors as $redactor) {
            /** @var mixed $redactor */
            if (!$redactor instanceof PiiRedactor) {
                throw new \InvalidArgumentException('All child redactors must implement PiiRedactor');
            }
            $normalized[] = $redactor;
        }
        $this->redactors = $normalized;
    }

    public function id(): ProfileId
    {
        return $this->profileId;
    }

    public function redact(string $utf8): string
    {
        $current = $utf8;
        foreach ($this->redactors as $redactor) {
            $current = $redactor->redact($current);
        }

        return $current;
    }

    public function containsResidualPii(string $utf8): bool
    {
        foreach ($this->redactors as $redactor) {
            if ($redactor->containsResidualPii($utf8)) {
                return true;
            }
        }

        return false;
    }

    public function redactOrFail(string $utf8): string
    {
        $redacted = $this->redact($utf8);
        if ($this->containsResidualPii($redacted)) {
            throw new DomainFailure(Outcome::Denied, 'pii_redaction_failed');
        }

        return $redacted;
    }
}

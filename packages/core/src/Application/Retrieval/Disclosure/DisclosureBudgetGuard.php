<?php
declare(strict_types=1);

namespace KnowKit\Application\Retrieval\Disclosure;

use KnowKit\Domain as D;
use KnowKit\Port\Tokenizer;

/** Shared fragment, byte, asset, and exact-tokenizer budget guard for disclosure paths. */
final readonly class DisclosureBudgetGuard
{
    public function __construct(private ?Tokenizer $tokenizer = null)
    {
    }

    /**
     * @param list<D\SelectionUnit> $units
     * @param list<string>|null $overrideTexts Parallel text list when enforcing limits on derived resolution artifacts.
     */
    public function enforce(array $units, D\SelectionLimits $limits, ?array $overrideTexts = null): void
    {
        if (count($units) > $limits->maxFragments) {
            throw new D\DomainFailure(D\Outcome::Incompatible, 'limit_exceeded');
        }
        $bytes = $tokens = 0;
        $assets = [];
        $checkedTokenizer = false;
        foreach ($units as $index => $unit) {
            $text = $overrideTexts !== null ? $overrideTexts[$index] : $unit->budgetText();
            $size = strlen($text);
            $bytes += $size;
            foreach ($unit->assetKeys as $key) {
                $assets[$key] = true;
            }
            if ($size > $limits->maxBytesPerFragment || $bytes > $limits->maxBytes || count($assets) > $limits->maxAssets) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'limit_exceeded');
            }
            if ($limits->maxTokens !== null) {
                if ($this->tokenizer === null || $limits->tokenizer === null) {
                    throw new D\DomainFailure(D\Outcome::Incompatible, 'tokenizer_required');
                }
                if (!$checkedTokenizer) {
                    $this->tokenizer->capabilities()->requireExact($limits->tokenizer);
                    $checkedTokenizer = true;
                }
                $count = $this->tokenizer->count($text, $limits->tokenizer);
                if ($count < 0) {
                    throw new D\DomainFailure(D\Outcome::Incompatible, 'adapter_contract_violation');
                }
                if ($count > $limits->maxTokens - $tokens) {
                    throw new D\DomainFailure(D\Outcome::Incompatible, 'limit_exceeded');
                }
                $tokens += $count;
            }
        }
    }
}

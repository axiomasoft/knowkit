<?php

declare(strict_types=1);

namespace KnowKit\TrainingExport\Rewards;

use KnowKit\TrainingExport\Domain\TrainingTraceRecord;

final readonly class DeterministicRewardSuite
{
    /** @var list<HostDomainRewardHook> */
    private array $hostHooks;

    /** @var array<string, int> */
    private array $weightsBps;

    /**
     * @param HostDomainRewardHook|array<HostDomainRewardHook>|null $hostHook
     * @param array<string, int> $weightsBps Optional integer basis-point weights per component (10000 = 1.0x).
     */
    public function __construct(
        private GroundingRewardVerifier $grounding = new GroundingRewardVerifier(),
        private InvariantComplianceVerifier $invariants = new InvariantComplianceVerifier(),
        HostDomainRewardHook|array|null $hostHook = null,
        array $weightsBps = [],
    ) {
        $rawHooks = match (true) {
            $hostHook === null => [],
            $hostHook instanceof HostDomainRewardHook => [$hostHook],
            default => $hostHook,
        };
        $hooks = [];
        $seenIds = ['grounding' => true, 'invariants' => true];
        foreach ($rawHooks as $hook) {
            /** @var mixed $hook */
            if (!$hook instanceof HostDomainRewardHook) {
                throw new \InvalidArgumentException('All host reward hooks must implement HostDomainRewardHook');
            }
            $id = $hook->id();
            if ($id === '' || isset($seenIds[$id])) {
                throw new \InvalidArgumentException('Unique non-reserved host reward hook id required: ' . $id);
            }
            $seenIds[$id] = true;
            $hooks[] = $hook;
        }

        $validatedWeights = [];
        foreach ($weightsBps as $component => $bps) {
            /** @var int|string $component */
            /** @var mixed $bps */
            if (!is_string($component) || $component === '' || !is_int($bps) || $bps < 0 || $bps > 100000) {
                throw new \InvalidArgumentException('Component weightBps must be an integer between 0 and 100000');
            }
            $validatedWeights[$component] = $bps;
        }

        $this->hostHooks = $hooks;
        $this->weightsBps = $validatedWeights;
    }

    /**
     * @param list<string> $citations
     * @param array<string, bool|int|string> $observedInvariants
     */
    public function evaluate(
        TrainingTraceRecord $trace,
        string $candidateResponse,
        array $citations = [],
        array $observedInvariants = [],
        bool $requireGrounding = true,
    ): RewardScore {
        $groundingScore = $this->grounding->evaluate(
            $trace->citationAliasMap,
            $candidateResponse,
            $citations,
            $requireGrounding,
        );

        $invariantScore = $this->invariants->evaluate(
            $trace->layerStack,
            $observedInvariants,
            $trace->lockedInvariants,
        );

        $breakdown = [
            'grounding' => $this->applyWeight('grounding', $groundingScore),
            'invariants' => $this->applyWeight('invariants', $invariantScore),
        ];
        $total = $breakdown['grounding'] + $breakdown['invariants'];

        foreach ($this->hostHooks as $hook) {
            $hostScore = $this->applyWeight($hook->id(), RewardScore::clamp($hook->evaluate($trace, $candidateResponse)));
            $breakdown[$hook->id()] = $hostScore;
            $total += $hostScore;
        }

        return new RewardScore($total, $breakdown);
    }

    private function applyWeight(string $component, int $score): int
    {
        if ($this->weightsBps === []) {
            return $score;
        }
        $bps = $this->weightsBps[$component] ?? 10000;

        return intdiv($score * $bps, 10000);
    }
}

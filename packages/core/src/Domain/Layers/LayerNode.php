<?php
declare(strict_types=1);

namespace KnowKit\Domain\Layers;

use KnowKit\Domain\{DomainFailure, Fingerprint, LocalId, Outcome, ValueGuard};
use KnowKit\Domain\Contract\{HashDomain, JsonObject};

final readonly class LayerNode
{
    private Fingerprint $digest;

    /**
     * @param list<LayerId> $dependsOnLayerIds
     * @param list<string> $lockedKeys
     * @param list<LocalId> $denySelectors
     */
    public function __construct(
        public LayerId $layerId,
        public array $dependsOnLayerIds,
        public TrustTier $trustTier,
        public DeliveryMode $deliveryMode,
        public MergeStrategy $mergeStrategy,
        public DisclosureMode $disclosureMode,
        public array $lockedKeys,
        public JsonObject $ruleValues,
        public array $denySelectors,
        public LayerBudgetPolicy $budget,
        public LayerBacking $backing,
    ) {
        ValueGuard::objects($dependsOnLayerIds, LayerId::class, 32);
        $depValues = array_map(static fn(LayerId $id): string => $id->value, $dependsOnLayerIds);
        if (count(array_unique($depValues)) !== count($depValues)) {
            throw new \InvalidArgumentException('Duplicate dependsOnLayerIds');
        }

        RuleValueValidator::assertKeyList($lockedKeys, 'lockedKeys');
        RuleValueValidator::assertRuleMap($ruleValues, 'ruleValues');
        if ($trustTier !== TrustTier::TrustedDirective
            && ($mergeStrategy === MergeStrategy::ImmutableSeal || $lockedKeys !== [])) {
            throw new DomainFailure(Outcome::Denied, 'invalid_trust_tier');
        }

        ValueGuard::objects($denySelectors, LocalId::class, 256);
        $denyValues = array_map(static fn(LocalId $id): string => $id->value, $denySelectors);
        if (count(array_unique($denyValues)) !== count($denyValues)) {
            throw new \InvalidArgumentException('Duplicate denySelectors');
        }

        $this->digest = new Fingerprint(HashDomain::LayerNode->digest($this->toWireWithoutDigest()));
    }

    public static function fromWire(JsonObject $wire): self
    {
        $deps = array_map(static fn(string $id): LayerId => new LayerId($id), $wire->stringList('dependsOnLayerIds'));
        $denies = array_map(static fn(string $id): LocalId => new LocalId($id), $wire->stringList('denySelectors'));
        $budget = LayerBudgetPolicy::fromWire($wire->object('budget'));

        $node = new self(
            new LayerId($wire->string('layerId')),
            $deps,
            TrustTier::from($wire->string('trustTier')),
            DeliveryMode::from($wire->string('deliveryMode')),
            MergeStrategy::from($wire->string('mergeStrategy')),
            DisclosureMode::from($wire->string('disclosureMode')),
            $wire->stringList('lockedKeys'),
            $wire->object('ruleValues'),
            $denies,
            $budget,
            LayerBacking::fromWire($wire->object('backing')),
        );
        if ($wire->has('nodeDigest') && !hash_equals($node->digest->value, $wire->string('nodeDigest'))) {
            throw new \KnowKit\Domain\DomainFailure(\KnowKit\Domain\Outcome::Incompatible, 'digest_mismatch');
        }

        return $node;
    }

    public function toWireWithoutDigest(): JsonObject
    {
        return new JsonObject([
            'layerId' => $this->layerId->value,
            'dependsOnLayerIds' => array_map(
                static fn(LayerId $id): string => $id->value,
                $this->dependsOnLayerIds,
            ),
            'trustTier' => $this->trustTier->value,
            'deliveryMode' => $this->deliveryMode->value,
            'mergeStrategy' => $this->mergeStrategy->value,
            'disclosureMode' => $this->disclosureMode->value,
            'lockedKeys' => $this->lockedKeys,
            'ruleValues' => $this->ruleValues,
            'denySelectors' => array_map(
                static fn(LocalId $id): string => $id->value,
                $this->denySelectors,
            ),
            'budget' => $this->budget->toWire(),
            'backing' => $this->backing->toWire(),
        ]);
    }

    public function nodeDigest(): Fingerprint
    {
        return $this->digest;
    }

    public function toWire(): JsonObject
    {
        return $this->toWireWithoutDigest()->with('nodeDigest', $this->digest->value);
    }
}

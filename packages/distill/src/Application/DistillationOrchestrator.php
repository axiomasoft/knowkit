<?php

declare(strict_types=1);

namespace KnowKit\Distill\Application;

use KnowKit\Application\Access\{AccessContext, PolicyChecks};
use KnowKit\Application\Validation\IndexedIrDocument;
use KnowKit\Distill\Domain\{DistillOutput, DistillRequest};
use KnowKit\Distill\Port\DistillModelTransport;
use KnowKit\Domain\Contract\{ContractValidator, HashDomain, JsonObject};
use KnowKit\Domain\{
    DomainFailure,
    IrDocument,
    JobCheckpointManifest,
    JobResult,
    Lease,
    Outcome,
    ResourceId,
    ResourceRef,
    Scope,
    Sha256,
    TextLocator,
};
use KnowKit\Port\JobQueue;

/** Coordinates gated transport calls, IR block extraction, and fenced JobCheckpointManifest commits. */
final readonly class DistillationOrchestrator
{
    public function __construct(
        private JobQueue $jobs,
    ) {
    }

    /**
     * @param \Closure(Scope, \KnowKit\Domain\EgressRequest): JsonObject $currentBinding
     * @param list<ResourceRef> $collections
     */
    public static function transmitGated(
        PolicyChecks $policy,
        ContractValidator $validator,
        DistillModelTransport $transport,
        AccessContext $context,
        DistillRequest $request,
        \Closure $currentBinding,
        array $collections = [],
    ): DistillOutput {
        return (new GatedDistillGateway($policy, $validator, $transport))
            ->transmit($context, $request, $currentBinding, $collections);
    }

    /**
     * @param callable(): array{inputDigest: Sha256, outputDigest: Sha256, resourceId: ResourceId, byteLength: int, uncertainExternalEffect?: bool} $work
     */
    public function executeFenced(
        Lease $lease,
        string $stage,
        Sha256 $processingDigest,
        callable $work,
    ): JobCheckpointManifest {
        if (!$this->jobs->heartbeat($lease)) {
            throw new DomainFailure(Outcome::Denied, 'stale_lease');
        }

        $outcome = $work();
        $byteLength = $outcome['byteLength'];
        if ($byteLength < 0 || $byteLength > 268435456) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_checkpoint');
        }

        $resources = [
            new JsonObject([
                'resourceId' => $outcome['resourceId']->value,
                'digest' => $outcome['outputDigest']->value,
                'byteLength' => (string) $byteLength,
            ]),
        ];

        $manifest = new JobCheckpointManifest(new JsonObject([
            'schemaVersion' => 'job-checkpoint-1.0',
            'tenantId' => $lease->scope->tenantId->value,
            'kbId' => $lease->scope->kbId->value,
            'sourceId' => $lease->sourceRef->sourceId->value,
            'sourceVersionId' => $lease->sourceRef->sourceVersionId->value,
            'jobId' => $lease->jobId->value,
            'sourceEpoch' => $lease->sourceEpoch->value,
            'processingDigest' => $processingDigest->value,
            'stage' => $stage,
            'inputDigest' => $outcome['inputDigest']->value,
            'outputDigest' => HashDomain::ResourceInventory->digest($resources),
            'uncertainExternalEffect' => $outcome['uncertainExternalEffect'] ?? false,
            'resources' => $resources,
        ]));

        if (!$this->jobs->checkpoint($lease, $manifest->checkpoint())) {
            throw new DomainFailure(Outcome::Denied, 'stale_lease');
        }
        if (!$this->jobs->complete($lease, new JobResult(Outcome::Success, $outcome['outputDigest']))) {
            throw new DomainFailure(Outcome::Denied, 'stale_lease');
        }

        return $manifest;
    }

    /**
     * @return array{blocks: list<array{blockId: string, kind: string, text: string, locators: list<TextLocator>}>, corpusText: string}
     */
    public static function extractIrBlocks(IrDocument $ir): array
    {
        $index = IndexedIrDocument::fromDocument($ir);
        $blocks = [];
        foreach ($index->orderedBlocks() as $block) {
            $locators = [];
            foreach ($block->get('spans') as $span) {
                if ($span instanceof JsonObject) {
                    $locators[] = TextLocator::fromWire($span);
                }
            }
            $blocks[] = [
                'blockId' => (string) $block->get('blockId'),
                'kind' => (string) $block->get('kind'),
                'text' => $index->sliceBlockText($block, ''),
                'locators' => $locators,
            ];
        }

        return [
            'blocks' => $blocks,
            'corpusText' => $index->corpusText(),
        ];
    }
}

<?php

declare(strict_types=1);

namespace KnowKit\Distill\Application;

use KnowKit\Application\Access\{AccessContext, PolicyChecks};
use KnowKit\Application\Artifacts\DeterministicOutlineBuilder;
use KnowKit\Distill\Domain\{DistillJobKinds, DistillProfile, DistillRequest};
use KnowKit\Distill\Port\DistillModelTransport;
use KnowKit\Domain\Artifacts\{NavigationTreeArtifact, NavigationTreeNode};
use KnowKit\Domain\Contract\{ContractValidator, Jcs, JsonObject};
use KnowKit\Domain\{DocumentRevisionRef, DomainFailure, IrDocument, Outcome, ResourceRef, Scope};

/** Enriches R0 navigation outline nodes with 20-35 token semantic signatures under EgressPolicy. */
final readonly class R0OutlineDistiller
{
    public const SMALL_DOCUMENT_FLOOR_BYTES = AtomMaskingCodec::SMALL_DOCUMENT_FLOOR_BYTES;

    private GatedDistillGateway $gateway;

    public function __construct(
        PolicyChecks $policy,
        ContractValidator $validator,
        DistillModelTransport $transport,
        private DeterministicOutlineBuilder $outlineBuilder = new DeterministicOutlineBuilder(),
        private int $smallDocumentFloorBytes = self::SMALL_DOCUMENT_FLOOR_BYTES,
    ) {
        if ($smallDocumentFloorBytes < 0 || $smallDocumentFloorBytes > AtomMaskingCodec::MAX_SMALL_DOCUMENT_FLOOR_BYTES) {
            throw new \InvalidArgumentException('smallDocumentFloorBytes must be 0..' . AtomMaskingCodec::MAX_SMALL_DOCUMENT_FLOOR_BYTES);
        }
        $this->gateway = new GatedDistillGateway($policy, $validator, $transport);
    }

    /** Cut on a UTF-8 boundary. A byte substr can make NavigationTreeNode reject a Cyrillic title. */
    public static function boundedTitle(string $title): string
    {
        if (preg_match('//u', $title) !== 1) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_r0_outline_output');
        }
        $cut = mb_strcut($title, 0, NavigationTreeNode::MAX_TITLE_BYTES, 'UTF-8');
        if (trim($cut) === '') {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_r0_outline_output');
        }

        return $cut;
    }

    /**
     * @param \Closure(Scope, \KnowKit\Domain\EgressRequest): JsonObject $currentBinding
     * @param list<ResourceRef> $collections
     */
    public function distill(
        AccessContext $context,
        IrDocument $ir,
        DocumentRevisionRef $revisionRef,
        DistillProfile $profile,
        \Closure $currentBinding,
        array $collections = [],
    ): NavigationTreeArtifact {
        $base = $this->outlineBuilder->build($ir, $revisionRef);

        $promptPayload = new JsonObject([
            'job' => DistillJobKinds::DISTILL_R0_OUTLINE,
            'targetTokensPerNode' => '20-35',
            'nodes' => array_map(
                static fn (NavigationTreeNode $node): JsonObject => $node->toWire(),
                $base->nodes,
            ),
        ]);
        $request = new DistillRequest(
            DistillJobKinds::r0Outline(),
            $profile,
            $revisionRef,
            Jcs::canonicalize($promptPayload),
        );

        $decoded = $this->gateway->transmitJsonObject(
            $context,
            $request,
            $currentBinding,
            'invalid_r0_outline_output',
            $collections,
        );
        if (!is_array($decoded->get('nodes'))) {
            throw new DomainFailure(Outcome::Incompatible, 'invalid_r0_outline_output');
        }

        /** @var array<string, array{title: string, terms: list<string>}> $updates */
        $updates = [];
        $decodedOutputBytes = 0;
        foreach ($decoded->get('nodes') as $item) {
            if (!$item instanceof JsonObject) {
                throw new DomainFailure(Outcome::Incompatible, 'invalid_r0_outline_output');
            }
            $nodeId = $item->get('nodeId');
            $title = $item->get('title');
            $terms = $item->get('terms');
            if (!is_string($nodeId) || !is_string($title) || !is_array($terms)) {
                throw new DomainFailure(Outcome::Incompatible, 'invalid_r0_outline_output');
            }
            $decodedOutputBytes += strlen($title);
            $cleanTerms = [];
            foreach ($terms as $term) {
                if (!is_string($term) || trim($term) === '') {
                    throw new DomainFailure(Outcome::Incompatible, 'invalid_r0_outline_output');
                }
                $decodedOutputBytes += strlen($term);
                if (!in_array($term, $cleanTerms, true)) {
                    $cleanTerms[] = $term;
                }
            }
            $updates[$nodeId] = [
                'title' => self::boundedTitle($title),
                'terms' => array_slice($cleanTerms, 0, NavigationTreeNode::MAX_TERMS),
            ];
        }

        $enrichedNodes = [];
        $enrichedOutputBytes = 0;
        foreach ($base->nodes as $node) {
            $update = $updates[$node->nodeId->value] ?? null;
            $title = $update !== null ? $update['title'] : $node->title;
            $terms = $update !== null ? $update['terms'] : $node->terms;
            $enrichedOutputBytes += strlen($title);
            foreach ($terms as $term) {
                $enrichedOutputBytes += strlen($term);
            }
            $enrichedNodes[] = new NavigationTreeNode(
                nodeId: $node->nodeId,
                parentId: $node->parentId,
                title: $title,
                depth: $node->depth,
                unitRange: $node->unitRange,
                formulaCount: $node->formulaCount,
                codeCount: $node->codeCount,
                tableCount: $node->tableCount,
                terms: $terms,
            );
        }

        AtomMaskingCodec::assertWithinRatioCeiling(
            max($decodedOutputBytes, $enrichedOutputBytes),
            $base->sourceByteLength,
            $profile->r0MaxRatioBps,
            $this->smallDocumentFloorBytes,
        );

        return new NavigationTreeArtifact(
            documentRevisionRef: $base->documentRevisionRef,
            nodes: $enrichedNodes,
            sourceByteLength: $base->sourceByteLength,
        );
    }
}

<?php

declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

use KnowKit\Contracts\EvidenceAclChecker;
use KnowKit\Domain\ChunkId;
use KnowKit\Domain\DocumentRevisionId;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\ResourceId;
use KnowKit\Domain\ResourceRef;
use KnowKit\Domain\Scope;
use KnowKit\Domain\SourceId;
use KnowKit\Domain\SourceVersionId;
use KnowKit\Port\AccessPolicy;

/**
 * Shared fail-closed batch authorizer for underlying documents backing disclosed evidence and citations.
 */
final class EvidenceDocumentAuthorizer
{
    /**
     * Extract underlying document/source ResourceRefs from a fragment or citation payload.
     *
     * @param array<array-key, mixed> $payload
     * @return list<ResourceRef>
     */
    public static function extractDocumentRefs(Scope $scope, array $payload): array
    {
        $refs = [];
        self::collectRefs($scope, $payload, $refs, 0);

        return array_values($refs);
    }

    /**
     * Evaluate current AccessPolicy + EvidenceAclChecker batch decisions for all unique document refs.
     *
     * @param non-empty-list<ResourceRef> $resources
     * @return array<string, bool> Map keyed by ResourceRef::key() => permitted
     */
    public static function decideBatch(
        Scope $scope,
        array $resources,
        Operation $operation,
        ResolutionTier $tier,
        AccessPolicy $accessPolicy,
        EvidenceAclChecker $aclChecker,
    ): array {
        /** @var array<string, ResourceRef> $unique */
        $unique = [];
        foreach ($resources as $resource) {
            $scope->assertTenant($resource->tenantId);
            $unique[$resource->key()] = $resource;
        }
        $uniqueList = array_values($unique);
        $batch = $aclChecker->decideBatch($scope, $uniqueList, $operation, $tier);

        $decisions = [];
        foreach ($unique as $key => $resource) {
            if (($batch[$key] ?? false) !== true) {
                $decisions[$key] = false;
                continue;
            }
            try {
                $receipt = $accessPolicy->decide($scope, $resource, $operation);
                $receipt->requireAuthorized($scope, $operation, $resource);
                $receipt->requireTier($tier);
                $decisions[$key] = true;
            } catch (DomainFailure $failure) {
                if ($failure->outcome === Outcome::Unavailable) {
                    throw $failure;
                }
                $decisions[$key] = false;
            }
        }

        return $decisions;
    }

    /**
     * Require that every underlying document in $resources is currently authorized.
     *
     * @param non-empty-list<ResourceRef> $resources
     */
    public static function assertAllPermitted(
        Scope $scope,
        array $resources,
        Operation $operation,
        ResolutionTier $tier,
        AccessPolicy $accessPolicy,
        EvidenceAclChecker $aclChecker,
    ): void {
        $decisions = self::decideBatch($scope, $resources, $operation, $tier, $accessPolicy, $aclChecker);
        foreach ($resources as $resource) {
            if (($decisions[$resource->key()] ?? false) !== true) {
                throw new DomainFailure(Outcome::Denied, 'document_acl_denied');
            }
        }
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, ResourceRef> $out
     */
    private static function collectRefs(Scope $scope, array $node, array &$out, int $depth): void
    {
        if ($depth > 16) {
            throw new DomainFailure(Outcome::Denied, 'document_acl_denied');
        }

        if (isset($node['tenantId']) && is_string($node['tenantId']) && $node['tenantId'] !== $scope->tenantId->value) {
            throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
        }

        if (isset($node['resourceRef']) && is_array($node['resourceRef'])) {
            $rawRef = $node['resourceRef'];
            if (isset($rawRef['tenantId']) && is_string($rawRef['tenantId']) && $rawRef['tenantId'] !== $scope->tenantId->value) {
                throw new DomainFailure(Outcome::Denied, 'scope_mismatch');
            }
            if (is_string($rawRef['kind'] ?? null) && is_string($rawRef['id'] ?? null)) {
                $ref = self::makeRef($scope, $rawRef['kind'], $rawRef['id']);
                if ($ref !== null) {
                    $out[$ref->key()] = $ref;
                }
            }
        }

        $fieldMap = [
            'sourceId' => 'source',
            'sourceVersionId' => 'source_version',
            'documentRevisionId' => 'document_revision',
            'revisionId' => 'document_revision',
            'documentId' => 'resource',
            'chunkId' => 'chunk',
        ];
        foreach ($fieldMap as $field => $kind) {
            if (isset($node[$field]) && is_string($node[$field])) {
                $ref = self::makeRef($scope, $kind, $node[$field]);
                if ($ref !== null) {
                    $out[$ref->key()] = $ref;
                }
            }
        }

        foreach ($node as $key => $value) {
            if ($key === 'resourceRef' || !is_array($value)) {
                continue;
            }
            self::collectRefs($scope, $value, $out, $depth + 1);
        }
    }

    private static function makeRef(Scope $scope, string $kind, string $id): ?ResourceRef
    {
        try {
            $ulid = match ($kind) {
                'source' => new SourceId($id),
                'source_version' => new SourceVersionId($id),
                'document_revision' => new DocumentRevisionId($id),
                'resource' => new ResourceId($id),
                'chunk' => new ChunkId($id),
                default => null,
            };
            if ($ulid === null) {
                return null;
            }
            return new ResourceRef($scope->tenantId, $kind, $ulid);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}

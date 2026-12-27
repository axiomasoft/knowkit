<?php
declare(strict_types=1);

namespace KnowKit\Domain\Contract;

use KnowKit\Domain\Contract\Rules\{DocumentIrRules, EvidenceSetRules};

/**
 * Cross-field rules that JSON Schema cannot express (wire-contract.md#semantic-rules).
 * Run only after a document is schema-valid; every rule reports code + exact instance path.
 */
final class SemanticRules
{
    /** @return list<array{code: string, path: string}> */
    public static function check(string $schemaId, JsonObject $doc): array
    {
        $name = explode(':', $schemaId)[3] ?? '';

        return match ($name) {
            'document-ir' => DocumentIrRules::check($doc),
            'evidence-set' => EvidenceSetRules::check($doc),
            'decision-receipt' => self::digestMismatch($doc, 'receiptDigest', HashDomain::DecisionReceipt),
            'worker-result' => self::digestMismatch($doc, 'resultDigest', HashDomain::WorkerResult),
            'domain-event' => self::domainEvent($doc),
            'job-envelope' => $doc->get('profileFingerprint') !== $doc->get('parserSignature')->get('profileDigest')
                ? [self::error('binding_mismatch', '/profileFingerprint')]
                : [],
            'index-manifest' => self::indexManifest($doc),
            'deletion-task' => self::deletionTask($doc),
            'selection' => self::selection($doc),
            'usage' => self::usage($doc),
            default => [],
        };
    }

    /**
     * Aggregate status of a frozen deletion inventory: all completed -> done; some completed ->
     * partial; all unsupported -> unsupported; any unknown/unsupported without progress -> unknown;
     * otherwise pending (pending/in_flight).
     *
     * @param list<string> $states
     */
    public static function deletionStatus(array $states): string
    {
        $completed = array_filter($states, static fn(string $state): bool => in_array($state, ['deleted', 'absent'], true));
        if (count($completed) === count($states)) {
            return 'done';
        }
        if ($completed !== []) {
            return 'partial';
        }
        $unsupported = array_filter($states, static fn(string $state): bool => $state === 'unsupported');
        if (count($unsupported) === count($states)) {
            return 'unsupported';
        }
        foreach ($states as $state) {
            if ($state === 'unknown' || $state === 'unsupported') {
                return 'unknown';
            }
        }
        return 'pending';
    }

    /** @return array{code: string, path: string} */
    private static function error(string $code, string $path): array
    {
        return ['code' => $code, 'path' => $path];
    }

    /** @return list<array{code: string, path: string}> */
    private static function digestMismatch(JsonObject $doc, string $field, HashDomain $domain): array
    {
        return $domain->digest($doc->without($field)) !== $doc->get($field)
            ? [self::error('digest_mismatch', '/' . $field)]
            : [];
    }

    /** @return list<array{code: string, path: string}> */
    private static function domainEvent(JsonObject $doc): array
    {
        $errors = [];
        $payload = $doc->get('payload');
        if (HashDomain::DomainEventPayload->digest($payload) !== $doc->get('payloadDigest')) {
            $errors[] = self::error('digest_mismatch', '/payloadDigest');
        }
        if ($doc->get('type') === 'usage.prepared_disclosure' && $payload->get('kind') === 'navigation'
            && $payload->get('revisionRef')->get('tenantId') !== $doc->get('tenantId')) {
            $errors[] = self::error('binding_mismatch', '/payload/revisionRef/tenantId');
        }
        return $errors;
    }

    /** @return list<array{code: string, path: string}> */
    private static function indexManifest(JsonObject $doc): array
    {
        $errors = [];
        $counts = $doc->get('counts');
        if ($counts->get('members') !== count($doc->get('members'))) {
            $errors[] = self::error('count_mismatch', '/counts/members');
        }
        if ($counts->get('resources') !== count($doc->get('resources'))) {
            $errors[] = self::error('count_mismatch', '/counts/resources');
        }
        $chunks = 0;
        foreach ($doc->get('members') as $member) {
            $chunks += $member->get('chunkCount');
        }
        if ($counts->get('chunks') !== $chunks) {
            $errors[] = self::error('count_mismatch', '/counts/chunks');
        }
        return $errors;
    }

    /** @return list<array{code: string, path: string}> */
    private static function deletionTask(JsonObject $doc): array
    {
        $states = array_values(array_map(static fn(JsonObject $resource): string => $resource->get('state'), $doc->get('requiredResources')));
        return self::deletionStatus($states) !== $doc->get('status')
            ? [self::error('status_mismatch', '/status')]
            : [];
    }

    /** @return list<array{code: string, path: string}> */
    private static function selection(JsonObject $doc): array
    {
        $errors = [];
        foreach ($doc->get('candidateRefs') as $index => $ref) {
            if ($ref->get('tenantId') !== $doc->get('tenantId')) {
                $errors[] = self::error('binding_mismatch', '/candidateRefs/' . $index . '/tenantId');
            }
        }
        return $errors;
    }

    /** @return list<array{code: string, path: string}> */
    private static function usage(JsonObject $doc): array
    {
        $errors = [];
        foreach ($doc->get('fragmentRefs') as $index => $ref) {
            if ($ref->get('chunkRef')->get('tenantId') !== $doc->get('tenantId')) {
                $errors[] = self::error('binding_mismatch', '/fragmentRefs/' . $index . '/chunkRef/tenantId');
            }
        }
        return $errors;
    }
}

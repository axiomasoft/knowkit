<?php

declare(strict_types=1);

namespace KnowKit\Tests\Training;

require_once __DIR__ . '/TrainingTestSupport.php';

use KnowKit\ContextCompilers\Domain\CitationAliasMap;
use KnowKit\Domain\{
    Decision,
    DomainFailure,
    EventId,
    NodeRefs,
    Outcome,
    ResourceRef,
    TenantId,
    Tombstone,
    Decimal,
};
use KnowKit\Domain\Layers\DisclosureMode;
use KnowKit\TrainingExport\Adapter\StrictRegexPiiRedactor;
use KnowKit\TrainingExport\Application\ExportAdmissionGate;
use KnowKit\TrainingExport\Domain\TrainingRightsDecision;
use KnowKit\TrainingExport\Port\DenyAllTrainingRightsPolicy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('training:export')]
final class RightsGateTest extends TestCase
{
    public function testDenyAllTrainingRightsPolicyIsFailClosedByDefault(): void
    {
        $trace = TrainingTestSupport::makeTrace();
        $policy = new DenyAllTrainingRightsPolicy();

        $decision = $policy->decide($trace->scope, $trace->sourceRefs[0]);
        self::assertFalse($decision->isAllowed());
        self::assertSame('training_rights_denied', $decision->reason);

        $gate = new ExportAdmissionGate(
            TrainingTestSupport::allowAccessPolicy($trace->scope),
            $policy,
            TrainingTestSupport::allowDependencyStore(),
            new StrictRegexPiiRedactor(),
            TrainingTestSupport::clock(),
        );

        $this->expectException(DomainFailure::class);
        $this->expectExceptionMessage('training_rights_denied');
        $gate->admit($trace);
    }

    public function testAccessPolicyAndPerSourceRightsCheckedBeforeExport(): void
    {
        $source1 = TrainingTestSupport::makeSourceRef('01JSR000000000000000000001', '01JSV000000000000000000001');
        $source2 = TrainingTestSupport::makeSourceRef('01JSR000000000000000000002', '01JSV000000000000000000002');
        $trace = TrainingTestSupport::makeTrace(sourceRefs: [$source1, $source2]);

        $rightsPolicy = TrainingTestSupport::callbackRightsPolicy(
            static fn ($scope, $source): TrainingRightsDecision => $source->sourceId->equals($source1->sourceId)
                ? TrainingRightsDecision::allowed()
                : TrainingRightsDecision::denied('training_rights_denied'),
        );

        $gate = new ExportAdmissionGate(
            TrainingTestSupport::allowAccessPolicy($trace->scope),
            $rightsPolicy,
            TrainingTestSupport::allowDependencyStore(),
            new StrictRegexPiiRedactor(),
            TrainingTestSupport::clock(),
        );

        try {
            $gate->admit($trace);
            self::fail('Expected DomainFailure when second source is denied');
        } catch (DomainFailure $failure) {
            self::assertSame(Outcome::Denied, $failure->outcome);
            self::assertSame('training_rights_denied', $failure->errorCode);
        }

        $deniedAccessGate = new ExportAdmissionGate(
            TrainingTestSupport::denyAccessPolicy($trace->scope),
            TrainingTestSupport::allowRightsPolicy(),
            TrainingTestSupport::allowDependencyStore(),
            new StrictRegexPiiRedactor(),
            TrainingTestSupport::clock(),
        );

        $this->expectException(DomainFailure::class);
        $this->expectExceptionMessage('policy_denied');
        $deniedAccessGate->admit($trace);
    }

    public function testDerivedOnlyRejectsVerbatimEvidenceLeak(): void
    {
        $verbatimTrace = TrainingTestSupport::makeTrace(
            disclosureMode: DisclosureMode::DerivedOnly,
            provenanceKind: 'verbatim',
        );

        $gate = new ExportAdmissionGate(
            TrainingTestSupport::allowAccessPolicy($verbatimTrace->scope),
            TrainingTestSupport::allowRightsPolicy(),
            TrainingTestSupport::allowDependencyStore(),
            new StrictRegexPiiRedactor(),
            TrainingTestSupport::clock(),
        );

        try {
            $gate->admit($verbatimTrace);
            self::fail('Expected verbatim_disclosure_forbidden');
        } catch (DomainFailure $failure) {
            self::assertSame(Outcome::Denied, $failure->outcome);
            self::assertSame('verbatim_disclosure_forbidden', $failure->errorCode);
        }

        $derivedTrace = TrainingTestSupport::makeTrace(
            disclosureMode: DisclosureMode::DerivedOnly,
            provenanceKind: 'summary',
        );
        $admitted = $gate->admit($derivedTrace);
        self::assertSame($derivedTrace->traceId->value, $admitted->traceId->value);
    }

    public function testDependencyStoreRevocationAndTombstoneExcludeTrace(): void
    {
        $trace = TrainingTestSupport::makeTrace();
        $blockedRef = new ResourceRef($trace->scope->tenantId, 'source_version', $trace->sourceRefs[0]->sourceVersionId);

        $revokedGate = new ExportAdmissionGate(
            TrainingTestSupport::allowAccessPolicy($trace->scope),
            TrainingTestSupport::allowRightsPolicy(),
            TrainingTestSupport::denyDependencyStore(Decision::Deny, new NodeRefs($trace->scope->tenantId, [$blockedRef])),
            new StrictRegexPiiRedactor(),
            TrainingTestSupport::clock(),
        );

        try {
            $revokedGate->admit($trace);
            self::fail('Expected ancestor_revoked from DependencyStore');
        } catch (DomainFailure $failure) {
            self::assertSame('ancestor_revoked', $failure->errorCode);
        }

        $tombstone = new Tombstone(
            $trace->scope->tenantId,
            $trace->sourceRefs[0]->sourceId,
            'consent_revoked',
            new EventId('01JEV000000000000000000001'),
            new Decimal('42'),
        );
        $tombstonedTrace = TrainingTestSupport::makeTrace(tombstones: [$tombstone]);

        $allowGate = new ExportAdmissionGate(
            TrainingTestSupport::allowAccessPolicy($tombstonedTrace->scope),
            TrainingTestSupport::allowRightsPolicy(),
            TrainingTestSupport::allowDependencyStore(),
            new StrictRegexPiiRedactor(),
            TrainingTestSupport::clock(),
        );

        $this->expectException(DomainFailure::class);
        $this->expectExceptionMessage('ancestor_revoked');
        $allowGate->admit($tombstonedTrace);
    }

    public function testStaleOrExpiredAccessReceiptFailsClosed(): void
    {
        $trace = TrainingTestSupport::makeTrace();
        foreach (['2026-11-27T12:00:10Z', '2026-11-27T12:06:00Z'] as $nowIso) {
            $gate = new ExportAdmissionGate(
                TrainingTestSupport::allowAccessPolicy($trace->scope),
                TrainingTestSupport::allowRightsPolicy(),
                TrainingTestSupport::allowDependencyStore(),
                new StrictRegexPiiRedactor(),
                TrainingTestSupport::clock($nowIso),
            );
            try {
                $gate->admit($trace);
                self::fail('Expected POLICY_CHANGED for clock ' . $nowIso);
            } catch (DomainFailure $failure) {
                self::assertSame(Outcome::Denied, $failure->outcome);
                self::assertSame('POLICY_CHANGED', $failure->errorCode);
            }
        }
    }

    public function testRejectsForeignEvidenceUncoveredSourceRefsAndUnadmittedAliasMap(): void
    {
        $scope = TrainingTestSupport::makeScope();
        $foreignTenant = new TenantId('01JSC420000000000000000999');
        $gate = new ExportAdmissionGate(
            TrainingTestSupport::allowAccessPolicy($scope),
            TrainingTestSupport::allowRightsPolicy(),
            TrainingTestSupport::allowDependencyStore(),
            new StrictRegexPiiRedactor(),
            TrainingTestSupport::clock(),
        );

        // 1) Foreign tenant EvidenceSet.
        $foreignEvidence = TrainingTestSupport::makeEvidenceSet($foreignTenant);
        $foreignTrace = TrainingTestSupport::makeTrace(evidenceSet: $foreignEvidence);

        // 2) Evidence fragment whose source is NOT covered by sourceRefs.
        $uncoveredEvidence = TrainingTestSupport::makeEvidenceSet(
            $scope->tenantId,
            sourceId: '01JSR000000000000000000099',
            sourceVersionId: '01JSV000000000000000000099',
        );
        $uncoveredTrace = TrainingTestSupport::makeTrace(evidenceSet: $uncoveredEvidence);

        // 3) Evidence fragment whose sourceDigest mismatches sourceRefs.
        $mismatchDigestEvidence = TrainingTestSupport::makeEvidenceSet(
            $scope->tenantId,
            sourceDigest: str_repeat('f', 64),
        );
        $mismatchDigestTrace = TrainingTestSupport::makeTrace(evidenceSet: $mismatchDigestEvidence);

        // 4) citationAliasMap containing a foreign tenant's citation.
        $foreignAliasMap = CitationAliasMap::fromEvidenceSet($foreignEvidence, TrainingTestSupport::validator());
        $foreignAliasTrace = TrainingTestSupport::makeTrace(citationAliasMap: $foreignAliasMap);

        // 5) citationAliasMap containing a same-tenant citation NOT present in evidenceSet.
        $otherCitationEvidence = TrainingTestSupport::makeEvidenceSet(
            $scope->tenantId,
            citationId: '01JCT000000000000000000099',
        );
        $unadmittedAliasMap = CitationAliasMap::fromEvidenceSet($otherCitationEvidence, TrainingTestSupport::validator());
        $unadmittedAliasTrace = TrainingTestSupport::makeTrace(citationAliasMap: $unadmittedAliasMap);

        foreach ([
            'foreign_evidence' => $foreignTrace,
            'uncovered_source' => $uncoveredTrace,
            'digest_mismatch' => $mismatchDigestTrace,
            'foreign_alias' => $foreignAliasTrace,
            'unadmitted_alias' => $unadmittedAliasTrace,
        ] as $label => $badTrace) {
            try {
                $gate->admit($badTrace);
                self::fail('Expected scope_mismatch for ' . $label);
            } catch (DomainFailure $failure) {
                self::assertSame(Outcome::Denied, $failure->outcome, $label);
                self::assertSame('scope_mismatch', $failure->errorCode, $label);
            }
        }
    }

    public function testMessageRoleAllowlistAllowsKnownRolesAndRejectsArbitraryRoles(): void
    {
        $scope = TrainingTestSupport::makeScope();
        $gate = new ExportAdmissionGate(
            TrainingTestSupport::allowAccessPolicy($scope),
            TrainingTestSupport::allowRightsPolicy(),
            TrainingTestSupport::allowDependencyStore(),
            new StrictRegexPiiRedactor(),
            TrainingTestSupport::clock(),
        );

        $allowedTrace = TrainingTestSupport::makeTrace(
            messages: [
                ['role' => 'system', 'content' => 'Rules'],
                ['role' => 'user', 'content' => 'Question'],
                ['role' => 'tool', 'content' => 'Tool output'],
                ['role' => 'assistant', 'content' => 'Answer [#1]'],
            ],
        );
        self::assertCount(4, $gate->admit($allowedTrace)->messages);

        foreach ([
            TrainingTestSupport::makeTrace(messages: [['role' => 'developer', 'content' => 'x']]),
            TrainingTestSupport::makeTrace(teacherMessages: [['role' => 'function', 'content' => 'x']]),
            TrainingTestSupport::makeTrace(studentMessages: [['role' => 'admin', 'content' => 'x']]),
        ] as $badTrace) {
            try {
                $gate->admit($badTrace);
                self::fail('Expected invalid_message_role');
            } catch (DomainFailure $failure) {
                self::assertSame(Outcome::Denied, $failure->outcome);
                self::assertSame('invalid_message_role', $failure->errorCode);
            }
        }
    }
}

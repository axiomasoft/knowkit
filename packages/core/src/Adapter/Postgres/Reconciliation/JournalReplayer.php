<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Reconciliation;

use KnowKit\Adapter\Postgres\Catalog\{Connection, PdoCatalogTransaction};
use KnowKit\Domain as D;
use KnowKit\Domain\Contract\JsonObject;

/** Replays authoritative lifecycle journal rows during tenant recovery reconciliation. */
final readonly class JournalReplayer
{
    public function __construct(
        private Connection $db,
        private PdoCatalogTransaction $tx,
        private D\TenantId $tenant,
    ) {}

    /** @param list<JsonObject> $rows */
    public function replayBatch(array $rows): void
    {
        $sources = [];
        foreach ($rows as $row) {
            $id = new D\SourceId($row->get('sourceId'));
            if ($this->db->row('SELECT id FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?', [$this->tenant->value, $id->value]) !== null) {
                $sources[$id->value] = $id;
            }
        }
        ksort($sources, SORT_STRING);
        $this->tx->lockSources(array_values($sources), D\LockMode::Update);
        foreach ($rows as $row) {
            $this->replayRow($row);
        }
    }

    public function replayRow(JsonObject $row): void
    {
        if ($row->get('tenantId') !== $this->tenant->value) {
            self::fail('scope_mismatch', D\Outcome::Denied);
        }
        $id = new D\SourceId($row->get('sourceId'));
        $epoch = new D\Decimal($row->get('lifecycleEpoch'));
        $policy = new D\Decimal($row->get('sourcePolicyEpoch'));
        $state = D\SourceLifecycleState::from($row->get('lifecycleState'));
        $hold = $row->get('retentionHold');
        if (!is_bool($hold)) {
            self::fail('recovery_journal_invalid', D\Outcome::Incompatible);
        }
        $old = $this->db->row('SELECT * FROM ' . $this->db->table('sources') . ' WHERE tenant_id=? AND id=?', [$this->tenant->value, $id->value]);
        $floor = $this->db->row('SELECT * FROM ' . $this->db->table('recovery_watermarks') . ' WHERE tenant_id=? AND source_id=?', [$this->tenant->value, $id->value]);
        $this->assertNoLifecycleRegression($old, $floor, $epoch, $policy, $state, $hold);
        $this->reconcileTombstone($id, $epoch, $state, $row->get('tombstone'));
        $this->db->execute(
            'INSERT INTO ' . $this->db->table('recovery_watermarks')
            . ' VALUES (?,?,?,?,?,?) ON CONFLICT (tenant_id,source_id) DO UPDATE SET lifecycle_epoch=EXCLUDED.lifecycle_epoch,source_policy_epoch=EXCLUDED.source_policy_epoch,lifecycle_state=EXCLUDED.lifecycle_state,retention_hold=EXCLUDED.retention_hold',
            [$this->tenant->value, $id->value, $epoch->value, $policy->value, $state->value, $hold],
        );
        if ($old !== null) {
            $this->db->execute(
                'UPDATE ' . $this->db->table('sources') . ' SET lifecycle_epoch=?,source_policy_epoch=?,lifecycle_state=?,retention_hold=?,revision=revision+1 WHERE tenant_id=? AND id=?',
                [$epoch->value, $policy->value, $state->value, $hold, $this->tenant->value, $id->value],
            );
        }
        $this->reconcileVersionMarks($id, $row->get('versions'));
    }

    /**
     * @param array<string, mixed>|null $old
     * @param array<string, mixed>|null $floor
     */
    private function assertNoLifecycleRegression(
        ?array $old,
        ?array $floor,
        D\Decimal $epoch,
        D\Decimal $policy,
        D\SourceLifecycleState $state,
        bool $hold,
    ): void {
        foreach ([$old, $floor] as $existing) {
            if ($existing === null) {
                continue;
            }
            $existingLifecycle = new D\Decimal((string) $existing['lifecycle_epoch']);
            $existingPolicy = new D\Decimal((string) $existing['source_policy_epoch']);
            if (
                $existingLifecycle->compare($epoch) > 0
                || $existingPolicy->compare($policy) > 0
                || ($existing['lifecycle_state'] !== 'active' && $state === D\SourceLifecycleState::Active)
                || ((bool) $existing['retention_hold'] && !$hold && $epoch->compare($existingLifecycle) <= 0)
            ) {
                self::fail('recovery_lifecycle_regression');
            }
        }
    }

    private function reconcileTombstone(D\SourceId $id, D\Decimal $epoch, D\SourceLifecycleState $state, mixed $tombstone): void
    {
        if ($tombstone !== null) {
            if (!$tombstone instanceof JsonObject || $state === D\SourceLifecycleState::Active) {
                self::fail('recovery_journal_invalid', D\Outcome::Incompatible);
            }
            $t = new D\Tombstone(
                $this->tenant,
                $id,
                $tombstone->get('reason'),
                new D\EventId($tombstone->get('eventId')),
                new D\Decimal($tombstone->get('lifecycleEpoch')),
            );
            $existing = $this->db->row('SELECT * FROM ' . $this->db->table('tombstones') . ' WHERE tenant_id=? AND source_id=?', [$this->tenant->value, $id->value]);
            if (
                $t->lifecycleEpoch->compare($epoch) > 0
                || ($existing !== null && ($existing['event_id'] !== $t->eventId->value || $existing['reason'] !== $t->reason || (string) $existing['lifecycle_epoch'] !== $t->lifecycleEpoch->value))
            ) {
                self::fail('recovery_tombstone_conflict');
            }
            if ($existing === null) {
                $this->db->execute(
                    'INSERT INTO ' . $this->db->table('tombstones') . " VALUES (?,?,?,?,?,?,'future_versions')",
                    [$this->tenant->value, $t->eventId->value, $id->value, $t->reason, $t->eventId->value, $t->lifecycleEpoch->value],
                );
            }
            return;
        }
        if (
            $state !== D\SourceLifecycleState::Active
            || $this->db->row('SELECT id FROM ' . $this->db->table('tombstones') . ' WHERE tenant_id=? AND source_id=?', [$this->tenant->value, $id->value]) !== null
        ) {
            self::fail('recovery_tombstone_missing');
        }
    }

    private function reconcileVersionMarks(D\SourceId $id, mixed $versions): void
    {
        if (!is_array($versions) || !array_is_list($versions) || count($versions) > 256) {
            self::fail('recovery_version_marks_missing');
        }
        foreach ($versions as $v) {
            if (!$v instanceof JsonObject) {
                self::fail('recovery_version_marks_missing');
            }
            $version = new D\SourceVersionId($v->get('sourceVersionId'));
            $usability = D\Usability::from($v->get('usability'));
            $storedVersion = $this->db->row('SELECT source_id FROM ' . $this->db->table('source_versions') . ' WHERE tenant_id=? AND id=?', [$this->tenant->value, $version->value]);
            if ($storedVersion !== null && $storedVersion['source_id'] !== $id->value) {
                self::fail('recovery_version_source_mismatch');
            }
            if ($usability === D\Usability::Usable) {
                self::fail('recovery_version_regression');
            }
            $event = new D\EventId($v->get('eventId'));
            $replacement = $v->get('correctedByVersionId');
            if ($replacement !== null) {
                new D\SourceVersionId($replacement);
            }
            try {
                new D\SourceVersionState(
                    $this->tenant,
                    $version,
                    $usability,
                    $replacement === null ? null : new D\SourceVersionId($replacement),
                    $event,
                );
            } catch (\InvalidArgumentException) {
                self::fail('recovery_version_mark_invalid', D\Outcome::Incompatible);
            }
            $replacementRow = $replacement === null
                ? null
                : $this->db->row('SELECT source_id FROM ' . $this->db->table('source_versions') . ' WHERE tenant_id=? AND id=?', [$this->tenant->value, $replacement]);
            if ($replacementRow !== null && $replacementRow['source_id'] !== $id->value) {
                self::fail('recovery_version_source_mismatch');
            }
            $eventRow = $this->db->row('SELECT source_id,source_version_id FROM ' . $this->db->table('lifecycle_events') . ' WHERE tenant_id=? AND id=?', [$this->tenant->value, $event->value]);
            if ($eventRow !== null && ($eventRow['source_id'] !== $id->value || ($eventRow['source_version_id'] !== null && $eventRow['source_version_id'] !== $version->value))) {
                self::fail('recovery_version_conflict');
            }
            $mark = $this->db->row('SELECT * FROM ' . $this->db->table('recovery_version_marks') . ' WHERE tenant_id=? AND version_id=?', [$this->tenant->value, $version->value]);
            if (
                $mark !== null
                && ($mark['source_id'] !== $id->value || $mark['usability'] !== $usability->value || $mark['event_id'] !== $event->value || $mark['corrected_by_version_id'] !== $replacement)
            ) {
                self::fail('recovery_version_conflict');
            }
            if ($mark === null) {
                $this->db->execute(
                    'INSERT INTO ' . $this->db->table('recovery_version_marks') . ' VALUES (?,?,?,?,?,?)',
                    [$this->tenant->value, $id->value, $version->value, $usability->value, $event->value, $replacement],
                );
            }
            // Marks retain the exact authoritative identities even when their post-backup FK targets
            // have not been restored. Never synthesize an event or a replacement version to satisfy a FK.
            $this->db->execute(
                'UPDATE ' . $this->db->table('source_version_state') . ' st SET usability=?,event_id=?,corrected_by_version_id=? FROM ' . $this->db->table('source_versions') . ' v WHERE st.tenant_id=v.tenant_id AND st.id=v.id AND v.tenant_id=? AND v.source_id=? AND v.id=?',
                [$usability->value, $eventRow === null ? null : $event->value, $replacementRow === null ? null : $replacement, $this->tenant->value, $id->value, $version->value],
            );
        }
    }

    private static function fail(string $code, D\Outcome $outcome = D\Outcome::Unknown): never
    {
        throw new D\DomainFailure($outcome, $code);
    }
}

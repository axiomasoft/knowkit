-- Additive performance indexes for hot lineage, disclosure, lifecycle, deletion, jobs, and outbox queries.
CREATE INDEX IF NOT EXISTS idx_lifecycle_events_tenant_source
    ON lifecycle_events (tenant_id, source_id);

CREATE INDEX IF NOT EXISTS idx_deletion_tasks_tenant_source_done
    ON deletion_tasks (tenant_id, source_id)
    WHERE status = 'done';

CREATE INDEX IF NOT EXISTS idx_assets_tenant_revision
    ON assets (tenant_id, revision_id);

CREATE INDEX IF NOT EXISTS idx_collection_closure_descendant
    ON collection_closure (tenant_id, kb_id, descendant_id);

CREATE INDEX IF NOT EXISTS idx_usage_refs_tenant_node
    ON usage_refs (tenant_id, node_id);

CREATE INDEX IF NOT EXISTS idx_dependency_nodes_tenant_source
    ON dependency_nodes (tenant_id, source_id, source_version_id);

CREATE INDEX IF NOT EXISTS idx_jobs_tenant_source
    ON jobs (tenant_id, source_id);

CREATE INDEX IF NOT EXISTS idx_jobs_tenant_source_version
    ON jobs (tenant_id, source_version_id);

CREATE INDEX IF NOT EXISTS idx_resource_writers_open_job
    ON resource_writers (tenant_id, job_id)
    WHERE state <> 'closed';

CREATE INDEX IF NOT EXISTS idx_outbox_tenant_type_aggregate
    ON outbox (tenant_id, (event_json->>'type'), (event_json->>'aggregateId'));

<?php
declare(strict_types=1);

namespace KnowKit\Tests\Storage\Catalog;

use KnowKit\Adapter\Postgres\Catalog\Migrate;
use KnowKit\Domain as D;
use KnowKit\Tests\Tooling\DatabaseSandbox;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

#[Group('storage:catalog')]
final class SchemaTest extends TestCase
{
    public function testFreshMigrationContainsCompleteBaselineAndTenantQualifiedForeignKeys(): void
    {
        CatalogFixture::run(function($f) {
            $tables=$f->db->execute('SELECT tablename FROM pg_tables WHERE schemaname=?',[$f->sandbox->schema])->fetchAll(\PDO::FETCH_COLUMN);
            foreach (CatalogFixture::fixture()['tables'] as $table) { self::assertContains($table,$tables); }
            self::assertNotContains('vector_entries',$tables);
            $rows=$f->db->execute("SELECT c.conname,c.confdeltype AS delete_action,t.relname,pg_get_constraintdef(c.oid) definition FROM pg_constraint c JOIN pg_class t ON t.oid=c.conrelid JOIN pg_namespace n ON n.oid=t.relnamespace WHERE n.nspname=? AND c.contype='f'",[$f->sandbox->schema])->fetchAll(\PDO::FETCH_ASSOC);
            self::assertGreaterThan(90,count($rows));
            foreach ($rows as $r) {
                self::assertSame('r',$r['delete_action'],$r['definition']);
                $isCatalogMountCrossFk = $r['relname']==='catalog_mounts' && (
                    str_starts_with($r['definition'],'FOREIGN KEY (catalog_tenant_id) REFERENCES tenants(id)') ||
                    str_starts_with($r['definition'],'FOREIGN KEY (catalog_tenant_id, catalog_kb_id, snapshot_id) REFERENCES publication_snapshots(tenant_id, kb_id, id)')
                );
                self::assertTrue(str_contains($r['definition'],'FOREIGN KEY (tenant_id') || $r['relname']==='tenants' || $isCatalogMountCrossFk,$r['definition']);
                if ($r['relname']==='tombstones') { self::assertStringNotContainsString('REFERENCES sources',$r['definition']); }
            }
            $indexes=$f->db->execute('SELECT indexname FROM pg_indexes WHERE schemaname=?',[$f->sandbox->schema])->fetchAll(\PDO::FETCH_COLUMN);
            foreach (['lexical_scope','lexical_full_text','lexical_exact_tokens','jobs_available','jobs_expired','outbox_pending','resource_staging_identity','idx_catalog_mounts_tenant_state','idx_resolution_artifacts_rev_tier','idx_concept_edges_from','idx_concept_edges_to','idx_lifecycle_events_tenant_source','idx_deletion_tasks_tenant_source_done','idx_assets_tenant_revision','idx_collection_closure_descendant','idx_usage_refs_tenant_node','idx_dependency_nodes_tenant_source','idx_jobs_tenant_source','idx_jobs_tenant_source_version','idx_resource_writers_open_job','idx_outbox_tenant_type_aggregate'] as $index) { self::assertContains($index,$indexes); }
            self::assertSame(['C','C'],$f->db->execute("SELECT c.collname FROM pg_type t JOIN pg_collation c ON c.oid=t.typcollation JOIN pg_namespace n ON n.oid=t.typnamespace WHERE n.nspname=? AND t.typname IN ('kk_ulid','kk_digest') ORDER BY t.typname",[$f->sandbox->schema])->fetchAll(\PDO::FETCH_COLUMN));
            $fns=$f->db->execute("SELECT p.proname, p.proconfig::text AS cfg FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname=? AND left(p.proname,3)='kk_'",[$f->sandbox->schema])->fetchAll(\PDO::FETCH_ASSOC);
            self::assertNotEmpty($fns);
            foreach ($fns as $fn) {
                self::assertIsString($fn['cfg'],$fn['proname'].' missing search_path');
                self::assertStringContainsString('search_path=pg_catalog, '.$f->sandbox->schema.', pg_temp',$fn['cfg'],$fn['proname']);
            }
            self::assertSame(3,$f->count('schema_migrations'));
        });
    }
    public function testMigrationReplayAndChecksumMismatch(): void
    {
        CatalogFixture::run(function($f) {
            $pdo=$f->db->pdo; $pdo->exec('RESET ROLE');
            $migrator=new Migrate($pdo,$f->sandbox->schema);
            $baseline=CatalogFixture::root().'/packages/core/migrations/postgres/001_metadata.sql';
            $history=$pdo->query('SELECT * FROM schema_migrations ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
            self::assertCount(3,$history);
            $migrator->apply($baseline);
            self::assertSame($history,$pdo->query('SELECT * FROM schema_migrations ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC));
            foreach ($history as $row) {
                self::assertSame(hash_file('sha256',dirname($baseline).'/'.$row['id'].'.sql'),$row['checksum']);
                $pdo->prepare("UPDATE schema_migrations SET checksum=repeat('0',64) WHERE id=?")->execute([$row['id']]);
                try { $migrator->apply($baseline); self::fail('Changed checksum accepted'); }
                catch (\RuntimeException $e) { self::assertSame('Migration checksum mismatch',$e->getMessage()); }
                self::assertFalse($pdo->inTransaction());
                $pdo->prepare('UPDATE schema_migrations SET checksum=? WHERE id=?')->execute([$row['checksum'],$row['id']]);
            }
            self::assertSame($history,$pdo->query('SELECT * FROM schema_migrations ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC));
        });
    }
    public function testFreshMigrationStoresFullUint32AndRejectsOutOfRangeValues(): void
    {
        CatalogFixture::run(function($f) {
            $pdo=$f->db->pdo; $role=$pdo->query('SELECT current_user')->fetchColumn();
            $pdo->exec('RESET ROLE');
            try { $pdo->exec(CatalogFixture::seedSql()); }
            finally { $pdo->exec('SET ROLE '.$role); }
            $this->assertUint32Storage($pdo,$f->sandbox->schema);
        });
    }
    public function testCatalogMountGuardAndTenantIsolationAreEnforcedByDatabase(): void
    {
        CatalogFixture::run(function($f) {
            $p=$f->db->pdo;
            $privateTenant=CatalogFixture::id(1);
            $otherPrivateTenant=CatalogFixture::id(2);
            $sharedTenant=CatalogFixture::id(3);
            $p->prepare("INSERT INTO tenants(id,name,isolation_kind) VALUES (?,'private-1','private_tenant')")->execute([$privateTenant]);
            $p->prepare("INSERT INTO tenants(id,name,isolation_kind) VALUES (?,'private-2','private_tenant')")->execute([$otherPrivateTenant]);
            $p->prepare("INSERT INTO tenants(id,name,isolation_kind) VALUES (?,'shared-1','shared_catalog_readonly')")->execute([$sharedTenant]);
            CatalogFixture::sqlReject($p,"UPDATE tenants SET isolation_kind='shared_catalog_readonly' WHERE id=?",[$privateTenant],['23514']);

            $sharedKb=CatalogFixture::id(110);
            $unsealedSnap=CatalogFixture::id(111);
            $sealedSnap=CatalogFixture::id(112);
            $privKb=CatalogFixture::id(120);
            $privSnap=CatalogFixture::id(121);
            $digest=str_repeat('a',64);
            $grantDigest=str_repeat('b',64);

            $p->prepare("INSERT INTO knowledge_bases(tenant_id,id,name,policy_ref,coverage_policy,default_profile) VALUES (?,?,'shared-kb','pol:1','{}','default')")->execute([$sharedTenant,$sharedKb]);
            $p->prepare("INSERT INTO knowledge_bases(tenant_id,id,name,policy_ref,coverage_policy,default_profile) VALUES (?,?,'priv-kb','pol:1','{}','default')")->execute([$otherPrivateTenant,$privKb]);
            $p->prepare("INSERT INTO publication_snapshots(tenant_id,id,kb_id,manifest_digest,created_at,sealed) VALUES (?,?,?,?,now(),false)")->execute([$sharedTenant,$unsealedSnap,$sharedKb,$digest]);
            $p->prepare("INSERT INTO publication_snapshots(tenant_id,id,kb_id,manifest_digest,created_at,sealed) VALUES (?,?,?,?,now(),false)")->execute([$sharedTenant,$sealedSnap,$sharedKb,$digest]);
            $p->prepare("INSERT INTO publication_snapshots(tenant_id,id,kb_id,manifest_digest,created_at,sealed) VALUES (?,?,?,?,now(),false)")->execute([$otherPrivateTenant,$privSnap,$privKb,$digest]);

            $genShared=CatalogFixture::id(130);
            $genPriv=CatalogFixture::id(131);
            $p->prepare("INSERT INTO index_generations(tenant_id,id,kb_id,profile_id,state,manifest_digest,manifest_json) VALUES (?,?,?,'default','sealed',?,'{}')")->execute([$sharedTenant,$genShared,$sharedKb,$digest]);
            $p->prepare("INSERT INTO index_generations(tenant_id,id,kb_id,profile_id,state,manifest_digest,manifest_json) VALUES (?,?,?,'default','sealed',?,'{}')")->execute([$otherPrivateTenant,$genPriv,$privKb,$digest]);
            $p->prepare("INSERT INTO snapshot_generations(tenant_id,snapshot_id,kb_id,generation_id,profile_id) VALUES (?,?,?,?,'default')")->execute([$sharedTenant,$sealedSnap,$sharedKb,$genShared]);
            $p->prepare("INSERT INTO snapshot_generations(tenant_id,snapshot_id,kb_id,generation_id,profile_id) VALUES (?,?,?,?,'default')")->execute([$otherPrivateTenant,$privSnap,$privKb,$genPriv]);
            $p->prepare("UPDATE publication_snapshots SET sealed=true WHERE tenant_id=? AND id=?")->execute([$sharedTenant,$sealedSnap]);
            $p->prepare("UPDATE publication_snapshots SET sealed=true WHERE tenant_id=? AND id=?")->execute([$otherPrivateTenant,$privSnap]);

            $mountSql="INSERT INTO catalog_mounts(tenant_id,id,catalog_tenant_id,catalog_kb_id,snapshot_id,manifest_digest,mount_grant_digest,max_disclosure_mode,state,mounted_at) VALUES (?,?,?,?,?,?,?,'derived_only','active',now())";
            // Mounting a private_tenant snapshot is rejected by kk_catalog_mount_guard.
            CatalogFixture::sqlReject($p,$mountSql,[$privateTenant,CatalogFixture::id(201),$otherPrivateTenant,$privKb,$privSnap,$digest,$grantDigest],['23514']);
            // Mounting an unsealed snapshot is rejected by kk_catalog_mount_guard.
            CatalogFixture::sqlReject($p,$mountSql,[$privateTenant,CatalogFixture::id(202),$sharedTenant,$sharedKb,$unsealedSnap,$digest,$grantDigest],['23514']);
            // Mounting a sealed shared_catalog_readonly snapshot succeeds and only allows active -> revoked.
            $mountId=CatalogFixture::id(203);
            $p->prepare($mountSql)->execute([$privateTenant,$mountId,$sharedTenant,$sharedKb,$sealedSnap,$digest,$grantDigest]);
            $p->prepare("UPDATE catalog_mounts SET state='revoked',revoked_at=now() WHERE tenant_id=? AND id=?")->execute([$privateTenant,$mountId]);
            CatalogFixture::sqlReject($p,"UPDATE catalog_mounts SET state='active',revoked_at=NULL WHERE tenant_id=? AND id=?",[$privateTenant,$mountId],['23514']);
            CatalogFixture::sqlReject($p,"DELETE FROM catalog_mounts WHERE tenant_id=? AND id=?",[$privateTenant,$mountId],['23514']);
            self::assertSame(1,$f->count('catalog_mounts'));
        });
    }
    private function uint32Fixture(): array
    {
        static $fixture;
        if ($fixture===null) {
            $bytes=file_get_contents(__DIR__.'/fixtures/v2/uint32.json');
            if (!is_string($bytes)) { throw new \RuntimeException('Unreadable fixture: v2/uint32.json'); }
            $fixture=json_decode($bytes,true,512,JSON_THROW_ON_ERROR);
        }
        return $fixture;
    }
    private function assertUint32Storage(\PDO $pdo,string $schema): void
    {
        $fixture=$this->uint32Fixture();
        $types=$pdo->prepare("SELECT data_type FROM information_schema.columns WHERE table_schema=? AND (table_name,column_name) IN (('pages','physical_no'),('blocks','reading_order')) ORDER BY table_name");
        $types->execute([$schema]); self::assertSame(['bigint','bigint'],$types->fetchAll(\PDO::FETCH_COLUMN));
        $tenant=CatalogFixture::id(1); $page=500; $block=600;
        $pageSql='INSERT INTO pages(tenant_id,id,document_id,local_page_id,physical_no,printed_label,text_resource_id,text_digest,status) SELECT tenant_id,?,?,?,?,printed_label,text_resource_id,text_digest,status FROM pages WHERE tenant_id=? AND id=?';
        $blockSql='INSERT INTO blocks(tenant_id,id,revision_id,document_id,local_block_id,parent_block_id,kind,origin,provenance_json,reading_order,spans_json,structure_json) SELECT tenant_id,?,revision_id,?,?,parent_block_id,kind,origin,provenance_json,?,spans_json,structure_json FROM blocks WHERE tenant_id=? AND id=?';
        foreach ($fixture['valid'] as $case) {
            // The seed already contains physicalNo=1; use a fresh document for every boundary pair.
            $document=CatalogFixture::id(700+$page);
            $pdo->prepare('INSERT INTO documents SELECT tenant_id,?,revision_id,? FROM documents WHERE tenant_id=? AND id=?')->execute([$document,'uint32-'.$page,$tenant,CatalogFixture::id(5)]);
            $pdo->prepare($pageSql)->execute([CatalogFixture::id($page),$document,'page-'.$page,$case['physicalNo'],$tenant,CatalogFixture::id(6)]);
            $pdo->prepare($blockSql)->execute([CatalogFixture::id($block),$document,'block-'.$block,$case['readingOrder'],$tenant,CatalogFixture::id(8)]);
            $read=$pdo->prepare('SELECT p.physical_no,b.reading_order FROM pages p JOIN blocks b ON b.tenant_id=p.tenant_id AND b.document_id=p.document_id WHERE p.tenant_id=? AND p.id=?');
            $read->execute([$tenant,CatalogFixture::id($page)]);
            self::assertSame(['physical_no'=>$case['physicalNo'],'reading_order'=>$case['readingOrder']],$read->fetch(\PDO::FETCH_ASSOC));
            $page++; $block++;
        }
        foreach ($fixture['invalidPhysicalNo'] as $value) {
            CatalogFixture::sqlReject($pdo,$pageSql,[CatalogFixture::id($page),CatalogFixture::id(5),'invalid-page',$value,$tenant,CatalogFixture::id(6)],['23514']);
        }
        foreach ($fixture['invalidReadingOrder'] as $value) {
            CatalogFixture::sqlReject($pdo,$blockSql,[CatalogFixture::id($block),CatalogFixture::id(5),'invalid-block',$value,$tenant,CatalogFixture::id(8)],['23514']);
        }
    }
    public function testForeignMembershipNullUniquenessAndCollectionCycleAreRejectedByDatabase(): void
    {
        CatalogFixture::run(function($f) {
            foreach ([1,9] as $tenant) { $f->tenant($tenant); $f->kb($tenant); $f->source(2,$tenant); }
            $p=$f->db->pdo; $t=CatalogFixture::id(1); $kb=CatalogFixture::id(100);
            $sql='INSERT INTO collections(tenant_id,id,kb_id,parent_id,name,metadata) VALUES (?,?,?,?,?,\'{}\')';
            foreach ([[200,null],[201,200]] as [$id,$parent]) { $p->prepare($sql)->execute([$t,CatalogFixture::id($id),$kb,$parent===null?null:CatalogFixture::id($parent),'fixture']); }
            CatalogFixture::sqlReject($p,'UPDATE collections SET parent_id=? WHERE tenant_id=? AND id=?',[CatalogFixture::id(201),$t,CatalogFixture::id(200)],['23514']);
            self::assertSame(3,$f->count('collection_closure'));
            $f->source(8,9);
            CatalogFixture::sqlReject($p,'INSERT INTO source_memberships(tenant_id,id,source_id,kb_id,metadata) VALUES (?,?,?,?,\'{}\')',[$t,CatalogFixture::id(400),CatalogFixture::id(8),$kb],['23503','23514']);
            $p->prepare('INSERT INTO source_memberships(tenant_id,id,source_id,kb_id,metadata) VALUES (?,?,?,?,\'{}\')')->execute([$t,CatalogFixture::id(401),CatalogFixture::id(2),$kb]);
            CatalogFixture::sqlReject($p,'INSERT INTO source_memberships(tenant_id,id,source_id,kb_id,metadata) VALUES (?,?,?,?,\'{}\')',[$t,CatalogFixture::id(402),CatalogFixture::id(2),$kb],['23505']);
            CatalogFixture::sqlReject($p,$sql,[$t,CatalogFixture::id(205),CatalogFixture::id(500),null,'foreign'],['23503']);
            self::assertSame(1,$f->count('source_memberships'));
        });
    }
    public function testUnseenTombstoneAndImmutableIdentityCannotBeBypassed(): void
    {
        CatalogFixture::run(function($f) {
            $f->tenant();
            $f->db->execute('INSERT INTO tombstones VALUES (?,?,?,?,?,?,?)',[CatalogFixture::id(1),CatalogFixture::id(500),CatalogFixture::id(2),'source_revoked',CatalogFixture::id(501),'1','future_versions']);
            CatalogFixture::sqlReject($f->db->pdo,'INSERT INTO sources(tenant_id,id,owner_ref,origin,lifecycle_state) VALUES (?,?,?,?,\'active\')',[CatalogFixture::id(1),CatalogFixture::id(2),'owner:fixture','host:upload'],['23514']);
            CatalogFixture::sqlReject($f->db->pdo,"UPDATE tombstones SET reason='source_deleted'",[],['23514']);
            CatalogFixture::sqlReject($f->db->pdo,'DELETE FROM tombstones',[],['23514']);
            self::assertSame(1,$f->count('tombstones')); self::assertSame(0,$f->count('sources'));
        });
    }
    public function testNullableReservationFinalizeAndExactAbsentProof(): void
    {
        CatalogFixture::run(function($f) {
            $f->tenant(); $f->source(); $p=$f->db->pdo; $t=CatalogFixture::id(1); $source=CatalogFixture::id(2); $id=CatalogFixture::id(300); $staging=CatalogFixture::id(301);
            $sql='INSERT INTO resource_ledger(tenant_id,id,source_id,owner_kind,storage_id,storage_key,object_version,staging_id,state) VALUES (?,?,?,\'owned\',\'test\',\'staging-key\',\'v1\',?,\'reserved\')';
            CatalogFixture::sqlReject($p,$sql,[$t,$id,$source,null],['23514']);
            $p->prepare($sql)->execute([$t,$id,$source,$staging]);
            CatalogFixture::sqlReject($p,"UPDATE resource_ledger SET state='accepted' WHERE id=?",[$id],['23514']);
            CatalogFixture::sqlReject($p,"UPDATE resource_ledger SET state='deleted' WHERE id=?",[$id],['23514']);
            $task=CatalogFixture::id(350);
            $p->prepare("INSERT INTO deletion_tasks VALUES (?,?,?,'pending','[]',0,?,NULL)")->execute([$t,$task,$source,str_repeat('a',64)]);
            $p->prepare("INSERT INTO resource_writers VALUES (?,?,?,0,'active',NULL,now(),NULL)")->execute([$t,CatalogFixture::id(360),$id]);
            $p->prepare("INSERT INTO deletion_attempts(tenant_id,id,task_id,resource_id,in_flight,result,provider_receipt_json,observed_at,storage_key,object_version,staging_id) VALUES (?,?,?,?,false,'absent','\"durable exact receipt\"',now(),'staging-key','wrong',?)")->execute([$t,CatalogFixture::id(351),$task,$id,$staging]);
            CatalogFixture::sqlReject($p,"UPDATE resource_ledger SET state='deleted' WHERE id=?",[$id],['23514']);
            $p->exec("UPDATE resource_writers SET state='closed',closed_at=now()");
            CatalogFixture::sqlReject($p,"UPDATE resource_ledger SET state='deleted' WHERE id=?",[$id],['23514']);
            $p->prepare("INSERT INTO deletion_attempts(tenant_id,id,task_id,resource_id,in_flight,result,provider_receipt_json,observed_at,storage_key,object_version,staging_id) VALUES (?,?,?,?,false,'absent','\"durable exact receipt\"',now(),'staging-key','v1',?)")->execute([$t,CatalogFixture::id(352),$task,$id,$staging]);
            $p->prepare("UPDATE resource_ledger SET state='deleted' WHERE id=?")->execute([$id]);
            self::assertNull($p->query('SELECT digest FROM resource_ledger')->fetchColumn());
            $f->resource(400);
            CatalogFixture::sqlReject($p,"UPDATE resource_ledger SET digest=repeat('b',64) WHERE id=?",[CatalogFixture::id(400)],['23514']);
            CatalogFixture::sqlReject($p,"UPDATE resource_ledger SET source_id=? WHERE id=?",[CatalogFixture::id(3),CatalogFixture::id(400)],['23514']);
            CatalogFixture::sqlReject($p,"UPDATE resource_ledger SET state='deleted' WHERE id=?",[CatalogFixture::id(400)],['23514']);
            CatalogFixture::sqlReject($p,"UPDATE deletion_attempts SET result='deleted'",[],['23514']);
            $p->prepare($sql)->execute([$t,CatalogFixture::id(410),$source,CatalogFixture::id(411)]);
            $p->prepare("INSERT INTO resource_writers VALUES (?,?,?,0,'active',NULL,now(),NULL)")->execute([$t,CatalogFixture::id(412),CatalogFixture::id(410)]);
            $p->prepare("UPDATE resource_ledger SET digest=repeat('e',64),byte_length=15,storage_key='canonical-key',object_version='cas-v1',state='uploaded' WHERE id=?")->execute([CatalogFixture::id(410)]);
            CatalogFixture::sqlReject($p,"UPDATE resource_ledger SET state='accepted' WHERE id=?",[CatalogFixture::id(410)],['23514']);
            $p->prepare("UPDATE resource_writers SET state='closed',closed_at=now() WHERE id=?")->execute([CatalogFixture::id(412)]);
            $p->prepare("UPDATE resource_ledger SET state='accepted' WHERE id=?")->execute([CatalogFixture::id(410)]);
            CatalogFixture::sqlReject($p,"UPDATE resource_ledger SET storage_key='other-key' WHERE id=?",[CatalogFixture::id(410)],['23514']);
            self::assertSame(CatalogFixture::id(411),$p->query('SELECT staging_id FROM resource_ledger WHERE id=\''.CatalogFixture::id(410).'\'')->fetchColumn());
        });
    }
    public function testRestoreProofAndDependencyCycleFailClosed(): void
    {
        CatalogFixture::run(function($f) {
            $f->tenant(); $f->source(); $p=$f->db->pdo; $t=CatalogFixture::id(1);
            CatalogFixture::sqlReject($p,"INSERT INTO restore_receipts VALUES (?,?,0,false,0,?,true,'ready')",[$t,CatalogFixture::id(500),str_repeat('b',64)],['23514']);
            foreach ([600,601] as $id) {
                $p->prepare('INSERT INTO dependency_nodes VALUES (?,?,\'source\',?,NULL,?,?,NULL)')->execute([$t,CatalogFixture::id($id),CatalogFixture::id(2),str_repeat('c',64),str_repeat('d',64)]);
            }
            $p->prepare("INSERT INTO dependency_edges VALUES (?,?,?,'derived')")->execute([$t,CatalogFixture::id(600),CatalogFixture::id(601)]);
            CatalogFixture::sqlReject($p,"INSERT INTO dependency_edges VALUES (?,?,?,'derived')",[$t,CatalogFixture::id(601),CatalogFixture::id(600)],['23514']);
            self::assertSame(1,$f->count('dependency_edges'));
        });
    }
    public function testExplicitMigrationCliUsesChecksumWithoutImplicitInstall(): void
    {
        // The empty sandbox schema is the CLI target. Migrating another schema first would not isolate writes.
        (new DatabaseSandbox())->run(function($sandbox) {
            $p=$sandbox->connection; $schema=$sandbox->schema;
            $env=array_merge(getenv(),['KNOWKIT_PG_DSN'=>getenv('TEST_PG_DSN')?:'pgsql:host=127.0.0.1;port=55432;dbname=knowkit_test',
                'KNOWKIT_PG_USER'=>getenv('TEST_PG_USER')?:'knowkit_test','KNOWKIT_PG_PASSWORD'=>getenv('TEST_PG_PASSWORD')?:'']);
            $run=function() use($schema,$env) {
                $pipes=[]; $process=proc_open([PHP_BINARY,CatalogFixture::root().'/packages/core/src/Adapter/Postgres/Catalog/migrate.php',$schema],
                    [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,CatalogFixture::root(),$env);
                self::assertIsResource($process); fclose($pipes[0]); $out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]);
                fclose($pipes[1]); fclose($pipes[2]); return [proc_close($process),$out,$err];
            };
            self::assertSame([0,"001_metadata applied\n002_metadata_uint32 applied\n003_jobs applied\n",''],$run());
            self::assertSame([0,"001_metadata applied\n002_metadata_uint32 applied\n003_jobs applied\n",''],$run());
            self::assertSame(3,(int)$p->query('SELECT count(*) FROM '.$schema.'.schema_migrations')->fetchColumn());
            $p->exec("UPDATE ".$schema.".schema_migrations SET checksum=repeat('0',64)");
            self::assertSame([1,'',"Migration failed; verify schema, connection and checksum\n"],$run());
        });
    }
}

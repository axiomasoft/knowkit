<?php

declare(strict_types=1);

namespace KnowKit\PgVector\Vector;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain as D;
use KnowKit\PgVector\Domain\ManifestView;
use KnowKit\PgVector\Domain\SearchPolicy;
use KnowKit\PgVector\Domain\SearchResult;
use KnowKit\PgVector\Domain\VectorPayload;

final readonly class PdoVectorSearch
{
    public function __construct(
        private Connection $db,
        private SearchPolicy $policy,
    ) {}

    public function search(
        D\AuthorizedSearchScope $scope,
        D\Query $query,
        int $k,
        ManifestView $view,
        VectorPayload $vector,
        string $storageFormat = 'float32',
    ): SearchResult {
        $this->db->execute("SELECT pg_catalog.set_config('hnsw.iterative_scan', ?, true)", [$this->policy->iterativeScan]);
        $this->db->execute("SELECT pg_catalog.set_config('hnsw.max_scan_tuples', ?, true)", [(string) $this->policy->maxScanTuples]);

        $values = SearchSql::values($scope, $query, $view);
        $exactParams = $storageFormat === 'binary_quantized'
            ? [...$values, VectorStorageFormat::bitString($vector->values), $k, $this->policy->oversampleFactor, $vector->literal, $k]
            : [...$values, $vector->literal, $k];
        $exact = $this->db->execute(SearchSql::exact($this->db, $storageFormat, $this->policy), $exactParams)->fetchAll(\PDO::FETCH_ASSOC);
        // The exact pass already visits the authorized corpus. Count before LIMIT
        // in that statement instead of repeating all membership/lifecycle joins.
        $count = (int) ($exact[0]['permitted_count'] ?? 0);
        if ($this->policy->mode === 'exact' || $count === 0) {
            return $this->result($scope, $view, $exact, $count, null, false, $storageFormat);
        }
        $ann = $this->ann($values, $vector, $k, $storageFormat);
        $recall = $this->policy->recall(array_column($exact, 'chunk_id'), array_column($ann, 'chunk_id'));
        $fallback = $this->policy->requiresFallback($recall);

        return $this->result($scope, $view, $fallback ? $exact : $ann, $count, $recall, $fallback, $storageFormat);
    }

    /**
     * @param list<string|null> $values
     * @return list<array<string, mixed>>
     */
    private function ann(array $values, VectorPayload $vector, int $k, string $storageFormat): array
    {
        $name = 'kk_authorized_' . bin2hex(random_bytes(12));
        $table = 'pg_temp.' . $name;
        $dimensions = $vector->dimensions;
        $ext = $this->policy->extensionSchema;
        $metric = $this->policy->metricFor($storageFormat);
        $operator = $metric->operator($ext);
        $m = $this->policy->hnswM;
        $efConstruction = $this->policy->hnswEfConstruction;

        if ($storageFormat === 'binary_quantized') {
            $this->db->execute("CREATE TEMP TABLE $name (chunk_id text PRIMARY KEY, quantized bit($dimensions) NOT NULL, rescore_halfvec $ext.halfvec($dimensions) NOT NULL) ON COMMIT DROP");
        } elseif ($storageFormat === 'halfvec') {
            $this->db->execute("CREATE TEMP TABLE $name (chunk_id text PRIMARY KEY, embedding $ext.halfvec($dimensions) NOT NULL) ON COMMIT DROP");
        } else {
            $this->db->execute("CREATE TEMP TABLE $name (chunk_id text PRIMARY KEY, embedding $ext.vector($dimensions) NOT NULL) ON COMMIT DROP");
        }
        $failed = null;
        $rows = [];
        try {
            // On error, the surrounding transaction rolls back CREATE TEMP TABLE as well.
            $this->db->execute("INSERT INTO $table " . SearchSql::permitted($this->db, $storageFormat), $values);
            if ($storageFormat === 'binary_quantized') {
                $this->db->execute("CREATE INDEX ON $table USING hnsw (quantized $ext.bit_hamming_ops) WITH (m=$m,ef_construction=$efConstruction)");
            } elseif ($storageFormat === 'halfvec') {
                $ops = $metric->halfvecOpsClass($ext);
                $this->db->execute("CREATE INDEX ON $table USING hnsw (embedding $ops) WITH (m=$m,ef_construction=$efConstruction)");
            } else {
                $ops = $metric->vectorOpsClass($ext);
                $this->db->execute("CREATE INDEX ON $table USING hnsw (embedding $ops) WITH (m=$m,ef_construction=$efConstruction)");
            }
            $this->db->execute("SELECT pg_catalog.set_config('hnsw.ef_search', ?, true)", [(string) $this->policy->efSearch]);
            $this->db->execute("SELECT pg_catalog.set_config('hnsw.iterative_scan', ?, true)", [$this->policy->iterativeScan]);
            $this->db->execute("SELECT pg_catalog.set_config('hnsw.max_scan_tuples', ?, true)", [(string) $this->policy->maxScanTuples]);
            $this->db->execute("SELECT pg_catalog.set_config('enable_seqscan', 'off', true)");
            if ($storageFormat === 'binary_quantized') {
                $bits = VectorStorageFormat::bitString($vector->values);
                $rows = $this->db->execute("WITH coarse AS (
                        SELECT chunk_id, rescore_halfvec FROM $table
                        ORDER BY quantized OPERATOR($ext.<~>) CAST(? AS bit varying), chunk_id COLLATE \"C\"
                        LIMIT LEAST(512, CAST(? AS integer) * CAST(? AS integer))
                    )
                    SELECT chunk_id, rescore_halfvec $operator CAST(? AS $ext.halfvec) AS distance
                    FROM coarse ORDER BY distance ASC, chunk_id COLLATE \"C\" ASC LIMIT CAST(? AS integer)",
                    [$bits, $k, $this->policy->oversampleFactor, $vector->literal, $k])->fetchAll(\PDO::FETCH_ASSOC);
            } elseif ($storageFormat === 'halfvec') {
                $rows = $this->db->execute("SELECT chunk_id, embedding $operator CAST(? AS $ext.halfvec) AS distance
                    FROM $table ORDER BY embedding $operator CAST(? AS $ext.halfvec) LIMIT CAST(? AS integer)",
                    [$vector->literal, $vector->literal, $k])->fetchAll(\PDO::FETCH_ASSOC);
            } else {
                $rows = $this->db->execute("SELECT chunk_id, embedding $operator CAST(? AS $ext.vector) AS distance
                    FROM $table ORDER BY embedding $operator CAST(? AS $ext.vector) LIMIT CAST(? AS integer)",
                    [$vector->literal, $vector->literal, $k])->fetchAll(\PDO::FETCH_ASSOC);
            }
        } catch (\Throwable $caught) {
            $failed = $caught;
            throw $caught;
        } finally {
            // An aborted transaction rejects cleanup. Local GUCs and ON COMMIT DROP
            // are restored by rollback; do not replace the original failure.
            try {
                $this->db->execute("SELECT pg_catalog.set_config('enable_seqscan', 'on', true)");
                $this->db->execute("DROP TABLE IF EXISTS $table");
            } catch (\Throwable $cleanup) {
                if ($failed === null) {
                    throw $cleanup;
                }
            }
        }
        usort($rows, static fn (array $a, array $b): int => ((float) $a['distance'] <=> (float) $b['distance'])
            ?: strcmp($a['chunk_id'], $b['chunk_id']));

        return $rows;
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function result(
        D\AuthorizedSearchScope $scope,
        ManifestView $view,
        array $rows,
        int $count,
        ?float $recall,
        bool $fallback,
        string $storageFormat = 'float32',
    ): SearchResult {
        $allowNegative = $this->policy->metricFor($storageFormat)->allowsNegativeDistance();
        $candidates = [];
        foreach ($rows as $row) {
            if (
                !is_numeric($row['distance'])
                || !is_finite((float) $row['distance'])
                || (!$allowNegative && (float) $row['distance'] < 0)
            ) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'adapter_contract_violation');
            }
            $chunk = $view->chunk($row['chunk_id']);
            $candidates[] = new D\Candidate($chunk->ref, count($candidates) + 1, -(float) $row['distance']);
        }

        return new SearchResult(new D\CandidateList($scope, $candidates), $this->policy->mode,
            $recall === null || $fallback ? 'exact' : 'authorized-hnsw', $this->policy->fallback, $fallback, $recall, $count);
    }
}

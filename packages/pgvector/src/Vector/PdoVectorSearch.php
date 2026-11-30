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
    private string $extensionSchema;

    public function __construct(
        private Connection $db,
        private SearchPolicy $policy,
        string $extensionSchema = 'public',
    ) {
        $this->extensionSchema = PgVectorSchema::normalize($extensionSchema);
    }

    public function search(
        D\AuthorizedSearchScope $scope,
        D\Query $query,
        int $k,
        ManifestView $view,
        VectorPayload $vector,
        string $storageFormat = 'float32',
    ): SearchResult {
        $hnswRequested = $this->policy->mode !== 'exact';
        $useHnsw = $hnswRequested && $this->usesPersistentHnsw($vector, $storageFormat);

        $this->db->execute("SELECT pg_catalog.set_config('hnsw.iterative_scan', ?, true)", [$this->policy->iterativeScan]);
        $this->db->execute("SELECT pg_catalog.set_config('hnsw.max_scan_tuples', ?, true)", [(string) $this->policy->maxScanTuples]);

        $values = SearchSql::values($scope, $query, $view);
        $exactParams = $storageFormat === 'binary_quantized'
            ? [...$values, self::bitString($vector->literal), $k, $this->policy->oversampleFactor, $vector->literal, $k]
            : [...$values, $vector->literal, $k];
        $exact = $this->db->execute(SearchSql::exact($this->db, $storageFormat, $this->extensionSchema), $exactParams)->fetchAll(\PDO::FETCH_ASSOC);
        // The exact pass already visits the authorized corpus. Count before LIMIT
        // in that statement instead of repeating all membership/lifecycle joins.
        $count = (int) ($exact[0]['permitted_count'] ?? 0);
        if (!$useHnsw || $count === 0) {
            return $this->result($scope, $view, $exact, $count, null, $hnswRequested && !$useHnsw);
        }
        $ann = $this->persistentAnn($values, $vector, $k, $storageFormat);
        $recall = $this->policy->recall(array_column($exact, 'chunk_id'), array_column($ann, 'chunk_id'));
        $fallback = $this->policy->requiresFallback($recall);

        return $this->result($scope, $view, $fallback ? $exact : $ann, $count, $recall, $fallback);
    }

    private function usesPersistentHnsw(VectorPayload $vector, string $storageFormat): bool
    {
        $compressed = in_array($storageFormat, ['halfvec', 'binary_quantized'], true);
        if (!$compressed || $vector->dimensions !== 1024) {
            if ($this->policy->mode === 'persistent-hnsw') {
                throw new D\DomainFailure(
                    D\Outcome::Incompatible,
                    $compressed ? 'persistent_hnsw_requires_1024_dimensions' : 'persistent_hnsw_requires_compressed_format',
                );
            }
            if ($this->policy->fallback === 'reject') {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'authorized_hnsw_unavailable');
            }

            return false;
        }

        return true;
    }

    /** @param list<string|null> $values */
    private function persistentAnn(array $values, VectorPayload $vector, int $k, string $storageFormat): array
    {
        $scanMode = match ($this->policy->iterativeScan) {
            'strict_order' => 'strict_order',
            'relaxed_order' => 'relaxed_order',
            default => 'off',
        };
        $this->db->execute("SELECT pg_catalog.set_config('hnsw.iterative_scan', ?, true)", [$scanMode]);
        $this->db->execute("SELECT pg_catalog.set_config('hnsw.ef_search', ?, true)", [(string) $this->policy->efSearch]);
        $this->db->execute("SELECT pg_catalog.set_config('hnsw.max_scan_tuples', ?, true)", [(string) $this->policy->maxScanTuples]);
        $this->db->execute("SELECT pg_catalog.set_config('enable_seqscan', 'off', true)");

        $failed = null;
        try {
            $sql = SearchSql::persistentAnn($this->db, $storageFormat, $vector->dimensions, $this->extensionSchema);
            $params = $storageFormat === 'binary_quantized'
                ? [...$values, self::bitString($vector->literal), $k, $this->policy->oversampleFactor, $vector->literal, $k]
                : [...$values, $vector->literal, $vector->literal, $k];
            $rows = $this->db->execute($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $caught) {
            $failed = $caught;
            throw $caught;
        } finally {
            try {
                $this->db->execute("SELECT pg_catalog.set_config('enable_seqscan', 'on', true)");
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

    private static function bitString(string $literal): string
    {
        /** @var list<float|int> $values */
        $values = json_decode($literal, true, 512, JSON_THROW_ON_ERROR);
        $bits = '';
        foreach ($values as $value) {
            $bits .= $value > 0 ? '1' : '0';
        }

        return $bits;
    }

    private function result(D\AuthorizedSearchScope $scope, ManifestView $view, array $rows, int $count, ?float $recall, bool $fallback): SearchResult
    {
        $candidates = [];
        foreach ($rows as $row) {
            if (!is_numeric($row['distance']) || !is_finite((float) $row['distance']) || (float) $row['distance'] < 0) {
                throw new D\DomainFailure(D\Outcome::Incompatible, 'adapter_contract_violation');
            }
            $chunk = $view->chunk($row['chunk_id']);
            $candidates[] = new D\Candidate($chunk->ref, count($candidates) + 1, -(float) $row['distance']);
        }

        return new SearchResult(new D\CandidateList($scope, $candidates), $this->policy->mode,
            $recall === null || $fallback ? 'exact' : $this->policy->mode, $this->policy->fallback, $fallback, $recall, $count);
    }
}

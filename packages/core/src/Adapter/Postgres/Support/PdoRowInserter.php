<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Support;

use KnowKit\Adapter\Postgres\Catalog\Connection;
use KnowKit\Domain\{DomainFailure, Outcome};
use KnowKit\Domain\Contract\{Jcs, StrictJson};

/** Explicit-schema identity insert helper; never guesses JSON columns from first byte. */
final readonly class PdoRowInserter
{
    public function __construct(private Connection $db) {}

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $identity
     * @param list<string> $jsonColumns
     * @param list<string> $timestampColumns
     */
    public function insertOnce(
        string $table,
        array $values,
        array $identity,
        array $jsonColumns = [],
        array $timestampColumns = [],
        string $conflictCode = 'immutable_conflict',
    ): bool {
        $columns = array_keys($values);
        self::assertIdentifiers([$table, ...$columns, ...array_keys($identity)]);
        $result = $this->db->execute(
            'INSERT INTO ' . $this->db->table($table) . '(' . implode(',', $columns) . ') VALUES ('
            . implode(',', array_fill(0, count($columns), '?')) . ') ON CONFLICT DO NOTHING',
            array_values($values),
        );
        if ($result->rowCount() === 1) {
            return true;
        }
        $where = implode(' AND ', array_map(static fn(string $k): string => $k . ' IS NOT DISTINCT FROM ?', array_keys($identity)));
        $row = $this->db->row(
            'SELECT ' . implode(',', $columns) . ' FROM ' . $this->db->table($table) . ' WHERE ' . $where,
            array_values($identity),
        );
        if ($row === null) {
            throw new DomainFailure(Outcome::Incompatible, $conflictCode);
        }
        $jsonSet = $jsonColumns === [] ? [] : array_flip($jsonColumns);
        $tsSet = $timestampColumns === [] ? [] : array_flip($timestampColumns);
        foreach ($values as $column => $expected) {
            if ($expected === null) {
                if ($row[$column] !== null) {
                    throw new DomainFailure(Outcome::Incompatible, $conflictCode);
                }
            } elseif (isset($jsonSet[$column])) {
                if ($row[$column] === null
                    || !is_string($expected)
                    || Jcs::canonicalize(StrictJson::decode((string) $row[$column], 4_194_304))
                    !== Jcs::canonicalize(StrictJson::decode($expected, 4_194_304))) {
                    throw new DomainFailure(Outcome::Incompatible, $conflictCode);
                }
            } elseif (isset($tsSet[$column]) && is_string($expected)) {
                if ($row[$column] === null || !PgTime::equals((string) $row[$column], $expected)) {
                    throw new DomainFailure(Outcome::Incompatible, $conflictCode);
                }
            } elseif (is_bool($expected)) {
                if ($row[$column] !== $expected) {
                    throw new DomainFailure(Outcome::Incompatible, $conflictCode);
                }
            } elseif ($row[$column] === null || (string) $row[$column] !== (string) $expected) {
                throw new DomainFailure(Outcome::Incompatible, $conflictCode);
            }
        }
        return false;
    }

    /** @param list<string> $identifiers */
    private static function assertIdentifiers(array $identifiers): void
    {
        foreach ($identifiers as $name) {
            if (preg_match('/\A[a-z_][a-z0-9_]*\z/D', $name) !== 1) {
                throw new \InvalidArgumentException("Unsafe SQL identifier: {$name}");
            }
        }
    }
}

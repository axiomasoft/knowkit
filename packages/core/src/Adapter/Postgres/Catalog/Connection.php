<?php
declare(strict_types=1);

namespace KnowKit\Adapter\Postgres\Catalog;

use KnowKit\Domain\{DomainFailure, Outcome};
use PDO;

/** Bound schema, bound values. No SQL predicate/identifier from an API request. */
final class Connection
{
    private const STATEMENT_CACHE_LIMIT = 128;

    /** @var array<string, \PDOStatement> */
    private array $statements = [];

    public function __construct(
        public readonly PDO $pdo,
        public readonly string $schema,
        public readonly int $statementCacheLimit = self::STATEMENT_CACHE_LIMIT,
    ) {
        self::schema($schema);
        if ($statementCacheLimit < 0) {
            throw new \InvalidArgumentException('Statement cache limit must be >= 0');
        }
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            throw new \InvalidArgumentException('PostgreSQL required');
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $role = $pdo->query('SELECT rolsuper FROM pg_roles WHERE rolname=current_user');
        if ($role === false || $role->fetchColumn()) {
            throw new DomainFailure(Outcome::Denied, 'privileged_database_role');
        }
    }

    public static function schema(string $schema): void
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,62}\z/D', $schema) !== 1) {
            throw new \InvalidArgumentException('Safe schema required');
        }
    }

    public function table(string $name): string
    {
        return '"' . $this->schema . '".' . $name;
    }

    public function clearStatementCache(): void
    {
        foreach ($this->statements as $statement) {
            $statement->closeCursor();
        }
        $this->statements = [];
    }

    /** @param array<int|string, mixed> $values */
    public function execute(string $sql, array $values = []): \PDOStatement
    {
        $reused = isset($this->statements[$sql]);
        try {
            return $this->runStatement($sql, $values, $reused);
        } catch (\PDOException $error) {
            $this->evictStatement($sql);
            if ($reused && $error->getCode() === '0A000' && str_contains($error->getMessage(), 'cached plan')) {
                try {
                    return $this->runStatement($sql, $values, false);
                } catch (\PDOException $retryError) {
                    $this->evictStatement($sql);
                    $error = $retryError;
                }
            }
            // Never propagate SQL detail (bound metadata, host refs or credentials).
            if ($error->getCode() === '55P03') {
                throw new DomainFailure(Outcome::Unavailable, 'RETRYABLE_LOCK_TIMEOUT');
            }
            $conflict = str_starts_with((string) $error->getCode(), '23');
            throw new DomainFailure(
                $conflict ? Outcome::Incompatible : Outcome::Unavailable,
                $conflict ? 'storage_conflict' : 'storage_unavailable',
            );
        }
    }

    /** @param array<int|string, mixed> $values */
    private function runStatement(string $sql, array $values, bool $reused): \PDOStatement
    {
        $statement = $this->statement($sql, $reused);
        foreach (array_values($values) as $i => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_bool($value) => PDO::PARAM_BOOL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };
            $statement->bindValue($i + 1, $value, $type);
        }
        $statement->execute();
        return $statement;
    }

    /** @param array<int|string, mixed> $values
     *  @return array<string, mixed>|null
     */
    public function row(string $sql, array $values = []): ?array
    {
        $statement = $this->execute($sql, $values);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        return $row === false ? null : $row;
    }

    private function evictStatement(string $sql): void
    {
        if (isset($this->statements[$sql])) {
            $this->statements[$sql]->closeCursor();
            unset($this->statements[$sql]);
        }
    }

    private function statement(string $sql, bool $useCache = true): \PDOStatement
    {
        if ($this->statementCacheLimit === 0 || str_contains($sql, 'pg_temp.') || str_starts_with($sql, 'CREATE TEMP TABLE')) {
            return $this->pdo->prepare($sql);
        }
        if ($useCache && isset($this->statements[$sql])) {
            $statement = $this->statements[$sql];
            unset($this->statements[$sql]);
            $statement->closeCursor();
            $this->statements[$sql] = $statement;
            return $statement;
        }
        if (count($this->statements) >= $this->statementCacheLimit) {
            $oldestKey = array_key_first($this->statements);
            $this->statements[$oldestKey]->closeCursor();
            unset($this->statements[$oldestKey]);
        }
        $statement = $this->pdo->prepare($sql);
        $this->statements[$sql] = $statement;
        return $statement;
    }
}

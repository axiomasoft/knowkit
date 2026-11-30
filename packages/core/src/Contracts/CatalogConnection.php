<?php

declare(strict_types=1);

namespace KnowKit\Contracts;

use PDO;

/**
 * Resolved PostgreSQL handle and validated schema for an authorized tenant catalog mount.
 */
final readonly class CatalogConnection
{
    public function __construct(
        public PDO $pdo,
        public string $schema,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,62}\z/D', $schema) !== 1) {
            throw new \InvalidArgumentException('Safe schema required');
        }
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            throw new \InvalidArgumentException('PostgreSQL required');
        }
    }
}

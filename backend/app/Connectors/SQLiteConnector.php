<?php

namespace App\Connectors;

/**
 * Expects $config: database (absolute file path to the .db/.sqlite file).
 * Included in Milestone 1 because it needs no separate server process,
 * which makes it the fastest way to exercise the full connector interface
 * end-to-end during development.
 */
class SQLiteConnector extends AbstractSqlConnector
{
    protected function buildLaravelConnectionArray(array $config): array
    {
        return [
            'driver' => 'sqlite',
            'database' => $config['database'] ?? '',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ];
    }

    public function getDatabases(): array
    {
        return [$this->connectionConfig['database'] ?? ''];
    }
}

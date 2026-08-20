<?php

namespace App\Connectors;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Shared logic for any target reachable through Laravel's query builder /
 * schema builder over a dynamically-registered connection. Laravel 11+'s
 * Schema facade exposes driver-agnostic introspection (getTables,
 * getColumns, getIndexes, getForeignKeys) across MySQL, MariaDB,
 * PostgreSQL, SQL Server and SQLite, so this one base class covers all of
 * them -- only connect-time configuration differs per subclass.
 *
 * The connection is registered under a unique runtime name and is never
 * confused with (or able to overwrite) the application's own default
 * connection used for the agent's MySQL database.
 */
abstract class AbstractSqlConnector implements TargetConnectorInterface
{
    protected string $connectionName;

    /** @var array<string,mixed> */
    protected array $connectionConfig;

    public function __construct(array $connectionConfig)
    {
        $this->connectionConfig = $connectionConfig;
        $this->connectionName = 'target_' . md5(json_encode($connectionConfig) . microtime());
        Config::set("database.connections.{$this->connectionName}", $this->buildLaravelConnectionArray($connectionConfig));
    }

    public function __destruct()
    {
        try {
            DB::purge($this->connectionName);
        } catch (\Throwable) {
            // best-effort cleanup only
        }
    }

    /** @return array<string,mixed> a valid Laravel database connection config array */
    abstract protected function buildLaravelConnectionArray(array $config): array;

    protected function connection()
    {
        return DB::connection($this->connectionName);
    }

    protected function schema()
    {
        return Schema::connection($this->connectionName);
    }

    public function testConnection(): array
    {
        try {
            $this->connection()->select($this->pingQuery());
            return [
                'success' => true,
                'message' => 'الاتصال ناجح',
                'message_key' => 'connection.test_success',
                'details' => $this->getConnectionInfo(),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'details' => [],
            ];
        }
    }

    protected function pingQuery(): string
    {
        return 'SELECT 1';
    }

    public function getConnectionInfo(): array
    {
        $safe = $this->connectionConfig;
        unset($safe['password']);
        return $safe;
    }

    public function getDatabases(): array
    {
        // Most connectors here are scoped to a single configured database;
        // subclasses may override for servers where listing is meaningful.
        return array_filter([$this->connectionConfig['database'] ?? null]);
    }

    public function getSchemas(?string $database = null): array
    {
        return [];
    }

    public function getTables(?string $schema = null): array
    {
        return array_map(fn ($t) => $t['name'], $this->schema()->getTables());
    }

    public function getViews(?string $schema = null): array
    {
        return array_map(fn ($v) => $v['name'], $this->schema()->getViews());
    }

    public function getFields(string $table, ?string $schema = null): array
    {
        $columns = $this->schema()->getColumns($table);
        return array_map(fn ($c) => [
            'name' => $c['name'],
            'type' => $c['type'],
            'nullable' => $c['nullable'],
            'default' => $c['default'],
        ], $columns);
    }

    public function getPrimaryKeys(string $table, ?string $schema = null): array
    {
        $indexes = $this->schema()->getIndexes($table);
        foreach ($indexes as $index) {
            if ($index['primary'] ?? false) {
                return $index['columns'];
            }
        }
        return [];
    }

    public function getForeignKeys(string $table, ?string $schema = null): array
    {
        $foreignKeys = $this->schema()->getForeignKeys($table);
        return array_map(fn ($fk) => [
            'column' => $fk['columns'][0] ?? null,
            'references_table' => $fk['foreign_table'],
            'references_column' => $fk['foreign_columns'][0] ?? null,
        ], $foreignKeys);
    }

    public function getIndexes(string $table, ?string $schema = null): array
    {
        $indexes = $this->schema()->getIndexes($table);
        return array_map(fn ($i) => [
            'name' => $i['name'],
            'columns' => $i['columns'],
            'unique' => $i['unique'],
        ], $indexes);
    }

    public function countTableRecords(string $table, ?string $schema = null): ?int
    {
        try {
            return $this->countRecords($table, $schema);
        } catch (\Throwable) {
            return null;
        }
    }

    public function countRecords(string $table, ?string $schema = null): int
    {
        return (int) $this->connection()->table($table)->count();
    }

    public function runReadOnlyQuery(string $sql, int $maxRows = 50): array
    {
        $sql = trim($sql);
        $sql = preg_replace('/;\s*$/', '', $sql) ?? $sql;

        if (! preg_match('/^SELECT\b/i', $sql)) {
            throw new \RuntimeException('Only SELECT statements are allowed.');
        }

        if (str_contains($sql, ';') || preg_match('/--|\/\*|\*\//', $sql)) {
            throw new \RuntimeException('Multiple SQL statements or comments are not allowed.');
        }

        if (preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|TRUNCATE|REPLACE|MERGE|GRANT|REVOKE|CALL|EXEC|EXECUTE|PRAGMA|ATTACH|DETACH|VACUUM)\b/i', $sql)) {
            throw new \RuntimeException('Unsafe SQL operation rejected.');
        }

        $rows = $this->connection()->select($sql);

        return array_map(
            static fn ($row) => (array) $row,
            array_slice($rows, 0, max(1, min($maxRows, 100)))
        );
    }

    public function getTableRelationships(string $table, ?string $schema = null): array
    {
        return $this->getForeignKeys($table, $schema);
    }

    public function findExistingRecord(string $table, array $matchColumns, ?string $schema = null): ?array
    {
        $query = $this->connection()->table($table);
        foreach ($matchColumns as $column => $value) {
            $query->where($column, $value);
        }
        $row = $query->first();
        return $row ? (array) $row : null;
    }

    public function queryRecords(string $table, array $where, array $select = [], int $limit = 20, ?string $schema = null): array
    {
        $query = $this->connection()->table($table);

        if (! empty($select)) {
            $query->select($select);
        }

        foreach ($where as $condition) {
            $field = $condition['field'];
            $op = $condition['op'];
            $value = $condition['value'];

            if ($op === 'like') {
                $query->where($field, 'like', '%' . $value . '%');
            } else {
                $query->where($field, $op, $value);
            }
        }

        return $query->limit($limit)->get()->map(fn ($row) => (array) $row)->all();
    }

    public function previewInsert(string $table, array $data, ?string $schema = null): array
    {
        return [
            'action' => 'insert',
            'table' => $table,
            'data' => $data,
        ];
    }

    public function previewUpdate(string $table, array $data, array $matchColumns, ?string $schema = null): array
    {
        $existing = $this->findExistingRecord($table, $matchColumns, $schema);
        return [
            'action' => 'update',
            'table' => $table,
            'match' => $matchColumns,
            'before' => $existing,
            'after' => $data,
        ];
    }

    public function insertRecord(string $table, array $data, ?string $schema = null): array
    {
        $id = $this->connection()->table($table)->insertGetId($data);
        return ['id' => $id] + $data;
    }

    public function updateRecord(string $table, array $data, array $matchColumns, ?string $schema = null): array
    {
        $existing = $this->findExistingRecord($table, $matchColumns, $schema);
        if ($existing === null) {
            throw new RuntimeException('لم يتم العثور على السجل المطلوب تحديثه');
        }

        $changes = [];
        foreach ($data as $field => $value) {
            if ($value === null || trim((string) $value) === '') {
                continue;
            }
            if (! array_key_exists($field, $existing)) {
                $changes[$field] = $value;
                continue;
            }
            $current = $existing[$field];
            if ($current === null || trim((string) $current) === '') {
                $changes[$field] = $value;
            }
        }

        if (empty($changes)) {
            return ['affected' => 0];
        }

        $query = $this->connection()->table($table);
        foreach ($matchColumns as $column => $value) {
            $query->where($column, $value);
        }
        $affected = $query->update($changes);

        return ['affected' => $affected] + $changes;
    }

    public function beginTransaction(): void
    {
        $this->connection()->beginTransaction();
    }

    public function commit(): void
    {
        $this->connection()->commit();
    }

    public function rollback(): void
    {
        $this->connection()->rollBack();
    }

    public function capabilities(): array
    {
        return [
            'read' => true,
            'insert' => true,
            'update' => true,
            'transactions' => true,
            'schema_discovery' => true,
            'rollback_support' => true,
        ];
    }
}

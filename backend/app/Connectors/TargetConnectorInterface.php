<?php

namespace App\Connectors;

/**
 * Every target system (whatever its underlying technology) is accessed
 * exclusively through this contract. The rest of the application (Excel
 * import engine, AI mapping service, controllers) must never depend on a
 * concrete database driver or API client directly -- only on this
 * interface. This is what lets new target types be added later without
 * touching the import engine.
 */
interface TargetConnectorInterface
{
    /**
     * Attempt to connect and run the minimal possible read-only check.
     * Must never write business data. Returns a structured result, e.g.:
     * ['success' => bool, 'message' => string, 'details' => array]
     */
    public function testConnection(): array;

    /** Static info about what/where this connector is pointed at (no secrets). */
    public function getConnectionInfo(): array;

    /** @return string[] database names visible to these credentials */
    public function getDatabases(): array;

    /** @return string[] schema names (empty array if the backend has no schema concept) */
    public function getSchemas(?string $database = null): array;

    /** @return string[] table names */
    public function getTables(?string $schema = null): array;

    /** @return string[] view names */
    public function getViews(?string $schema = null): array;

    /**
     * @return array<int, array{name:string,type:string,nullable:bool,default:mixed}>
     */
    public function getFields(string $table, ?string $schema = null): array;

    /** @return string[] primary key column names */
    public function getPrimaryKeys(string $table, ?string $schema = null): array;

    /**
     * @return array<int, array{column:string,references_table:string,references_column:string}>
     */
    public function getForeignKeys(string $table, ?string $schema = null): array;

    /**
     * @return array<int, array{name:string,columns:string[],unique:bool}>
     */
    public function getIndexes(string $table, ?string $schema = null): array;

    /**
     * @return array<int, array{column:string,references_table:string,references_column:string}>
     */
    public function getTableRelationships(string $table, ?string $schema = null): array;

    /**
     * Look up an existing record by a set of match column => value pairs.
     * Returns the matching row (associative array) or null. Must never
     * guess: an ambiguous (>1 row) match is the caller's responsibility to
     * handle, this method returns the first match plus a total count hint.
     */
    public function findExistingRecord(string $table, array $matchColumns, ?string $schema = null): ?array;

    /**
     * Read-only, filtered row lookup used by the natural-language "ask
     * about your data" feature. The caller (QueryController) is solely
     * responsible for validating $table/$select/$where against the real
     * schema before calling this -- this method trusts its inputs and
     * simply builds the query, it does not re-validate field names.
     *
     * @param array<int, array{field:string, op:string, value:mixed}> $where
     * @param string[] $select
     * @return array<int, array<string, mixed>>
     */
    public function queryRecords(string $table, array $where, array $select = [], int $limit = 20, ?string $schema = null): array;

    /** Return the exact number of rows in a table. Read-only. */
    public function countRecords(string $table, ?string $schema = null): int;

    /**
     * Execute a pre-validated, single SELECT statement. Implementations MUST
     * reject writes and cap returned rows. Used only by the full-schema AI chat.
     *
     * @return array<int, array<string,mixed>>
     */
    public function runReadOnlyQuery(string $sql, int $maxRows = 50): array;

    /** Build a human-reviewable preview of what an insert would do. No write occurs. */
    public function previewInsert(string $table, array $data, ?string $schema = null): array;

    /** Build a human-reviewable preview of what an update would do. No write occurs. */
    public function previewUpdate(string $table, array $data, array $matchColumns, ?string $schema = null): array;

    /** Actually perform the insert. Must be called within a transaction by the caller. */
    public function insertRecord(string $table, array $data, ?string $schema = null): array;

    /** Actually perform the update. Must be called within a transaction by the caller. */
    public function updateRecord(string $table, array $data, array $matchColumns, ?string $schema = null): array;

    public function beginTransaction(): void;

    public function commit(): void;

    public function rollback(): void;

    /**
     * @return array{read:bool,insert:bool,update:bool,transactions:bool,schema_discovery:bool,rollback_support:bool}
     */
    public function capabilities(): array;
}

<?php

namespace App\AI;

/**
 * Any AI provider used for mapping suggestions must implement this.
 * The mapping/import engine (built in a later milestone) will depend only
 * on this interface, never on a concrete provider -- so swapping Gemini
 * for Anthropic/OpenAI later means adding one new class, nothing else
 * changes. No implementation of this interface may execute a database
 * write; it only ever returns structured suggestions for a human to
 * review.
 */
interface AIProviderInterface
{
    public function isAvailable(): bool;

    /**
     * @param string[] $sourceColumns Excel/CSV header names
     * @param array<int, array{name:string,type:string,nullable:bool}> $targetFields
     * @param array<int, array<string, mixed>> $sampleRows first few data rows keyed by header
     * @return array{
     *   mappings: array<int, array{excel_column:string,target_field:?string,confidence:float,reason:string,transformation:?string}>,
     *   split_suggestions: array<int, array{excel_column:string,target_fields:string[],delimiter:?string,confidence:float,reason:string}>
     * }
     */
    public function suggestColumnMapping(array $sourceColumns, array $targetFields, array $sampleRows = []): array;

    /**
     * Picks the best-matching table out of every table in the schema for
     * a set of spreadsheet columns, in a single call -- callers must
     * never loop this per-table themselves, and must still independently
     * validate the returned table/field names against the real schema.
     *
     * @param string[] $sourceColumns
     * @param array<string, array<int, array{name:string,type:string}>> $schema table name => field list
     * @return array{table:?string, mappings: array<int, array{excel_column:string,target_field:?string,confidence:float,reason:string,transformation:?string}>}|array{}
     */
    public function suggestTargetTable(array $sourceColumns, array $schema): array;

    /**
     * Turns a natural-language instruction about the current column
     * mapping (reassign a column, or split one column across several
     * fields) into a structured edit intent -- never applied by this
     * method. The caller MUST independently validate excel_column and
     * every target_fields entry against the real headers/schema.
     *
     * @param string[] $excelColumns
     * @param array<int, array{name:string,type:string}> $targetFields
     * @return array{action:string, excel_column:?string, target_fields:string[], delimiter:?string, positions:?array<int>, explanation:?string, confidence:?float}|array{}
     */
    public function interpretMappingEdit(string $command, array $excelColumns, array $targetFields): array;

    /**
     * Turns a natural-language question into a structured, read-only query
     * intent -- never raw SQL, never executed by this method or by the
     * provider itself. The caller MUST independently validate every table
     * and field name in the returned intent against the real schema
     * before running anything; this method only ever proposes.
     *
     * @param array<string, array<int, array{name:string,type:string}>> $schema table name => field list
     * @return array{table:?string, select:string[], where:array<int,array{field:string,op:string,value:mixed}>, limit:?int}|array{}
     */
    public function interpretQuestion(string $question, array $schema): array;
}

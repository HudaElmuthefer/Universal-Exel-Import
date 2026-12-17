<?php

namespace App\Http\Controllers\Api;

use App\AI\GeminiProvider;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TargetSystem;
use App\Services\ConnectorFactory;
use App\Services\Import\ArabicTextNormalizer;
use App\Services\Import\DataQualityService;
use App\Services\Import\ImportDuplicateService;
use App\Services\Mapping\ArabicNameSplitService;
use App\Services\Mapping\ColumnMatchingService;
use App\Services\Mapping\MappingCommandParserService;
use App\Services\Mapping\TableDescriptionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ImportController extends Controller
{
    public function suggestTable(Request $request, ColumnMatchingService $matcher, GeminiProvider $gemini, TableDescriptionService $tableDescriptions)
    {
        $validated = $request->validate([
            'target_system_id' => ['required', 'exists:target_systems,id'],
            'stored_path' => ['required', 'string'],
            'sheet_name' => ['nullable', 'string'],
            'sheet_index' => ['nullable', 'integer', 'min:0'],
            'header_row' => ['required', 'integer'],
            'headers' => ['nullable', 'array'],
            'headers.*' => ['nullable'],
        ]);

        $connector = $this->connectorFor($validated['target_system_id']);
        if (! empty($validated['headers'])) {
            $headers = array_values(array_filter(
                $validated['headers'],
                fn ($h) => $h !== null && trim((string) $h) !== ''
            ));
        } else {
            $headers = $this->readHeaders(
                $validated['stored_path'],
                $validated['sheet_name'] ?? '',
                $validated['header_row'],
                $validated['sheet_index'] ?? null
            );
            $headers = array_values(array_filter($headers, fn ($h) => $h !== null && trim((string) $h) !== ''));
        }

        $fieldsByTable = [];
        $schema = [];
        foreach ($connector->getTables() as $table) {
            $fields = $connector->getFields($table);
            if (empty($fields)) {
                continue;
            }
            $fieldsByTable[$table] = $fields;
            $schema[$table] = array_map(fn ($f) => ['name' => $f['name'], 'type' => $f['type']], $fields);
        }

        $usedAi = false;
        $aiBestTable = null;
        $aiMappings = [];
        $aiAttempted = $gemini->isAvailable() && ! empty($headers) && ! empty($schema);
        if ($aiAttempted) {
            $intent = $gemini->suggestTargetTable($headers, $schema);
            $candidateTable = $intent['table'] ?? null;
            if ($candidateTable && isset($fieldsByTable[$candidateTable]) && ! empty($intent['mappings'])) {
                $usedAi = true;
                $aiBestTable = $candidateTable;
                $aiMappings = $intent['mappings'];
            }
        }

        $aiStatus = match (true) {
            $usedAi => 'used',
            $aiAttempted => 'failed',
            $gemini->isAvailable() => 'unavailable',
            default => 'unavailable',
        };

        $candidates = [];
        foreach ($fieldsByTable as $table => $fields) {
            $mappings = $table === $aiBestTable ? $aiMappings : $matcher->suggest($headers, $fields);

            $matchedCount = 0;
            $confidenceSum = 0.0;
            foreach ($mappings as $mapping) {
                if (($mapping['target_field'] ?? null) !== null) {
                    $matchedCount++;
                    $confidenceSum += $mapping['confidence'] ?? 0;
                }
            }

            $coverage = empty($headers) ? 0.0 : $matchedCount / count($headers);
            $avgConfidence = $matchedCount > 0 ? $confidenceSum / $matchedCount : 0.0;
            $rowCount = method_exists($connector, 'countTableRecords')
                ? $connector->countTableRecords($table)
                : null;

            $candidates[] = [
                'table' => $table,
                'score' => round($coverage * $avgConfidence, 4),
                'matched_columns' => $matchedCount,
                'total_columns' => count($headers),
                'description' => $tableDescriptions->describe($table, $fields, $rowCount),
                'row_count' => $rowCount,
                'field_count' => count($fields),
            ];
        }

        usort($candidates, fn ($a, $b) => $b['score'] <=> $a['score']);
        $candidates = array_slice($candidates, 0, 5);

        $bestTable = null;
        if (! empty($candidates)) {
            $top = $candidates[0];
            $runnerUp = $candidates[1] ?? null;
            $clearWinner = $runnerUp === null || ($top['score'] - $runnerUp['score']) >= 0.15;
            if ($top['score'] >= 0.5 && $clearWinner) {
                $bestTable = $top['table'];
            }
        }

        return response()->json([
            'suggestions' => $candidates,
            'best_table' => $bestTable,
            'source' => $usedAi ? 'ai' : 'deterministic',
            'ai_status' => $aiStatus,
        ]);
    }

    public function proposeMapping(Request $request, ColumnMatchingService $matcher, GeminiProvider $gemini)
    {
        $validated = $request->validate([
            'target_system_id' => ['required', 'exists:target_systems,id'],
            'table' => ['required', 'string'],
            'stored_path' => ['required', 'string'],
            'sheet_name' => ['nullable', 'string'],
            'sheet_index' => ['nullable', 'integer', 'min:0'],
            'header_row' => ['required', 'integer'],
            'headers' => ['nullable', 'array'],
            'headers.*' => ['nullable'],
        ]);

        $connector = $this->connectorFor($validated['target_system_id']);
        $targetFields = $connector->getFields($validated['table']);
        $primaryKeys = $connector->getPrimaryKeys($validated['table']);
        if (! empty($validated['headers'])) {
            $headers = array_values(array_filter(
                $validated['headers'],
                fn ($h) => $h !== null && trim((string) $h) !== ''
            ));
        } else {
            $headers = $this->readHeaders(
                $validated['stored_path'],
                $validated['sheet_name'] ?? '',
                $validated['header_row'],
                $validated['sheet_index'] ?? null
            );
            $headers = array_values(array_filter($headers, fn ($h) => $h !== null && trim((string) $h) !== ''));
        }

        $sampleRows = array_slice(
            $this->readDataRows(
                $validated['stored_path'],
                $validated['sheet_name'] ?? '',
                $validated['header_row'],
                $validated['sheet_index'] ?? null
            ),
            0,
            5
        );
        $targetFieldNames = array_column($targetFields, 'name');

        $mappings = [];
        $splitSuggestions = [];
        $source = 'deterministic';
        $aiAttempted = $gemini->isAvailable() && ! empty($headers);
        $aiFailureReason = null;

        if ($aiAttempted) {
            $aiResult = $gemini->suggestColumnMapping($headers, $targetFields, $sampleRows);
            $mappings = $aiResult['mappings'] ?? [];
            $splitSuggestions = $this->validateSplitSuggestions(
                $aiResult['split_suggestions'] ?? [],
                $headers,
                $targetFieldNames
            );
            if (! empty($mappings)) {
                $source = 'ai';
                $mappings = $this->mergeMappingGaps($mappings, $matcher->suggest($headers, $targetFields, $sampleRows));
            } else {
                $aiFailureReason = $gemini->getLastFailureReason();
            }
        }

        if (empty($mappings)) {
            $mappings = $matcher->suggest($headers, $targetFields, $sampleRows);
        }

        $aiStatus = match (true) {
            $source === 'ai' => 'used',
            $aiAttempted => 'failed',
            default => 'unavailable',
        };

        return response()->json([
            'mappings' => $mappings,
            'split_suggestions' => $splitSuggestions,
            'target_fields' => $targetFields,
            'primary_keys' => $primaryKeys,
            'source' => $source,
            'ai_status' => $aiStatus,
            'ai_failure_reason' => $aiFailureReason,
        ]);
    }

    public function interpretMappingEdit(Request $request, GeminiProvider $gemini, MappingCommandParserService $commandParser)
    {
        $validated = $request->validate([
            'target_system_id' => ['required', 'exists:target_systems,id'],
            'table' => ['required', 'string'],
            'excel_columns' => ['required', 'array'],
            'command' => ['required', 'string', 'max:500'],
            'selected_choice' => ['nullable', 'string', 'max:200'],
            'disambiguation' => ['nullable', 'array'],
            'disambiguation.excel_column' => ['nullable', 'string'],
            'disambiguation.ambiguous_kind' => ['nullable', 'string'],
            'disambiguation.choices' => ['nullable', 'array'],
            'disambiguation.pending_target_field' => ['nullable', 'string'],
            'context' => ['nullable', 'array'],
            'context.last_excel_column' => ['nullable', 'string'],
            'context.pending_split' => ['nullable', 'boolean'],
        ]);

        $connector = $this->connectorFor($validated['target_system_id']);
        $targetFields = $connector->getFields($validated['table']);
        $targetFieldNames = array_column($targetFields, 'name');
        $excelColumns = array_values(array_filter(
            $validated['excel_columns'],
            fn ($c) => $c !== null && trim((string) $c) !== ''
        ));

        if (! empty($validated['selected_choice']) && ! empty($validated['disambiguation'])) {
            $intent = $commandParser->completeDisambiguation([
                'excel_column' => $validated['disambiguation']['excel_column'] ?? null,
                'ambiguous_kind' => $validated['disambiguation']['ambiguous_kind'] ?? 'target_field',
                'choices' => $validated['disambiguation']['choices'] ?? [],
                'pending_target_field' => $validated['disambiguation']['pending_target_field'] ?? null,
                'selected_choice' => $validated['selected_choice'],
            ]);
            if ($this->isValidMappingIntent($intent, $excelColumns, $targetFieldNames)) {
                return response()->json([
                    'action' => 'reassign',
                    'excel_column' => $intent['excel_column'],
                    'target_fields' => array_values(array_intersect($intent['target_fields'], $targetFieldNames)),
                    'delimiter' => null,
                    'positions' => null,
                    'explanation' => null,
                    'confidence' => (float) ($intent['confidence'] ?? 0.95),
                    'source' => 'deterministic',
                ]);
            }
        }

        $chatContext = [
            'last_excel_column' => $validated['context']['last_excel_column'] ?? null,
            'pending_split' => (bool) ($validated['context']['pending_split'] ?? false),
        ];

        $intent = $commandParser->parse($validated['command'], $excelColumns, $targetFields, $chatContext);
        $source = 'deterministic';

        if (
            ! $this->isValidBatchMappingIntent($intent, $excelColumns, $targetFieldNames)
            && ! $this->isValidPendingSplitIntent($intent, $excelColumns)
            && ! $this->isValidAmbiguousIntent($intent, $excelColumns, $targetFieldNames)
            && ! $this->isValidMappingIntent($intent, $excelColumns, $targetFieldNames)
            && $gemini->isAvailable()
        ) {
            $aiIntent = $gemini->interpretMappingEdit($validated['command'], $excelColumns, $targetFields);
            if ($this->isValidMappingIntent($aiIntent, $excelColumns, $targetFieldNames)) {
                $intent = $aiIntent;
                $source = 'ai';
            } elseif ($intent === null) {
                $intent = $aiIntent;
            }
        }

        if ($this->isValidBatchMappingIntent($intent, $excelColumns, $targetFieldNames)) {
            return response()->json([
                'action' => 'batch_reassign',
                'excel_column' => null,
                'target_fields' => [],
                'delimiter' => null,
                'positions' => null,
                'explanation' => null,
                'confidence' => (float) ($intent['confidence'] ?? 0.85),
                'source' => $source,
                'batch_mappings' => $intent['batch_mappings'],
                'context_update' => $intent['context_update'] ?? null,
            ]);
        }

        if ($this->isValidPendingSplitIntent($intent, $excelColumns)) {
            return response()->json([
                'action' => 'pending_split',
                'excel_column' => $intent['excel_column'],
                'target_fields' => [],
                'delimiter' => null,
                'positions' => null,
                'explanation' => $intent['explanation'] ?? null,
                'confidence' => (float) ($intent['confidence'] ?? 0.8),
                'source' => $source,
                'context_update' => $intent['context_update'] ?? [
                    'last_excel_column' => $intent['excel_column'],
                    'pending_split' => true,
                ],
            ]);
        }

        if ($this->isValidAmbiguousIntent($intent, $excelColumns, $targetFieldNames)) {
            return response()->json([
                'action' => 'ambiguous',
                'ambiguous_kind' => $intent['ambiguous_kind'],
                'excel_column' => $intent['excel_column'] ?? null,
                'target_fields' => array_values(array_intersect($intent['target_fields'] ?? [], $targetFieldNames)),
                'choices' => array_values($intent['choices'] ?? []),
                'pending_target_field' => $intent['pending_target_field'] ?? null,
                'delimiter' => null,
                'positions' => null,
                'explanation' => $intent['explanation'] ?? null,
                'confidence' => (float) ($intent['confidence'] ?? 0.85),
                'source' => $source,
                'context_update' => $intent['context_update'] ?? null,
            ]);
        }

        if (! $this->isValidMappingIntent($intent, $excelColumns, $targetFieldNames)) {
            return response()->json([
                'action' => 'unknown',
                'excel_column' => $intent['excel_column'] ?? null,
                'target_fields' => array_values(array_intersect($intent['target_fields'] ?? [], $targetFieldNames)),
                'delimiter' => $intent['delimiter'] ?? null,
                'positions' => $intent['positions'] ?? null,
                'explanation' => $intent['explanation'] ?? null,
                'confidence' => 0,
                'source' => $source,
                'context_update' => $intent['context_update'] ?? null,
            ]);
        }

        $action = $intent['action'];
        $excelColumn = $intent['excel_column'];
        $validFields = array_values(array_intersect($intent['target_fields'], $targetFieldNames));

        return response()->json([
            'action' => $action,
            'excel_column' => $excelColumn,
            'target_fields' => $validFields,
            'delimiter' => $intent['delimiter'] ?? null,
            'positions' => $intent['positions'] ?? null,
            'explanation' => $intent['explanation'] ?? null,
            'confidence' => (float) ($intent['confidence'] ?? ($source === 'ai' ? 0.85 : 0.9)),
            'source' => $source,
            'context_update' => $intent['context_update'] ?? null,
        ]);
    }

    /**
     * @param array<string, mixed>|null $intent
     * @param string[] $excelColumns
     */
    private function isValidPendingSplitIntent(?array $intent, array $excelColumns): bool
    {
        if ($intent === null || ($intent['action'] ?? '') !== 'pending_split') {
            return false;
        }

        $column = $intent['excel_column'] ?? null;

        return $column !== null && in_array($column, $excelColumns, true);
    }

    /**
     * @param array<string, mixed>|null $intent
     * @param string[] $excelColumns
     * @param string[] $targetFieldNames
     */
    private function isValidMappingIntent(?array $intent, array $excelColumns, array $targetFieldNames): bool
    {
        if ($intent === null) {
            return false;
        }

        $action = $intent['action'] ?? 'unknown';
        $excelColumn = $intent['excel_column'] ?? null;
        $requestedFields = $intent['target_fields'] ?? [];
        $validFields = array_values(array_intersect($requestedFields, $targetFieldNames));

        return in_array($action, ['reassign', 'split'], true)
            && $excelColumn !== null
            && in_array($excelColumn, $excelColumns, true)
            && ! empty($validFields)
            && count($validFields) === count($requestedFields)
            && ($action !== 'split' || count($validFields) >= 2);
    }

    /**
     * @param array<string, mixed>|null $intent
     * @param string[] $excelColumns
     * @param string[] $targetFieldNames
     */
    private function isValidBatchMappingIntent(?array $intent, array $excelColumns, array $targetFieldNames): bool
    {
        if ($intent === null || ($intent['action'] ?? '') !== 'batch_reassign') {
            return false;
        }

        $batch = $intent['batch_mappings'] ?? [];
        if (! is_array($batch) || $batch === []) {
            return false;
        }

        $usedFields = [];
        foreach ($batch as $item) {
            $column = $item['excel_column'] ?? null;
            $field = $item['target_field'] ?? null;
            if ($column === null || $field === null) {
                return false;
            }
            if (! in_array($column, $excelColumns, true) || ! in_array($field, $targetFieldNames, true)) {
                return false;
            }
            if (in_array($field, $usedFields, true)) {
                return false;
            }
            $usedFields[] = $field;
        }

        return true;
    }

    /**
     * @param array<string, mixed>|null $intent
     * @param string[] $excelColumns
     * @param string[] $targetFieldNames
     */
    private function isValidAmbiguousIntent(?array $intent, array $excelColumns, array $targetFieldNames): bool
    {
        if ($intent === null || ($intent['action'] ?? '') !== 'ambiguous') {
            return false;
        }

        $choices = $intent['choices'] ?? [];
        if (! is_array($choices) || count($choices) < 2) {
            return false;
        }

        $kind = $intent['ambiguous_kind'] ?? 'target_field';
        if ($kind === 'target_field') {
            return ($intent['excel_column'] ?? null) !== null
                && in_array($intent['excel_column'], $excelColumns, true);
        }

        if ($kind === 'excel_column') {
            return ($intent['pending_target_field'] ?? null) !== null
                && in_array($intent['pending_target_field'], $targetFieldNames, true);
        }

        return false;
    }

    /**
     * @param array<int, array{excel_column:string,target_field:?string,confidence:float,reason:string,transformation:?string}> $primary
     * @param array<int, array{excel_column:string,target_field:?string,confidence:float,reason:string,transformation:?string}> $fallback
     * @return array<int, array{excel_column:string,target_field:?string,confidence:float,reason:string,transformation:?string}>
     */
    private function mergeMappingGaps(array $primary, array $fallback): array
    {
        $byColumn = [];
        foreach ($primary as $mapping) {
            $byColumn[$mapping['excel_column']] = $mapping;
        }
        foreach ($fallback as $mapping) {
            $column = $mapping['excel_column'];
            $existing = $byColumn[$column] ?? null;
            if (($existing['target_field'] ?? null) === null && ($mapping['target_field'] ?? null) !== null) {
                $byColumn[$column] = $mapping;
            }
        }

        return array_values($byColumn);
    }

    public function preview(Request $request, DataQualityService $quality)
    {
        $validated = $this->validatePreviewInput($request);
        [$rows, $connector, $primaryKeys, $allFields] = $this->buildRows($validated, [], $quality);

        $summary = [
            'new' => 0, 'duplicate' => 0, 'error' => 0, 'quality_warning' => 0,
            'merge' => 0, 'conflict' => 0, 'needs_decision' => 0,
        ];
        foreach ($rows as $row) {
            $key = $row['status'];
            if (! isset($summary[$key])) {
                $summary[$key] = 0;
            }
            $summary[$key]++;
        }

        return response()->json([
            'rows' => $rows,
            'summary' => $summary,
            'primary_keys' => $primaryKeys,
            'target_fields' => array_map(fn ($f) => [
                'name' => $f['name'],
                'type' => $f['type'],
                'nullable' => $f['nullable'],
                'default' => $f['default'] ?? null,
            ], $allFields),
        ]);
    }

    public function execute(Request $request, DataQualityService $quality)
    {
        $validated = $this->validatePreviewInput($request);
        $request->validate([
            'confirm' => ['required', 'accepted'],
            'selected_rows' => ['nullable', 'array'],
            'selected_rows.*' => ['integer'],
            'approved_cleanups' => ['nullable', 'array'],
            'approved_cleanups.*.row_index' => ['required', 'integer'],
            'approved_cleanups.*.field' => ['required', 'string'],
            'approved_cleanups.*.value' => ['required', 'string'],
            // Per-row choice for a 'conflict' or 'needs_decision' row: skip
            // it, create a brand-new record anyway, or complete one specific
            // matching record (merge_target must equal one of that row's
            // match_candidates[].match_key -- validated below, not trusted
            // blindly from the client).
            'row_decisions' => ['nullable', 'array'],
            'row_decisions.*.row_index' => ['required', 'integer'],
            'row_decisions.*.action' => ['required', 'in:skip,create_new,merge'],
            'row_decisions.*.merge_target' => ['nullable', 'array'],
        ]);
        $selectedRows = $request->input('selected_rows');
        $selectedRows = is_array($selectedRows) ? array_flip($selectedRows) : null;

        $cleanups = $this->indexCleanups($request->input('approved_cleanups', []));
        $rowDecisions = $this->indexRowDecisions($request->input('row_decisions', []));

        [$rows, $connector, $primaryKeys] = $this->buildRows($validated, $cleanups, $quality);

        $created = 0;
        $updated = 0;
        $failed = 0;
        $skippedUnselected = 0;
        $skippedDuplicates = 0;
        $skippedConflicts = 0;
        $errors = [];
        /** @var array<int, array{row_index:int, match_key:array<string,string>, fields:array<string,string>}> */
        $fieldChanges = []; // field-level merge audit trail, written once the transaction commits

        $connector->beginTransaction();
        try {
            foreach ($rows as $row) {
                if ($row['status'] === 'error') {
                    $failed++;
                    $errors[] = ['row_index' => $row['row_index'], 'message' => implode('; ', $row['errors'])];
                    continue;
                }
                if ($row['status'] === 'duplicate') {
                    $skippedDuplicates++;
                    continue;
                }

                if (in_array($row['status'], ['conflict', 'needs_decision'], true)) {
                    $decision = $rowDecisions[$row['row_index']] ?? ['action' => 'skip'];

                    if ($decision['action'] === 'skip') {
                        $skippedConflicts++;
                        continue;
                    }

                    if ($decision['action'] === 'create_new') {
                        try {
                            $insertData = array_filter(
                                $row['mapped_fields'],
                                fn ($value) => $value !== null && trim((string) $value) !== ''
                            );
                            $connector->insertRecord($validated['table'], $insertData);
                            $created++;
                        } catch (\Throwable $e) {
                            $failed++;
                            $errors[] = ['row_index' => $row['row_index'], 'message' => $e->getMessage()];
                        }
                        continue;
                    }

                    // action === 'merge'
                    $candidate = $this->findCandidateByMatchKey($row['match_candidates'] ?? [], $decision['merge_target'] ?? null);
                    if ($candidate === null) {
                        $failed++;
                        $errors[] = ['row_index' => $row['row_index'], 'message' => 'الهدف المختار للإكمال غير صالح لهذا الصف'];
                        continue;
                    }
                    try {
                        $updateData = array_filter(
                            $row['mapped_fields'],
                            fn ($value) => $value !== null && trim((string) $value) !== ''
                        );
                        $result = $connector->updateRecord($validated['table'], $updateData, $candidate['match_key']);
                        if (($result['affected'] ?? 0) > 0) {
                            $updated++;
                            $fieldChanges[] = [
                                'row_index' => $row['row_index'],
                                'match_key' => $candidate['match_key'],
                                'fields' => array_diff_key($result, ['affected' => null]),
                            ];
                        } else {
                            $skippedDuplicates++;
                        }
                    } catch (\Throwable $e) {
                        $failed++;
                        $errors[] = ['row_index' => $row['row_index'], 'message' => $e->getMessage()];
                    }
                    continue;
                }

                if (! in_array($row['status'], ['new', 'quality_warning', 'merge'], true)) {
                    continue;
                }
                if ($selectedRows !== null && ! isset($selectedRows[$row['row_index']])) {
                    $skippedUnselected++;
                    continue;
                }

                if ($row['status'] === 'merge') {
                    $lookupColumns = $row['lookup_columns'] ?? [];
                    $updateFields = $row['update_fields'] ?? [];
                    if (empty($lookupColumns) || empty($updateFields)) {
                        $skippedDuplicates++;
                        continue;
                    }
                    try {
                        $result = $connector->updateRecord($validated['table'], $updateFields, $lookupColumns);
                        if (($result['affected'] ?? 0) > 0) {
                            $updated++;
                            $fieldChanges[] = [
                                'row_index' => $row['row_index'],
                                'match_key' => $lookupColumns,
                                'fields' => array_diff_key($result, ['affected' => null]),
                            ];
                        } else {
                            $skippedDuplicates++;
                        }
                    } catch (\Throwable $e) {
                        $failed++;
                        $errors[] = ['row_index' => $row['row_index'], 'message' => $e->getMessage()];
                    }
                    continue;
                }

                $lookupColumns = $row['lookup_columns'] ?? [];
                if (! empty($lookupColumns)) {
                    $existing = $connector->findExistingRecord($validated['table'], $lookupColumns);
                    if ($existing !== null) {
                        $skippedDuplicates++;
                        continue;
                    }
                }

                try {
                    $insertData = array_filter(
                        $row['mapped_fields'],
                        fn ($value) => $value !== null && trim((string) $value) !== ''
                    );
                    $connector->insertRecord($validated['table'], $insertData);
                    $created++;
                } catch (\Throwable $e) {
                    $failed++;
                    $errors[] = ['row_index' => $row['row_index'], 'message' => $e->getMessage()];
                }
            }
            $connector->commit();
        } catch (\Throwable $e) {
            $connector->rollback();
            return response()->json([
                'message' => 'فشل الاستيراد وتم التراجع الكامل: ' . $e->getMessage(),
                'message_key' => 'import.rollback_failed',
                'message_params' => ['error' => $e->getMessage()],
            ], 500);
        }

        foreach ($fieldChanges as $change) {
            AuditLog::create([
                'user_id' => $request->user()->id,
                'target_system_id' => $validated['target_system_id'],
                'action' => 'import.row_merged',
                'context' => [
                    'table' => $validated['table'],
                    'row_index' => $change['row_index'],
                    'match_key' => $change['match_key'],
                    'fields' => $change['fields'],
                ],
            ]);
        }

        AuditLog::create([
            'user_id' => $request->user()->id,
            'target_system_id' => $validated['target_system_id'],
            'action' => 'import.executed',
            'context' => [
                'table' => $validated['table'],
                'created' => $created,
                'updated' => $updated,
                'failed' => $failed,
                'skipped_duplicates' => $skippedDuplicates,
                'skipped_conflicts' => $skippedConflicts,
                'skipped_unselected' => $skippedUnselected,
            ],
        ]);

        $messageParams = [
            'created' => $created,
            'updated' => $updated,
            'skipped_duplicates' => $skippedDuplicates,
            'skipped_conflicts' => $skippedConflicts,
            'skipped_unselected' => $skippedUnselected,
            'failed' => $failed,
        ];
        $message = sprintf(
            'اكتمل الاستيراد: %d سجل جديد، %d سجل مُكمَّل، %d مكرَّر (لم يُستورد)، %d تعارض، %d غير مُحدَّد، %d فاشل.',
            $messageParams['created'],
            $messageParams['updated'],
            $messageParams['skipped_duplicates'],
            $messageParams['skipped_conflicts'],
            $messageParams['skipped_unselected'],
            $messageParams['failed']
        );

        return response()->json([
            'created' => $created,
            'updated' => $updated,
            'failed' => $failed,
            'skipped_duplicates' => $skippedDuplicates,
            'skipped_conflicts' => $skippedConflicts,
            'skipped_unselected' => $skippedUnselected,
            'errors' => $errors,
            'message' => $message,
            'message_key' => 'import.completed',
            'message_params' => $messageParams,
        ]);
    }

    /** @return array<string, array{action:string,merge_target:?array<string,string>}> */
    private function indexRowDecisions(array $decisions): array
    {
        $indexed = [];
        foreach ($decisions as $item) {
            $indexed[$item['row_index']] = [
                'action' => $item['action'],
                'merge_target' => $item['merge_target'] ?? null,
            ];
        }

        return $indexed;
    }

    /**
     * @param array<int, array{match_key: array<string,string>, existing_fields: ?array}> $candidates
     * @param array<string,string>|null $target
     * @return array{match_key: array<string,string>, existing_fields: ?array}|null
     */
    private function findCandidateByMatchKey(array $candidates, ?array $target): ?array
    {
        if ($target === null || $target === []) {
            return null;
        }

        foreach ($candidates as $candidate) {
            $key = $candidate['match_key'] ?? [];
            if ($key === []) {
                continue;
            }
            $diff = array_diff_assoc($key, $target) + array_diff_assoc($target, $key);
            if ($diff === []) {
                return $candidate;
            }
        }

        return null;
    }

    private function validatePreviewInput(Request $request): array
    {
        return $request->validate([
            'target_system_id' => ['required', 'exists:target_systems,id'],
            'table' => ['required', 'string'],
            'stored_path' => ['required', 'string'],
            'sheet_name' => ['nullable', 'string'],
            'sheet_index' => ['nullable', 'integer', 'min:0'],
            'header_row' => ['required', 'integer'],
            'mapping' => ['required', 'array'],
            // User-chosen identity columns from the mapping step (e.g. employee
            // number, national ID) -- tried before name matching because an
            // explicit ID is more precise than a name.
            'match_key_fields' => ['nullable', 'array'],
            'match_key_fields.*' => ['string'],
            // Target field(s) that represent the "full name" for matching.
            // More than one means the name is split across columns (e.g.
            // first/father/grandfather) -- they are joined in order.
            'name_match_fields' => ['nullable', 'array'],
            'name_match_fields.*' => ['string'],
        ]);
    }

    private function buildRows(array $validated, array $cleanups = [], ?DataQualityService $quality = null): array
    {
        $connector = $this->connectorFor($validated['target_system_id']);
        $allFields = $connector->getFields($validated['table']);
        $fieldsByName = [];
        foreach ($allFields as $field) {
            $fieldsByName[$field['name']] = $field;
        }
        $primaryKeys = $connector->getPrimaryKeys($validated['table']);
        // A primary key is reported NOT NULL by every driver (it's the row
        // identity) but is never something the Excel file is expected to
        // supply for a new row -- it's generated by the database. Excluding
        // it here is what makes inserting a brand-new record possible at all.
        $requiredFields = array_filter(
            $allFields,
            fn ($f) => ! $f['nullable'] && ! in_array($f['name'], $primaryKeys, true)
        );
        $indexes = $connector->getIndexes($validated['table']);
        $quality ??= app(DataQualityService::class);
        $duplicateService = app(ImportDuplicateService::class);
        $normalizer = app(ArabicTextNormalizer::class);

        $matchKeyFields = $validated['match_key_fields'] ?? [];
        $nameMatchFields = $duplicateService->detectNameMatchFields(
            array_keys($fieldsByName),
            $validated['name_match_fields'] ?? []
        );
        // Name matching needs a primary key to safely target the UPDATE later
        // (never the name itself -- two different people can share a name).
        // Without one we simply don't offer it; the row falls back to 'new'.
        $nameMatchFields = ! empty($primaryKeys) ? $nameMatchFields : [];
        $nameSnapshot = null; // lazily built: normalized full name -> candidate rows

        $dataRows = $this->readDataRows(
            $validated['stored_path'],
            $validated['sheet_name'] ?? '',
            $validated['header_row'],
            $validated['sheet_index'] ?? null
        );
        $mapping = array_filter($validated['mapping']);

        $rows = [];
        $seenLookupRows = [];
        foreach ($dataRows as $index => $sourceRow) {
            $mappedFields = [];
            foreach ($mapping as $excelColumn => $rule) {
                $sourceValue = $sourceRow[$excelColumn] ?? null;

                if (is_array($rule) && isset($rule['fields'])) {
                    $parts = $this->splitValue((string) $sourceValue, $rule);
                    foreach ($rule['fields'] as $i => $targetField) {
                        $mappedFields[$targetField] = $parts[$i] ?? null;
                    }
                } else {
                    $mappedFields[$rule] = $sourceValue;
                }
            }

            foreach ($cleanups[$index] ?? [] as $fieldName => $cleanValue) {
                if (array_key_exists($fieldName, $mappedFields)) {
                    $mappedFields[$fieldName] = $cleanValue;
                }
            }

            $qualityWarnings = [];
            foreach ($mappedFields as $fieldName => $fieldValue) {
                if ($fieldValue === null || $fieldValue === '') {
                    continue;
                }
                $fieldType = $fieldsByName[$fieldName]['type'] ?? null;
                $issue = $quality->analyzeField($fieldName, (string) $fieldValue, $fieldType);
                if ($issue !== null) {
                    $qualityWarnings[] = $issue;
                }
            }

            $errors = [];
            $errorKeys = [];
            foreach ($requiredFields as $field) {
                $value = $mappedFields[$field['name']] ?? null;
                if ($value === null || $value === '') {
                    $errors[] = "الحقل الإلزامي '{$field['name']}' فارغ";
                    $errorKeys[] = ['key' => 'import.required_field_empty', 'params' => ['field' => $field['name']]];
                }
            }

            $status = 'new';
            $existingSummary = null;
            $lookupColumns = [];
            $updateFields = [];
            $matchedBy = null; // 'match_key' | 'identifier' | 'name'
            $matchCandidates = [];

            if (empty($errors)) {
                $lookupColumns = $duplicateService->resolveExplicitKeyColumns($mappedFields, $matchKeyFields);
                if (! empty($lookupColumns)) {
                    $matchedBy = 'match_key';
                } else {
                    $lookupColumns = $duplicateService->resolveLookupColumns($mappedFields, $primaryKeys, $indexes);
                    if (! empty($lookupColumns)) {
                        $matchedBy = 'identifier';
                    }
                }

                $nameCandidates = null;
                $normalizedName = null;
                if (empty($lookupColumns) && ! empty($nameMatchFields)) {
                    $normalizedName = $normalizer->normalizedJoin($mappedFields, $nameMatchFields);
                    if ($normalizedName !== '') {
                        $nameSnapshot ??= $this->buildNameSnapshot(
                            $connector,
                            $validated['table'],
                            $nameMatchFields,
                            $primaryKeys,
                            $normalizer
                        );
                        $nameCandidates = $nameSnapshot[$normalizedName] ?? [];
                        $matchedBy = 'name';
                    }
                }

                // Both paths below share one "within-file first" rule: if an
                // earlier row in this same upload already resolved to the same
                // signature (same exact key, or same normalized name), merge
                // against that in-memory row before ever touching the DB --
                // this is what makes two rows for the same person inside one
                // file behave the same way as two separate imports would.
                $signature = $matchedBy === 'name'
                    ? 'name:' . $normalizedName
                    : ($matchedBy !== null ? json_encode($lookupColumns, JSON_UNESCAPED_UNICODE) : null);

                $withinFile = null;
                if ($signature !== null) {
                    if (isset($seenLookupRows[$signature])) {
                        $withinFile = $duplicateService->classifyWithinFile(
                            $mappedFields,
                            $seenLookupRows[$signature]['merged']
                        );
                        if ($withinFile['status'] === 'duplicate') {
                            $status = 'duplicate';
                            $existingSummary = sprintf(
                                'مكرَّر داخل الملف — نفس البيانات في الصف %d',
                                $seenLookupRows[$signature]['index'] + 1
                            );
                        } elseif ($withinFile['status'] === 'conflict') {
                            $status = 'conflict';
                            $existingSummary = sprintf(
                                'تعارض داخل الملف مع الصف %d',
                                $seenLookupRows[$signature]['index'] + 1
                            );
                        } else {
                            foreach ($withinFile['update_fields'] as $field => $value) {
                                $seenLookupRows[$signature]['merged'][$field] = $value;
                            }
                            $mappedFields = $seenLookupRows[$signature]['merged'];
                        }
                    } else {
                        $seenLookupRows[$signature] = ['index' => $index, 'merged' => $mappedFields];
                    }
                }

                if ($status === 'new') {
                    if ($matchedBy === 'match_key' || $matchedBy === 'identifier') {
                        $existing = $connector->findExistingRecord($validated['table'], $lookupColumns);
                        $classification = $duplicateService->classify($mappedFields, $existing, $lookupColumns);
                        $status = $classification['status'];
                        $existingSummary = $classification['existing_summary'];
                        $updateFields = $classification['update_fields'];
                        if ($status === 'conflict') {
                            $matchCandidates = [[
                                'match_key' => ! empty($primaryKeys) && $existing !== null
                                    ? $this->extractPkKey($existing, $primaryKeys)
                                    : $lookupColumns,
                                'existing_fields' => $existing,
                            ]];
                        }
                    } elseif ($matchedBy === 'name') {
                        $count = count($nameCandidates);
                        if ($count === 1) {
                            $existing = $nameCandidates[0];
                            $pkKey = $this->extractPkKey($existing, $primaryKeys);
                            // The name field(s) were already used to find this match via
                            // normalized comparison -- a differently-spelled-but-equivalent
                            // name (hamza shape, extra spaces) must not now be flagged as a
                            // raw-string "conflict". The stored spelling stays authoritative.
                            $fieldsForClassification = array_diff_key($mappedFields, array_flip($nameMatchFields));
                            $classification = $duplicateService->classify($fieldsForClassification, $existing, $pkKey);
                            $status = $classification['status'];
                            $existingSummary = $classification['existing_summary'];
                            $updateFields = $classification['update_fields'];
                            $lookupColumns = $pkKey; // execute() targets the update by primary key, never by name
                            if ($status === 'conflict') {
                                $matchCandidates = [['match_key' => $pkKey, 'existing_fields' => $existing]];
                            }
                        } elseif ($count > 1) {
                            $status = 'needs_decision';
                            $existingSummary = sprintf(
                                'تطابق أكثر من سجل بالاسم نفسه (%d سجلات) — يحتاج قرارك',
                                $count
                            );
                            $matchCandidates = array_map(
                                fn ($c) => ['match_key' => $this->extractPkKey($c, $primaryKeys), 'existing_fields' => $c],
                                $nameCandidates
                            );
                        }
                    }
                }
            }

            if (! empty($errors)) {
                $status = 'error';
            } elseif (in_array($status, ['duplicate', 'conflict', 'merge', 'needs_decision'], true)) {
                // keep classified status
            } elseif (! empty($qualityWarnings)) {
                $status = 'quality_warning';
            }

            $rows[] = [
                'row_index' => $index,
                'source_row' => $sourceRow,
                'mapped_fields' => $mappedFields,
                'status' => $status,
                'errors' => $errors,
                'error_keys' => $errorKeys,
                'existing_summary' => $existingSummary,
                'quality_warnings' => $qualityWarnings,
                'lookup_columns' => $lookupColumns,
                'update_fields' => $updateFields,
                'matched_by' => $matchedBy,
                'match_candidates' => $matchCandidates,
            ];
        }

        return [$rows, $connector, $primaryKeys, $allFields];
    }

    /**
     * Fetch every row of the target table once and bucket it by normalized
     * full name, so each import row can look up its candidates with a plain
     * array access instead of a query per row. Fine for the moderate table
     * sizes this tool targets; capped to avoid pulling in a huge table by
     * mistake.
     *
     * @param string[] $nameMatchFields
     * @param string[] $primaryKeys
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function buildNameSnapshot(
        $connector,
        string $table,
        array $nameMatchFields,
        array $primaryKeys,
        ArabicTextNormalizer $normalizer
    ): array {
        $maxRows = 20000;
        $total = min($connector->countRecords($table), $maxRows);
        if ($total <= 0) {
            return [];
        }

        $allRows = $connector->queryRecords($table, [], [], $total);

        $buckets = [];
        foreach ($allRows as $row) {
            if ($this->extractPkKey($row, $primaryKeys) === []) {
                continue; // can't safely target this row for a later update
            }
            $values = [];
            foreach ($nameMatchFields as $field) {
                $values[$field] = $row[$field] ?? null;
            }
            $normalized = $normalizer->normalizedJoin($values, $nameMatchFields);
            if ($normalized === '') {
                continue;
            }
            $buckets[$normalized][] = $row;
        }

        return $buckets;
    }

    /** @param string[] $primaryKeys @return array<string, string> */
    private function extractPkKey(array $row, array $primaryKeys): array
    {
        $key = [];
        foreach ($primaryKeys as $pk) {
            if (! array_key_exists($pk, $row) || $row[$pk] === null) {
                return [];
            }
            $key[$pk] = (string) $row[$pk];
        }

        return $key;
    }

    /**
     * @param array<int, array{excel_column?:string,target_fields?:string[],delimiter?:?string,confidence?:float,reason?:string}> $suggestions
     * @param string[] $headers
     * @param string[] $targetFieldNames
     * @return array<int, array{excel_column:string,target_fields:string[],delimiter:?string,confidence:float,reason:string,arabic_name_aware?:bool}>
     */
    private function validateSplitSuggestions(array $suggestions, array $headers, array $targetFieldNames): array
    {
        $validated = [];
        foreach ($suggestions as $suggestion) {
            $column = $suggestion['excel_column'] ?? null;
            $fields = $suggestion['target_fields'] ?? [];
            if ($column === null || ! in_array($column, $headers, true) || count($fields) < 2) {
                continue;
            }
            $validFields = array_values(array_intersect($fields, $targetFieldNames));
            if (count($validFields) < 2 || count($validFields) !== count($fields)) {
                continue;
            }
            $validated[] = [
                'excel_column' => $column,
                'target_fields' => $validFields,
                'delimiter' => $suggestion['delimiter'] ?? ' ',
                'confidence' => (float) ($suggestion['confidence'] ?? 0.5),
                'reason' => (string) ($suggestion['reason'] ?? 'ai_split_suggestion'),
                'arabic_name_aware' => (bool) ($suggestion['arabic_name_aware'] ?? true),
            ];
        }

        return $validated;
    }

    /** @return array<int, array<string, string>> */
    private function indexCleanups(array $cleanups): array
    {
        $indexed = [];
        foreach ($cleanups as $item) {
            $indexed[$item['row_index']][$item['field']] = $item['value'];
        }

        return $indexed;
    }

    /** @return string[] */
    private function splitValue(string $value, array $rule): array
    {
        $positions = $rule['positions'] ?? null;
        if (is_array($positions) && count($positions) >= 2) {
            $parts = [];
            $offset = 0;
            foreach ($positions as $i => $pos) {
                $nextPos = $positions[$i + 1] ?? strlen($value);
                $parts[] = trim(substr($value, $offset, $nextPos - $offset));
                $offset = $nextPos;
            }

            return $parts;
        }

        $delimiter = $rule['delimiter'] ?? ' ';
        $arabicAware = $rule['arabic_name_aware'] ?? true;
        if ($delimiter !== null && $delimiter !== '') {
            if ($arabicAware && $delimiter === ' ') {
                return app(ArabicNameSplitService::class)->split($value);
            }

            return array_map('trim', explode($delimiter, $value));
        }

        if ($arabicAware) {
            return app(ArabicNameSplitService::class)->split($value);
        }

        return [$value];
    }

    private function connectorFor(int $targetSystemId)
    {
        $system = TargetSystem::with('connection')->findOrFail($targetSystemId);
        if (! $system->connection) {
            abort(response()->json([
                'message' => 'لا توجد بيانات اتصال محفوظة لهذا النظام',
                'message_key' => 'connection.no_saved_data',
            ], 422));
        }

        return ConnectorFactory::make($system->connection);
    }

    private function readHeaders(string $storedPath, string $sheetName, int $headerRow, ?int $sheetIndex = null): array
    {
        $fullPath = Storage::disk('local')->path($storedPath);
        $spreadsheet = IOFactory::load($fullPath);
        $sheet = $this->resolveSheet($spreadsheet, $sheetName, $sheetIndex);
        $highestCol = $sheet->getHighestDataColumn();
        $highestColIndex = Coordinate::columnIndexFromString($highestCol);

        $headers = [];
        for ($c = 1; $c <= $highestColIndex; $c++) {
            $col = Coordinate::stringFromColumnIndex($c);
            $headers[] = $sheet->getCell("{$col}{$headerRow}")->getFormattedValue();
        }

        return $headers;
    }

    /** @return array<int, array<string, mixed>> */
    private function readDataRows(string $storedPath, string $sheetName, int $headerRow, ?int $sheetIndex = null): array
    {
        $fullPath = Storage::disk('local')->path($storedPath);
        $spreadsheet = IOFactory::load($fullPath);
        $sheet = $this->resolveSheet($spreadsheet, $sheetName, $sheetIndex);
        $highestCol = $sheet->getHighestDataColumn();
        $highestColIndex = Coordinate::columnIndexFromString($highestCol);
        $highestRow = $sheet->getHighestDataRow();

        $headers = [];
        for ($c = 1; $c <= $highestColIndex; $c++) {
            $col = Coordinate::stringFromColumnIndex($c);
            $headers[] = $sheet->getCell("{$col}{$headerRow}")->getFormattedValue();
        }

        $rows = [];
        for ($r = $headerRow + 1; $r <= $highestRow; $r++) {
            $rowValues = [];
            $hasData = false;
            for ($c = 1; $c <= $highestColIndex; $c++) {
                $col = Coordinate::stringFromColumnIndex($c);
                $value = $sheet->getCell("{$col}{$r}")->getFormattedValue();
                $rowValues[$headers[$c - 1]] = $value;
                if ($value !== null && $value !== '') {
                    $hasData = true;
                }
            }
            if ($hasData) {
                $rows[] = $rowValues;
            }
        }

        return $rows;
    }

    private function resolveSheet($spreadsheet, string $sheetName, ?int $sheetIndex)
    {
        if ($sheetName !== '') {
            $sheet = $spreadsheet->getSheetByName($sheetName);
            if ($sheet !== null) {
                return $sheet;
            }
        }

        if ($sheetIndex !== null && $sheetIndex >= 0 && $sheetIndex < $spreadsheet->getSheetCount()) {
            return $spreadsheet->getSheet($sheetIndex);
        }

        return $spreadsheet->getActiveSheet();
    }
}

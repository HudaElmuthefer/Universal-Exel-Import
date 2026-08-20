<?php

namespace App\Http\Controllers\Api;

use App\AI\GeminiProvider;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TargetSystem;
use App\Services\ConnectorFactory;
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

        $summary = ['new' => 0, 'duplicate' => 0, 'error' => 0, 'quality_warning' => 0, 'merge' => 0, 'conflict' => 0];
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
        ]);
        $selectedRows = $request->input('selected_rows');
        $selectedRows = is_array($selectedRows) ? array_flip($selectedRows) : null;

        $cleanups = $this->indexCleanups($request->input('approved_cleanups', []));

        [$rows, $connector, $primaryKeys] = $this->buildRows($validated, $cleanups, $quality);

        $created = 0;
        $updated = 0;
        $failed = 0;
        $skippedUnselected = 0;
        $skippedDuplicates = 0;
        $skippedConflicts = 0;
        $errors = [];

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
                if ($row['status'] === 'conflict') {
                    $skippedConflicts++;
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
        $requiredFields = array_filter($allFields, fn ($f) => ! $f['nullable']);
        $primaryKeys = $connector->getPrimaryKeys($validated['table']);
        $indexes = $connector->getIndexes($validated['table']);
        $quality ??= app(DataQualityService::class);
        $duplicateService = app(ImportDuplicateService::class);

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

            if (empty($errors)) {
                $lookupColumns = $duplicateService->resolveLookupColumns($mappedFields, $primaryKeys, $indexes);

                if (! empty($lookupColumns)) {
                    $lookupSignature = json_encode($lookupColumns, JSON_UNESCAPED_UNICODE);

                    if (isset($seenLookupRows[$lookupSignature])) {
                        $withinFile = $duplicateService->classifyWithinFile(
                            $mappedFields,
                            $seenLookupRows[$lookupSignature]['merged']
                        );
                        if ($withinFile['status'] === 'duplicate') {
                            $status = 'duplicate';
                            $existingSummary = sprintf(
                                'مكرَّر داخل الملف — نفس البيانات في الصف %d',
                                $seenLookupRows[$lookupSignature]['index'] + 1
                            );
                        } elseif ($withinFile['status'] === 'conflict') {
                            $status = 'conflict';
                            $existingSummary = sprintf(
                                'تعارض داخل الملف مع الصف %d',
                                $seenLookupRows[$lookupSignature]['index'] + 1
                            );
                        } else {
                            foreach ($withinFile['update_fields'] as $field => $value) {
                                $seenLookupRows[$lookupSignature]['merged'][$field] = $value;
                            }
                            $mappedFields = $seenLookupRows[$lookupSignature]['merged'];
                        }
                    } else {
                        $seenLookupRows[$lookupSignature] = [
                            'index' => $index,
                            'merged' => $mappedFields,
                        ];
                    }

                    if ($status === 'new') {
                        $existing = $connector->findExistingRecord($validated['table'], $lookupColumns);
                        $classification = $duplicateService->classify($mappedFields, $existing, $lookupColumns);
                        $status = $classification['status'];
                        $existingSummary = $classification['existing_summary'];
                        $updateFields = $classification['update_fields'];
                    }
                }
            }

            if (! empty($errors)) {
                $status = 'error';
            } elseif (in_array($status, ['duplicate', 'conflict', 'merge'], true)) {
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
            ];
        }

        return [$rows, $connector, $primaryKeys, $allFields];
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

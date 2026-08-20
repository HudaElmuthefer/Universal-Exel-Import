<?php

namespace App\Http\Controllers\Api;

use App\AI\GeminiProvider;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TargetSystem;
use App\Services\ConnectorFactory;
use App\Services\NaturalLanguageQueryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Read-only hybrid database-agent endpoint. The selected database is the
 * source of truth. Gemini may propose a structured query intent and phrase
 * grounded results, but it never supplies business facts itself (table/select/where/limit) --
 * every field in it is independently re-validated here against the
 * target system's real schema before anything runs. Unknown tables or
 * fields are dropped rather than guessed at, and only insert/update-free
 * SELECTs (via TargetConnectorInterface::queryRecords) are ever executed.
 */
class QueryController extends Controller
{
    private const MAX_LIMIT = 20;
    private const ALLOWED_OPS = ['=', '!=', 'like', '>', '<', '>=', '<='];

    public function ask(Request $request, GeminiProvider $gemini, NaturalLanguageQueryService $naturalQuery)
    {
        $validated = $request->validate([
            'target_system_id' => ['required', 'exists:target_systems,id'],
            'question' => ['required', 'string', 'max:500'],
            'table_hint' => ['nullable', 'string', 'max:128'],
        ]);

        $availableTables = [];

        try {
            $connector = $this->connectorFor($validated['target_system_id']);

            // Read table names first. Do NOT introspect every table before a
            // simple question such as "how many employees?". Some legacy
            // databases contain tables/views whose column metadata cannot be
            // introspected cleanly; one such object used to make the whole chat
            // fail before the database bot could even run.
            $availableTables = array_values($connector->getTables());
            $tableHint = $validated['table_hint'] ?? null;

            $tableOnlySchema = array_fill_keys($availableTables, []);

            // Guaranteed local DB path for the most common employee-count question.
            // This deliberately bypasses Gemini and even the NLP resolver so it cannot
            // fall through to AI when the user asks an obvious COUNT question.
            $normalizedQuestion = preg_replace('/[ًٌٍَُِّْـ]/u', '', (string) $validated['question']) ?? (string) $validated['question'];
            $isEmployeeCount = (str_contains($normalizedQuestion, 'كم') || str_contains($normalizedQuestion, 'عدد'))
                && (str_contains($normalizedQuestion, 'موظ') || str_contains(strtolower($normalizedQuestion), 'employee'));
            if ($isEmployeeCount) {
                $candidate = $tableHint && in_array($tableHint, $availableTables, true) ? $tableHint : null;
                if (! $candidate) {
                    foreach ($availableTables as $t) {
                        $compact = strtolower(preg_replace('/[^a-z0-9]/i', '', $t) ?? $t);
                        if (str_contains($compact, 'contractedemp') || str_contains($compact, 'employee') || str_contains($compact, 'staff')) { $candidate = $t; break; }
                    }
                }
                if ($candidate) {
                    $count = $connector->countRecords($candidate);
                    return response()->json([
                        'table' => $candidate, 'rows' => [], 'result_count' => $count,
                        'answer_key' => 'ask.countAnswer',
                        'answer_params' => ['table' => $candidate, 'count' => $count],
                        'available_tables' => $availableTables, 'source' => 'database-direct-count',
                    ]);
                }
            }

            $direct = $naturalQuery->resolve($validated['question'], $tableOnlySchema, $tableHint);

            // Table listing and COUNT need table names only, so answer them
            // immediately from the selected database without touching Gemini
            // or doing column introspection.
            if ($direct !== null && ($direct['kind'] ?? null) === 'tables') {
                return response()->json([
                    'table' => null,
                    'rows' => [],
                    'result_count' => 0,
                    'answer_key' => 'ask.availableTablesAnswer',
                    'answer_params' => ['tables' => implode('، ', $availableTables)],
                    'available_tables' => $availableTables,
                    'source' => 'database',
                ]);
            }

            if ($direct !== null && ($direct['kind'] ?? null) === 'count') {
                $table = (string) $direct['table'];
                $count = $connector->countRecords($table);
                $this->safeAudit($request, (int) $validated['target_system_id'], [
                    'question' => $validated['question'],
                    'table' => $table,
                    'result_count' => $count,
                    'source' => 'database-direct-count',
                ]);

                return response()->json([
                    'table' => $table,
                    'rows' => [],
                    'result_count' => $count,
                    'answer_key' => 'ask.countAnswer',
                    'answer_params' => ['table' => $table, 'count' => $count],
                    'available_tables' => $availableTables,
                    'source' => 'database',
                ]);
            }

            // Questions that need fields are resolved lazily. A metadata error
            // in one unrelated table is ignored instead of killing the chat.
            $schema = [];
            foreach ($availableTables as $table) {
                try {
                    $schema[$table] = array_map(
                        fn ($f) => ['name' => $f['name'], 'type' => $f['type']],
                        $connector->getFields($table)
                    );
                } catch (Throwable $schemaError) {
                    Log::warning('Chat schema introspection skipped table', [
                        'table' => $table,
                        'message' => $schemaError->getMessage(),
                    ]);
                }
            }

            $direct = $naturalQuery->resolve($validated['question'], $schema, $tableHint);
            if ($direct !== null) {
                if (($direct['kind'] ?? null) === 'sample') {
                    $table = (string) $direct['table'];
                    $rows = $connector->queryRecords($table, [], $direct['select'] ?? [], (int) ($direct['limit'] ?? self::MAX_LIMIT));
                    return response()->json([
                        'table' => $table,
                        'rows' => $rows,
                        'result_count' => count($rows),
                        'source' => 'database',
                    ]);
                }

                if (($direct['kind'] ?? null) === 'search_all') {
                    $limit = min(self::MAX_LIMIT, max(1, (int) ($direct['limit'] ?? self::MAX_LIMIT)));
                    $allRows = [];
                    $seen = [];
                    $matchedTables = [];

                    // Build an exhaustive search plan from the REAL schema.
                    // Do not require columns to be named name/fullname/etc. Legacy
                    // databases frequently store names under arbitrary labels.
                    // For person/salary questions search every textual column in
                    // every table of the selected database. Only an explicitly
                    // named table in the user's question may narrow the scope.
                    $personName = trim((string) ($direct['person_name'] ?? ''));
                    $personTokens = array_values(array_filter(
                        preg_split('/\s+/u', $personName) ?: [],
                        fn ($v) => trim((string) $v) !== ''
                    ));
                    $explicitSearchTables = array_column($direct['searches'] ?? [], 'table');
                    $hasExplicitSingleTable = count($explicitSearchTables) === 1
                        && stripos((string) $validated['question'], (string) $explicitSearchTables[0]) !== false;

                    $searchPlans = [];
                    foreach ($schema as $schemaTable => $fieldMeta) {
                        if ($hasExplicitSingleTable && $schemaTable !== $explicitSearchTables[0]) continue;

                        $textFields = [];
                        $allFields = [];
                        foreach ($fieldMeta as $meta) {
                            $fieldName = (string) ($meta['name'] ?? '');
                            $fieldType = strtolower((string) ($meta['type'] ?? ''));
                            if ($fieldName === '') continue;
                            $allFields[] = $fieldName;

                            if ($fieldType === ''
                                || preg_match('/char|text|string|clob|varchar|nvarchar|nchar|enum|set|memo/i', $fieldType)) {
                                $textFields[] = $fieldName;
                            }
                        }

                        // If the driver reports no useful type names, fall back to
                        // likely descriptive columns rather than dropping the table.
                        if ($textFields === []) {
                            foreach ($allFields as $fieldName) {
                                $compact = strtolower(preg_replace('/[^a-z0-9\p{Arabic}]/u', '', $fieldName) ?? $fieldName);
                                if (preg_match('/name|title|desc|label|person|employee|staff|اسم|موظف|عنوان/u', $compact)) {
                                    $textFields[] = $fieldName;
                                }
                            }
                        }

                        if ($textFields === [] || $personTokens === []) continue;

                        $conditions = [];
                        // Search using each token separately so names split across
                        // Mname1/Mname2/etc. are still found. Rows are verified
                        // below to contain ALL requested tokens.
                        foreach ($textFields as $fieldName) {
                            foreach ($personTokens as $token) {
                                $conditions[] = ['field' => $fieldName, 'op' => 'like', 'value' => $token];
                            }
                        }

                        $searchPlans[] = [
                            'table' => $schemaTable,
                            'select' => $allFields,
                            'where_any' => $conditions,
                        ];
                    }

                    foreach ($searchPlans as $searchPlan) {
                        if (! is_array($searchPlan)) continue;
                        $searchTable = (string) ($searchPlan['table'] ?? '');
                        if ($searchTable === '' || ! isset($schema[$searchTable])) continue;

                        $tableRowsBefore = count($allRows);
                        foreach (($searchPlan['where_any'] ?? []) as $condition) {
                            if (! is_array($condition)) continue;

                            $remaining = max(1, $limit - count($allRows));
                            $chunk = $connector->queryRecords(
                                $searchTable,
                                [$condition],
                                $searchPlan['select'] ?? [],
                                $remaining
                            );

                            foreach ($chunk as $row) {
                                // Verify that the complete requested name is present
                                // across the row (tokens may live in separate fields).
                                $rowText = strtolower(implode(' ', array_map(
                                    fn ($v) => is_scalar($v) ? (string) $v : '',
                                    array_values($row)
                                )));
                                $matchesAllTokens = true;
                                foreach ($personTokens as $token) {
                                    $tokenLower = strtolower((string) $token);
                                    if ($tokenLower !== '' && ! str_contains($rowText, $tokenLower)) {
                                        $matchesAllTokens = false;
                                        break;
                                    }
                                }
                                if (! $matchesAllTokens) continue;

                                // Always expose the source table so the answer is transparent.
                                $rowWithSource = ['_table' => $searchTable] + $row;
                                $fingerprint = md5(json_encode($rowWithSource, JSON_UNESCAPED_UNICODE));

                                if (! isset($seen[$fingerprint])) {
                                    $seen[$fingerprint] = true;
                                    $allRows[] = $rowWithSource;
                                    if (count($allRows) >= $limit) break 3;
                                }
                            }
                        }

                        if (count($allRows) > $tableRowsBefore) {
                            $matchedTables[] = $searchTable;
                        }
                    }

                    // Second hop: records are often normalized across several
                    // tables (e.g. name in one table, salary in another). Use stable
                    // identifiers found with the person to search every other table.
                    // This is generic: no CONTRACTEDEMP hard-coding and no fixed schema.
                    if (($direct['answer_mode'] ?? 'rows') === 'salary' && $allRows !== []) {
                        $identifierValues = [];
                        foreach ($allRows as $foundRow) {
                            foreach ($foundRow as $field => $value) {
                                if ($field === '_table' || $value === null || $value === '') continue;
                                $compactField = strtolower(preg_replace('/[^a-z0-9\p{Arabic}]/u', '', (string) $field) ?? (string) $field);
                                if (preg_match('/^(empid|employeeid|empno|employeeno|staffid|personid|nationalid|nationalidnumber|nationalnumber|الرقمالوظيفي|رقمالموظف|الرقمالوطني|الرقمالوطنيللموظف)$/u', $compactField)) {
                                    $identifierValues[$compactField][(string) $field][(string) $value] = true;
                                }
                            }
                        }

                        foreach ($schema as $relatedTable => $relatedFieldsMeta) {
                            $relatedFields = array_column($relatedFieldsMeta, 'name');
                            $salaryFields = [];
                            $idFields = [];

                            foreach ($relatedFields as $field) {
                                $compactField = strtolower(preg_replace('/[^a-z0-9\p{Arabic}]/u', '', (string) $field) ?? (string) $field);
                                if (preg_match('/salary|basesalary|netsalary|totalsalary|pay|wage|amount|total|راتب|الراتب|الصافي|المجموع/u', $compactField)) {
                                    $salaryFields[] = $field;
                                }
                                if (isset($identifierValues[$compactField])) {
                                    $idFields[$field] = $identifierValues[$compactField];
                                }
                            }

                            if ($salaryFields === [] || $idFields === []) continue;

                            foreach ($idFields as $relatedIdField => $sourceGroups) {
                                foreach ($sourceGroups as $sourceField => $values) {
                                    foreach (array_keys($values) as $idValue) {
                                        $remaining = max(1, $limit - count($allRows));
                                        $chunk = $connector->queryRecords(
                                            $relatedTable,
                                            [['field' => $relatedIdField, 'op' => '=', 'value' => $idValue]],
                                            array_values(array_unique(array_merge([$relatedIdField], $salaryFields))),
                                            $remaining
                                        );

                                        foreach ($chunk as $row) {
                                            $rowWithSource = ['_table' => $relatedTable] + $row;
                                            $fingerprint = md5(json_encode($rowWithSource, JSON_UNESCAPED_UNICODE));
                                            if (! isset($seen[$fingerprint])) {
                                                $seen[$fingerprint] = true;
                                                $allRows[] = $rowWithSource;
                                                $matchedTables[] = $relatedTable;
                                                if (count($allRows) >= $limit) break 5;
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }

                    $matchedTables = array_values(array_unique($matchedTables));

                    $this->safeAudit($request, (int) $validated['target_system_id'], [
                        'question' => $validated['question'],
                        'tables_searched' => array_column($searchPlans, 'table'),
                        'matched_tables' => $matchedTables,
                        'result_count' => count($allRows),
                        'source' => 'database-bot-multitable-search',
                    ]);

                    $mode = $direct['answer_mode'] ?? 'rows';
                    $answerKey = null;
                    $answerParams = null;

                    if ($mode === 'exists') {
                        $answerKey = count($allRows) > 0 ? 'ask.personExists' : 'ask.personNotFound';
                        $answerParams = ['name' => (string) ($direct['person_name'] ?? '')];
                    }

                    return response()->json([
                        'table' => count($matchedTables) === 1 ? $matchedTables[0] : null,
                        'tables' => $matchedTables,
                        'rows' => $allRows,
                        'result_count' => count($allRows),
                        'answer_key' => $answerKey,
                        'answer_params' => $answerParams,
                        'available_tables' => $availableTables,
                        'source' => 'database-multitable',
                    ]);
                }

                if (($direct['kind'] ?? null) === 'search') {
                    $table = (string) $direct['table'];
                    $select = $direct['select'] ?? [];
                    $limit = min(self::MAX_LIMIT, max(1, (int) ($direct['limit'] ?? self::MAX_LIMIT)));

                    // Search every real name field with OR semantics without
                    // requiring a new connector primitive: execute safe LIKE
                    // queries one-by-one, merge them, and de-duplicate rows.
                    $rows = [];
                    $seen = [];
                    foreach (($direct['where_any'] ?? []) as $condition) {
                        if (! is_array($condition)) continue;
                        $chunk = $connector->queryRecords($table, [$condition], $select, $limit);
                        foreach ($chunk as $row) {
                            $fingerprint = md5(json_encode($row, JSON_UNESCAPED_UNICODE));
                            if (! isset($seen[$fingerprint])) {
                                $seen[$fingerprint] = true;
                                $rows[] = $row;
                                if (count($rows) >= $limit) break 2;
                            }
                        }
                    }

                    $this->safeAudit($request, (int) $validated['target_system_id'], [
                        'question' => $validated['question'],
                        'table' => $table,
                        'result_count' => count($rows),
                        'source' => 'database-bot-search',
                    ]);

                    $mode = $direct['answer_mode'] ?? 'rows';
                    $answerKey = null;
                    $answerParams = null;
                    if ($mode === 'exists') {
                        $answerKey = count($rows) > 0 ? 'ask.personExists' : 'ask.personNotFound';
                        $answerParams = ['name' => (string) ($direct['person_name'] ?? '')];
                    }

                    return response()->json([
                        'table' => $table,
                        'rows' => $rows,
                        'result_count' => count($rows),
                        'answer_key' => $answerKey,
                        'answer_params' => $answerParams,
                        'available_tables' => $availableTables,
                        'source' => 'database',
                    ]);
                }
            }

            if (! $gemini->isAvailable()) {
                Log::error('Gemini Failure Reasons:', [
                    'reason' => 'api_key_missing',
                    'target_system_id' => $validated['target_system_id'],
                    'question' => $validated['question'],
                    'available_tables' => $availableTables,
                ]);

                return response()->json([
                    'table' => null,
                    'rows' => [],
                    'result_count' => 0,
                    'answer_key' => 'ask.aiUnavailable',
                    'failure_reason' => 'api_key_missing',
                    'available_tables' => $availableTables,
                ]);
            }

            // Gemini sees the complete schema of the selected database.
            // table_hint is not allowed to hide other tables; the model may choose
            // the most relevant table from the whole connected system.
            $schemaForGemini = $schema;

            $intent = $gemini->interpretQuestion($validated['question'], $schemaForGemini);

            Log::info('Gemini Raw Intent:', ['intent' => $intent]);

            $table = $intent['table'] ?? null;

            if (! $table || ! isset($schema[$table])) {
                $geminiFailure = $gemini->getLastFailureReason();
                $failureReason = empty($intent)
                    ? ($geminiFailure ?: 'gemini_empty_response')
                    : (($table === null || $table === '') ? 'no_table_identified' : 'table_not_in_schema');

                Log::error('Gemini Failure Reasons:', [
                    'failure_reason' => $failureReason,
                    'gemini_last_failure' => $geminiFailure,
                    'question' => $validated['question'],
                    'target_system_id' => $validated['target_system_id'],
                    'table_hint' => $tableHint,
                    'intent_table' => $table,
                    'intent' => $intent,
                    'available_tables' => $availableTables,
                ]);

                return response()->json([
                    'table' => null,
                    'rows' => [],
                    'result_count' => 0,
                    'answer_key' => 'ask.noMatchingTable',
                    'failure_reason' => $failureReason,
                    'available_tables' => $availableTables,
                    'gemini_error' => $geminiFailure,
                ]);
            }

            $validFieldNames = array_column($schema[$table], 'name');

            $select = array_values(array_intersect($intent['select'] ?? [], $validFieldNames));
            if (empty($select)) {
                $select = $validFieldNames;
            }

            $where = [];
            foreach (($intent['where'] ?? []) as $condition) {
                if (
                    ! is_array($condition)
                    || ! in_array($condition['field'] ?? null, $validFieldNames, true)
                    || ! in_array($condition['op'] ?? null, self::ALLOWED_OPS, true)
                ) {
                    continue;
                }
                $where[] = ['field' => $condition['field'], 'op' => $condition['op'], 'value' => $condition['value'] ?? null];
            }

            $limit = (int) ($intent['limit'] ?? self::MAX_LIMIT);
            if ($limit <= 0 || $limit > self::MAX_LIMIT) {
                $limit = self::MAX_LIMIT;
            }

            $rows = $connector->queryRecords($table, $where, $select, $limit);

            AuditLog::create([
                'user_id' => $request->user()->id,
                'target_system_id' => $validated['target_system_id'],
                'action' => 'query.asked',
                'context' => ['question' => $validated['question'], 'table' => $table, 'result_count' => count($rows)],
            ]);

            // At this point Gemini has only planned the query. The actual
            // rows come from the database selected by the user, after PHP
            // independently validates table/field/operator names. A second
            // Gemini pass may phrase those REAL rows naturally, but cannot
            // add facts that are not in this grounded payload.
            $grounded = [
                'kind' => 'rows',
                'table' => $table,
                'where' => $where,
                'selected_fields' => $select,
                'rows' => $rows,
                'result_count' => count($rows),
            ];
            $answer = $gemini->answerFromDatabase($validated['question'], $grounded);

            return response()->json([
                'table' => $table,
                'rows' => $rows,
                'result_count' => count($rows),
                'answer' => $answer,
                'available_tables' => $availableTables,
                'source' => $answer ? 'database+gemini' : 'database',
            ]);
        } catch (Throwable $e) {
            Log::error('Gemini Failure Reasons:', [
                'reason' => 'exception',
                'message' => $e->getMessage(),
                'target_system_id' => $validated['target_system_id'],
                'question' => $validated['question'],
                'available_tables' => $availableTables,
            ]);

            return response()->json([
                'table' => null,
                'rows' => [],
                'result_count' => 0,
                'answer_key' => 'ask.noMatchingTable',
                'failure_reason' => 'backend_error',
                'available_tables' => $availableTables,
                'message' => $e->getMessage(),
            ], 200);
        }
    }

    private function safeAudit(Request $request, int $targetSystemId, array $context): void
    {
        try {
            AuditLog::create([
                'user_id' => $request->user()?->id,
                'target_system_id' => $targetSystemId,
                'action' => 'query.asked',
                'context' => $context,
            ]);
        } catch (Throwable $auditError) {
            // Auditing must never prevent a read-only database answer.
            Log::warning('Chat audit write skipped', ['message' => $auditError->getMessage()]);
        }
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
}

<?php

namespace App\Services;

use App\Connectors\TargetConnectorInterface;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class GeminiService
{
    private const MAX_ROWS = 50;
    private const TIMEOUT_SECONDS = 30;

    private ?string $apiKey;
    private string $model;

    public function __construct()
    {
        $path = storage_path('app/gemini.key');
        $key = is_file($path) ? trim((string) @file_get_contents($path)) : '';

        $this->apiKey = $key !== '' ? $key : null;
        $this->model = (string) config('services.gemini.chat_model', 'gemini-3.6-flash');
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== null;
    }

    /**
     * @return array{
     *   answer:string,
     *   sources:string[],
     *   rows:array<int,array<string,mixed>>,
     *   result_count:int,
     *   schema_tables:string[],
     *   sql?:string
     * }
     */
    public function askDatabase(TargetConnectorInterface $connector, string $question): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Gemini API key is not configured in the application.');
        }

        $schema = $this->extractFullSchema($connector);

        if ($schema['tables'] === []) {
            throw new RuntimeException('The selected database contains no readable tables.');
        }

        if ($this->isSchemaListQuestion($question)) {
            $tables = array_keys($schema['tables']);
            $isArabic = preg_match('/\p{Arabic}/u', $question) === 1;
            $answer = $isArabic
                ? 'الجداول الموجودة في قاعدة البيانات المختارة هي: ' . implode('، ', $tables)
                : 'Tables in the selected database: ' . implode(', ', $tables);

            return [
                'answer' => $answer,
                'sources' => $tables,
                'rows' => [],
                'result_count' => 0,
                'schema_tables' => $tables,
            ];
        }

        $plan = $this->createQueryPlan($question, $schema);
        $sql = trim((string) ($plan['sql'] ?? ''));

        if ($sql === '') {
            throw new RuntimeException('Gemini did not return a database query plan.');
        }

        $allowedTables = array_keys($schema['tables']);
        $validated = $this->validateReadOnlySql($sql, $allowedTables);
        $rows = $connector->runReadOnlyQuery($validated['sql'], self::MAX_ROWS);
        $sources = $validated['tables'];

        $answer = $this->createGroundedAnswer(
            question: $question,
            sources: $sources,
            rows: $rows,
            schema: $schema,
        );

        $sourcePrefix = $this->sourcePrefix($question, $sources);
        $answer = $sourcePrefix . "\n\n" . trim($this->removeExistingSourcePrefix($answer));

        $result = [
            'answer' => $answer,
            'sources' => $sources,
            'rows' => $rows,
            'result_count' => count($rows),
            'schema_tables' => $allowedTables,
        ];

        if (config('app.debug')) {
            $result['sql'] = $validated['sql'];
        }

        return $result;
    }

    /**
     * Extracts the complete schema from the selected target connection.
     * No table is selected or prioritized here.
     *
     * @return array{connection:array<string,mixed>,tables:array<string,array<string,mixed>>}
     */
    public function extractFullSchema(TargetConnectorInterface $connector): array
    {
        $schema = [
            'connection' => $connector->getConnectionInfo(),
            'tables' => [],
        ];

        foreach ($connector->getTables() as $table) {
            try {
                $fields = $connector->getFields($table);
                $primaryKeys = $connector->getPrimaryKeys($table);
                $foreignKeys = $connector->getForeignKeys($table);
                $indexes = $connector->getIndexes($table);

                $schema['tables'][$table] = [
                    'columns' => array_map(static fn (array $field): array => [
                        'name' => (string) ($field['name'] ?? ''),
                        'type' => (string) ($field['type'] ?? ''),
                        'nullable' => (bool) ($field['nullable'] ?? true),
                    ], $fields),
                    'primary_keys' => array_values($primaryKeys),
                    'foreign_keys' => array_values(array_filter(array_map(
                        static fn (array $fk): array => [
                            'column' => (string) ($fk['column'] ?? ''),
                            'references_table' => (string) ($fk['references_table'] ?? ''),
                            'references_column' => (string) ($fk['references_column'] ?? ''),
                        ],
                        $foreignKeys
                    ), static fn (array $fk): bool => $fk['column'] !== '' && $fk['references_table'] !== '')),
                    'indexes' => array_map(static fn (array $index): array => [
                        'name' => (string) ($index['name'] ?? ''),
                        'columns' => array_values($index['columns'] ?? []),
                        'unique' => (bool) ($index['unique'] ?? false),
                    ], $indexes),
                ];
            } catch (Throwable $e) {
                // Keep the rest of the database available even if one legacy
                // object cannot be introspected.
                Log::warning('Full schema extractor skipped table', [
                    'table' => $table,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return $schema;
    }

    /** @return array<string,mixed> */
    private function createQueryPlan(string $question, array $schema): array
    {
        $schemaJson = json_encode(
            $schema,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        $systemInstruction = <<<PROMPT
You are the database-planning engine for UniversalImportAgent.
You are connected to ONE user-selected database and must reason over its ENTIRE schema, not one preferred table.

FULL DATABASE SCHEMA:
{$schemaJson}

Your job is to produce one safe READ-ONLY SQL SELECT query that answers the user's question using the exact tables and columns above.

MANDATORY RULES:
1. ONLY query tables explicitly listed in the FULL DATABASE SCHEMA provided above.
2. NEVER query system catalog tables such as 'sqlite_master', 'information_schema', or 'sys.tables'.
3. Consider ALL schema tables before deciding where the answer lives.
4. When the requested facts are split across tables, use JOINs based on primary/foreign keys or matching identifiers.
5. Use exact table and column names from the schema. Never invent identifiers.
6. The SQL must be a SINGLE SELECT statement. No DDL/DML, comments, or multiple queries.
7. For partial Arabic or English names, use LIKE with percent wildcards.
8. Add LIMIT 50 for non-aggregate row queries. Aggregate queries may omit LIMIT.
9. source_tables must list EVERY real database table referenced in FROM or JOIN.

Return ONLY JSON in this exact shape:
{
  "sql": "SELECT ...",
  "source_tables": ["table_a", "table_b"],
  "summary": "short explanation of why these tables are needed"
}
PROMPT;

        return $this->generateJson($systemInstruction, $question);
    }

    private function createGroundedAnswer(string $question, array $sources, array $rows, array $schema): string
    {
        $payload = json_encode([
            'question' => $question,
            'source_tables' => $sources,
            'result_rows' => $rows,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        $systemInstruction = <<<PROMPT
You are the answer layer of UniversalImportAgent.
The database query has already been validated and executed by Laravel.
Use ONLY the supplied database result rows. Never invent a value that is absent from the rows.
The source tables are authoritative and must be acknowledged.
Answer in the same language as the user's question.
Be concise and clear. If there are no rows, say that no matching data was found across the tables that were queried.
Do not output JSON. Do not include SQL.
PROMPT;

        $text = $this->generateText($systemInstruction, $payload);

        return trim($text) !== '' ? trim($text) : 'No matching data was found.';
    }

    /**
     * Enforces SELECT-only SQL and independently derives source tables from
     * FROM/JOIN instead of trusting Gemini's source_tables field.
     *
     * @return array{sql:string,tables:string[]}
     */
    private function validateReadOnlySql(string $sql, array $allowedTables): array
    {
        $sql = trim($sql);
        $sql = preg_replace('/;\s*$/', '', $sql) ?? $sql;

        if ($sql === '' || ! preg_match('/^SELECT\b/i', $sql)) {
            throw new RuntimeException('Only a single SELECT query is permitted.');
        }

        if (str_contains($sql, ';') || preg_match('/--|\/\*|\*\/|#[^\r\n]*/', $sql)) {
            throw new RuntimeException('SQL comments and multiple statements are not permitted.');
        }

        $forbidden = '/\b(INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|TRUNCATE|REPLACE|MERGE|GRANT|REVOKE|CALL|EXEC|EXECUTE|PRAGMA|ATTACH|DETACH|VACUUM|INTO\s+OUTFILE|LOAD_FILE|SLEEP|BENCHMARK)\b/i';
        if (preg_match($forbidden, $sql)) {
            throw new RuntimeException('The generated SQL contains a forbidden operation.');
        }

        $referenced = $this->extractSqlTables($sql);
        if ($referenced === []) {
            throw new RuntimeException('The generated SQL does not reference a database table.');
        }

        $allowedMap = [];
        foreach ($allowedTables as $table) {
            $allowedMap[strtolower($table)] = $table;
        }

        $verified = [];
        foreach ($referenced as $table) {
            $key = strtolower($table);
            if (! isset($allowedMap[$key])) {
                throw new RuntimeException("Gemini referenced an unknown table: {$table}");
            }
            $verified[] = $allowedMap[$key];
        }
        $verified = array_values(array_unique($verified));

        if (! preg_match('/\bLIMIT\s+\d+\b/i', $sql)) {
            $sql .= ' LIMIT ' . self::MAX_ROWS;
        }

        return ['sql' => $sql, 'tables' => $verified];
    }

    /** @return string[] */
    private function extractSqlTables(string $sql): array
    {
        $tables = [];
        preg_match_all(
            '/\b(?:FROM|JOIN)\s+([`"\[]?[A-Za-z0-9_.$-]+[`"\]]?)/i',
            $sql,
            $matches
        );

        foreach ($matches[1] ?? [] as $raw) {
            $name = trim((string) $raw, "`\"[] ");
            if (str_contains($name, '.')) {
                $parts = explode('.', $name);
                $name = trim((string) end($parts), "`\"[] ");
            }
            if ($name !== '') {
                $tables[] = $name;
            }
        }

        return array_values(array_unique($tables));
    }

    /** @return array<string,mixed> */
    private function generateJson(string $systemInstruction, string $userText): array
    {
        $raw = $this->callGemini($systemInstruction, $userText, true);
        $decoded = json_decode($raw, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($raw)) ?? trim($raw);
        $decoded = json_decode($clean, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('Gemini returned invalid JSON.');
        }

        return $decoded;
    }

    private function generateText(string $systemInstruction, string $userText): string
    {
        return $this->callGemini($systemInstruction, $userText, false);
    }

    private function callGemini(string $systemInstruction, string $userText, bool $jsonMode): string
    {
        if ($this->apiKey === null) {
            throw new RuntimeException('Gemini API key is not configured.');
        }

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent";
        $body = [
            'systemInstruction' => [
                'parts' => [['text' => $systemInstruction]],
            ],
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => $userText]],
            ]],
            'generationConfig' => [
                'maxOutputTokens' => $jsonMode ? 2048 : 1024,
            ],
        ];

        if ($jsonMode) {
            $body['generationConfig']['responseMimeType'] = 'application/json';
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize Gemini HTTP client.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'x-goog-api-key: ' . $this->apiKey,
            ],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($response === false || $response === '') {
            throw new RuntimeException($curlError !== '' ? "Gemini network error: {$curlError}" : 'Gemini returned an empty response.');
        }

        $decoded = json_decode($response, true);
        if ($status < 200 || $status >= 300) {
            $message = $decoded['error']['message'] ?? "HTTP {$status}";
            throw new RuntimeException("Gemini API error: {$message}");
        }

        $text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('Gemini response did not contain text.');
        }

        return trim($text);
    }

    private function isSchemaListQuestion(string $question): bool
    {
        $q = trim($question);
        $lower = strtolower($q);

        return preg_match('/(?:ما|ماهي|ما هي|هل|كم|عدِد|اعرض).*(?:الجداول|جدول).*(?:القاعدة|قاعدة البيانات|النظام)?/u', $q) === 1
            || preg_match('/^\s*(?:كم|عدد)\s+جدول\s*$/u', $q) === 1
            || str_contains($lower, 'what tables')
            || str_contains($lower, 'list tables')
            || str_contains($lower, 'how many tables')
            || str_contains($lower, 'tables in this database');
    }

    private function sourcePrefix(string $question, array $sources): string
    {
        $joined = implode('، ', $sources);
        $isArabic = preg_match('/\p{Arabic}/u', $question) === 1;

        return $isArabic ? "المصادر: {$joined}" : "Sources: {$joined}";
    }

    private function removeExistingSourcePrefix(string $answer): string
    {
        return preg_replace('/^\s*(?:المصادر|Sources)\s*:[^\r\n]*[\r\n]*/iu', '', $answer) ?? $answer;
    }
}
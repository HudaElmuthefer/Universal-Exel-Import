<?php

namespace App\AI;

use Illuminate\Support\Facades\Log;

/**
 * First concrete AIProviderInterface adapter, using Google Gemini.
 * The API key is read exclusively from storage/app/gemini.key, which is
 * written by the in-app Settings screen. It is never hardcoded in source
 * code and does not depend on .env. If the key is missing, isAvailable()
 * returns false and the caller must fall
 * back to manual mapping; every method here degrades gracefully to an
 * empty result rather than throwing.
 *
 * Uses raw PHP curl rather than Laravel's Http (Guzzle) facade: on this
 * project's dev environment, Guzzle's POST requests to the Gemini
 * endpoint reliably hang until timeout with zero bytes received (a
 * classic symptom of an Expect: 100-continue handshake stalling on some
 * network path), while an identical request via plain curl_exec()
 * succeeds normally in a few seconds. Raw curl sidesteps that entirely.
 */
class GeminiProvider implements AIProviderInterface
{
    private ?string $apiKey;
    private string $model;
    private ?string $lastFailureReason = null;

    public function __construct()
    {
        // Single source of truth: the key entered and saved from the app UI.
        // Reading the file for each provider instance means a newly saved key
        // is used by both table AI and chat immediately, with no server restart.
        $runtimeKeyPath = storage_path('app/gemini.key');
        $runtimeKey = is_file($runtimeKeyPath) ? trim((string) @file_get_contents($runtimeKeyPath)) : '';
        $this->apiKey = $runtimeKey !== '' ? $runtimeKey : null;
        $this->model = config('services.gemini.model', 'gemini-3.6-flash');
    }

    public function isAvailable(): bool
    {
        return ! empty($this->apiKey);
    }

    /** @return 'quota'|'timeout'|'unavailable'|'network'|'ssl_certificate'|'api_key_invalid'|'model_not_found'|'bad_request'|'invalid_response'|'error'|null */
    public function getLastFailureReason(): ?string
    {
        return $this->lastFailureReason;
    }

    public function suggestColumnMapping(array $sourceColumns, array $targetFields, array $sampleRows = []): array
    {
        if (! $this->isAvailable()) {
            return ['mappings' => [], 'split_suggestions' => []];
        }

        $decoded = $this->call(
            $this->buildMappingPrompt($sourceColumns, $targetFields, $sampleRows),
            'mapping'
        );

        if (! is_array($decoded)) {
            return ['mappings' => [], 'split_suggestions' => []];
        }

        // Backward-compatible: plain array of mapping objects.
        if (array_is_list($decoded)) {
            return ['mappings' => $decoded, 'split_suggestions' => []];
        }

        return [
            'mappings' => is_array($decoded['mappings'] ?? null) ? $decoded['mappings'] : [],
            'split_suggestions' => is_array($decoded['split_suggestions'] ?? null) ? $decoded['split_suggestions'] : [],
        ];
    }

    /**
     * Picks the best-matching table for a set of spreadsheet headers out
     * of every table in the target schema, in a SINGLE request -- calling
     * the API once per candidate table (as the deterministic fallback
     * loop does) compounds real generation latency past PHP's execution
     * limit once there is more than a couple of tables.
     *
     * @param string[] $sourceColumns
     * @param array<string, array<int, array{name:string,type:string}>> $schema table name => field list
     * @return array{table:?string, mappings: array<int, array{excel_column:string,target_field:?string,confidence:float,reason:string,transformation:?string}>}|array{}
     */
    public function suggestTargetTable(array $sourceColumns, array $schema): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        $decoded = $this->call($this->buildTargetTablePrompt($sourceColumns, $schema), 'table-suggestion');

        return is_array($decoded) ? $decoded : [];
    }

    public function interpretQuestion(string $question, array $schema): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        $decoded = $this->call($this->buildQuestionPrompt($question, $schema), 'question-interpretation');

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Produce a natural-language answer strictly from data that has already
     * been read from the selected target database by the deterministic
     * database agent. Gemini is never allowed to invent or fetch business
     * data here; it only explains the grounded payload supplied by PHP.
     */
    public function answerFromDatabase(string $question, array $groundedPayload): ?string
    {
        if (! $this->isAvailable()) {
            return null;
        }

        $decoded = $this->call(
            $this->buildGroundedAnswerPrompt($question, $groundedPayload),
            'grounded-database-answer'
        );

        $answer = is_array($decoded) ? ($decoded['answer'] ?? null) : null;

        return is_string($answer) && trim($answer) !== '' ? trim($answer) : null;
    }

    /**
     * Turns a natural-language instruction about the current column
     * mapping (reassign a column, or split one column across several
     * fields) into a structured edit intent. Never applied directly --
     * the caller must independently verify excel_column is one of the
     * real spreadsheet headers and every target_fields entry is a real
     * field on the chosen table before touching any state.
     *
     * @param string[] $excelColumns
     * @param array<int, array{name:string,type:string}> $targetFields
     * @return array{action:string, excel_column:?string, target_fields:string[], delimiter:?string, positions:?array<int>, explanation:?string}|array{}
     */
    public function interpretMappingEdit(string $command, array $excelColumns, array $targetFields): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        $decoded = $this->call($this->buildMappingEditPrompt($command, $excelColumns, $targetFields), 'mapping-edit');

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Lightweight authentication/model diagnostic used by the chat UI.
     * It does not send user data or database rows to Gemini.
     * @return array{configured:bool,reachable:bool,reason:?string,model:string}
     */
    public function probe(): array
    {
        $this->lastFailureReason = null;
        if (empty($this->apiKey)) {
            return ['configured' => false, 'reachable' => false, 'reason' => 'api_key_missing', 'model' => $this->model];
        }

        // Use the same generateContent operation as chat so the status is truthful.
        $originalModel = $this->model;
        $decoded = $this->callWithModels(
            'Return only this JSON object: {"ok":true}',
            'health-probe',
            [$originalModel]
        );
        $reachable = is_array($decoded) && (($decoded['ok'] ?? false) === true);

        return [
            'configured' => true,
            'reachable' => $reachable,
            'reason' => $reachable ? null : ($this->lastFailureReason ?? 'invalid_response'),
            'model' => $this->model,
        ];
    }

    /** @return mixed|null decoded JSON on success, null on any failure */
    private function call(string $prompt, string $logLabel)
    {
        return $this->callWithModels($prompt, $logLabel, [$this->model]);
    }

    private function callWithModels(string $prompt, string $logLabel, array $models)
    {
        $models = array_values(array_unique(array_filter($models)));
        $lastReason = null;

        foreach ($models as $model) {
            $this->model = $model;
            $decoded = $this->callSingleModel($prompt, $logLabel . ':' . $model);
            if ($decoded !== null) {
                return $decoded;
            }
            $lastReason = $this->lastFailureReason;
        }

        $this->lastFailureReason = $lastReason;
        return null;
    }

    private function callSingleModel(string $prompt, string $logLabel)
    {
        $this->lastFailureReason = null;

        if (empty($this->apiKey)) {
            $this->lastFailureReason = 'api_key_missing';
            Log::error('Gemini Failure Reasons:', [
                'reason' => 'api_key_missing',
                'log_label' => $logLabel,
            ]);

            return null;
        }

        @set_time_limit(120);

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent";
        $body = json_encode([
            'contents' => [
                ['parts' => [['text' => $prompt]]],
            ],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
            ],
        ]);

        $maxAttempts = 2;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'x-goog-api-key: ' . $this->apiKey,
                    'Expect:',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $this->configureCurlSsl($ch);

            $result = curl_exec($ch);
            $error = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($result !== false && $error === '' && $status >= 200 && $status < 300) {
                $responseData = json_decode($result, true);
                $text = $responseData['candidates'][0]['content']['parts'][0]['text'] ?? null;
                $decoded = $text !== null ? $this->decodeJsonText((string) $text) : null;
                if (is_array($decoded)) {
                    return $decoded;
                }
                $this->lastFailureReason = 'invalid_response';
                Log::error('Gemini Failure Reasons:', [
                    'reason' => 'invalid_json_payload',
                    'log_label' => $logLabel,
                    'raw_text' => $text !== null ? substr((string) $text, 0, 300) : null,
                ]);

                return null;
            }

            if ($result === false || $error !== '') {
                $errorLower = strtolower($error);
                $this->lastFailureReason = match (true) {
                    str_contains($errorLower, 'timed out'), str_contains($errorLower, 'timeout') => 'timeout',
                    str_contains($errorLower, 'ssl'), str_contains($errorLower, 'certificate'), str_contains($errorLower, 'cert') => 'ssl_certificate',
                    str_contains($errorLower, 'resolve host'), str_contains($errorLower, 'could not resolve'), str_contains($errorLower, 'failed to connect'), str_contains($errorLower, 'connection') => 'network',
                    default => 'error',
                };
                Log::warning("Gemini {$logLabel} request threw", ['error' => $error, 'attempt' => $attempt, 'reason' => $this->lastFailureReason]);
            } else {
                $responseBody = json_decode((string) $result, true);
                $apiMessage = (string) ($responseBody['error']['message'] ?? '');
                $apiMessageLower = strtolower($apiMessage);
                $this->lastFailureReason = match (true) {
                    $status === 401, $status === 403 => 'api_key_invalid',
                    $status === 404 => 'model_not_found',
                    $status === 429, str_contains($apiMessageLower, 'quota'), str_contains($apiMessageLower, 'rate limit') => 'quota',
                    $status === 503 => 'unavailable',
                    $status === 400 => 'bad_request',
                    default => 'error',
                };
                Log::warning("Gemini {$logLabel} request failed", [
                    'status' => $status,
                    'attempt' => $attempt,
                    'message' => substr($apiMessage, 0, 200),
                ]);
            }

            if (! in_array($status, [429, 503], true) && ($result !== false && $error === '')) {
                break;
            }
            if ($attempt < $maxAttempts) {
                sleep(min(2 ** $attempt, 8));
            }
        }

        return null;
    }

    /**
     * XAMPP installations often have a CA bundle but PHP/cURL is not pointed
     * at it. Keep TLS verification enabled and automatically use a known
     * local CA bundle when available instead of disabling certificate checks.
     */
    private function configureCurlSsl($ch): void
    {
        $candidates = array_filter([
            ini_get('curl.cainfo') ?: null,
            ini_get('openssl.cafile') ?: null,
            getenv('CURL_CA_BUNDLE') ?: null,
            'C:\xampp\apache\bin\curl-ca-bundle.crt',
            'C:\xampp\php\extras\ssl\cacert.pem',
            'C:\xampp\php\cacert.pem',
        ]);

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '' && is_file($candidate)) {
                curl_setopt($ch, CURLOPT_CAINFO, $candidate);
                return;
            }
        }
    }

    /** Decode Gemini JSON even if the model wraps it in a Markdown code fence. */
    private function decodeJsonText(string $text): ?array
    {
        $text = trim($text);
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/```(?:json)?\s*(.*?)\s*```/is', $text, $m)) {
            $decoded = json_decode(trim($m[1]), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    private function buildTargetTablePrompt(array $sourceColumns, array $schema): string
    {
        $schemaJson = json_encode($schema, JSON_UNESCAPED_UNICODE);
        $sourceColumnsJson = json_encode($sourceColumns, JSON_UNESCAPED_UNICODE);

        return <<<PROMPT
You are assisting a data-import tool. Given spreadsheet column names
(possibly in Arabic or English, describing real-world meaning, not
necessarily matching field names literally) and every table available in
a target database (with each table's field names and types), decide
which ONE table these columns most plausibly belong to, and propose a
column mapping for that table.

Spreadsheet columns: {$sourceColumnsJson}
Available tables and their fields: {$schemaJson}

Respond with ONLY a JSON object shaped exactly as:
{"table": string|null, "mappings": [{"excel_column": string, "target_field": string|null, "confidence": number between 0 and 1, "reason": string, "transformation": string|null}]}

Rules:
- "table" must be one of the exact table names given above, or null if
  none plausibly matches these columns at all.
- Match by MEANING, not literal spelling -- e.g. an Arabic column named
  for "full name" should map to a field literally named "Name1" if that
  is what it represents, even though the text doesn't match character
  for character.
- Every "target_field" must be an exact field name that exists on the
  chosen table. Never invent a table or field name that was not given.
- Include one mapping entry for every spreadsheet column given, even if
  its target_field is null (no reasonable match).
PROMPT;
    }

    private function buildQuestionPrompt(string $question, array $schema): string
    {
        $schemaJson = json_encode($schema, JSON_UNESCAPED_UNICODE);

        return <<<PROMPT
You are translating a natural-language question (may be in Arabic or
English) about data in a database into a structured, READ-ONLY query
intent. You never write SQL and this intent is never executed by you --
a separate deterministic backend validates and runs it.

Available tables and fields (name and type only, this is schema, not
data): {$schemaJson}

Question: {$question}

Respond with ONLY a JSON object shaped exactly as:
{"table": string|null, "select": string[], "where": [{"field": string, "op": string, "value": string|number}], "limit": number|null}

Few-shot examples (Arabic colloquial → structured intent):
- Question: "كم راتب هدى؟" with table Employees(fields: Name, Salary, JobTitle)
  → {"table":"Employees","select":["Name","Salary"],"where":[{"field":"Name","op":"like","value":"%هدى%"}],"limit":5}
- Question: "شو راتب أحمد محمد؟" with table Employees(fields: Name, Salary)
  → {"table":"Employees","select":["Name","Salary"],"where":[{"field":"Name","op":"like","value":"%أحمد%"}],"limit":5}
- Question: "كم الراتب تبع أحمد؟" (same schema)
  → {"table":"Employees","select":["Salary"],"where":[{"field":"Name","op":"like","value":"%أحمد%"}],"limit":5}
- Question: "الوظيفة" or "شو وظيفته؟" with table Staff(fields: Name, JobTitle, Department)
  → {"table":"Staff","select":["Name","JobTitle"],"where":[],"limit":10}
- Question: "الاسم" or "اسم الموظف" with table USERS(fields: Name1, Name2, Name3, Salary)
  → {"table":"USERS","select":["Name1","Name2","Name3"],"where":[],"limit":10}
- Question: "وين شغال محمد؟" with table Employees(fields: Name, JobTitle, Department)
  → {"table":"Employees","select":["Name","JobTitle","Department"],"where":[{"field":"Name","op":"like","value":"%محمد%"}],"limit":5}
- Question: "اسمه أحمد وين موجود؟" with table Staff(fields: FullName, Office)
  → {"table":"Staff","select":["FullName","Office"],"where":[{"field":"FullName","op":"like","value":"%أحمد%"}],"limit":5}
- Synonyms: راتب/مرتب/أجر/كم راتب → Salary; اسم/الاسم/الاسم الكامل/Name → Name/Name1/FullName; وظيفة/شغل/منصب/الوظيفة → JobTitle

Rules:
- "table" must be one of the exact table names given above, or null if
  none plausibly answers the question.
- Every "field" used in "select" or "where" must be an exact field name
  that exists on the chosen table above. Never invent a table or field
  name that was not given.
- "op" must be one of: =, !=, like, >, <, >=, <=
- Use "like" for approximate/partial name matches (e.g. a person's name).
- Keep "select" to only the fields actually needed to answer the
  question; if unsure, include all fields of the table.
- If the question cannot be answered from the given schema at all,
  respond with {"table": null, "select": [], "where": [], "limit": null}.
PROMPT;
    }

    private function buildGroundedAnswerPrompt(string $question, array $groundedPayload): string
    {
        $payloadJson = json_encode($groundedPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return <<<PROMPT
You are the language layer of a read-only database assistant. A separate
deterministic PHP database agent has already connected to the database
selected by the user, validated the schema, executed the read-only query,
and supplied the REAL result below.

User question: {$question}

Grounded database result: {$payloadJson}

Answer the user in the same language as the question. Use ONLY facts that
are explicitly present in the grounded database result. Never invent a
value, person, total, field, table, explanation, or relationship. Do not
claim that you queried Gemini's own knowledge: the selected database is the
source of truth. If rows are empty, clearly say that no matching data was
found in the selected database. For a count payload, state the exact count.
For tabular results, summarize the relevant fields concisely and preserve
important names/numbers exactly.

Respond with ONLY this JSON object:
{"answer":"natural language answer grounded only in the supplied database result"}
PROMPT;
    }

    private function buildMappingEditPrompt(string $command, array $excelColumns, array $targetFields): string
    {
        $excelColumnsJson = json_encode($excelColumns, JSON_UNESCAPED_UNICODE);
        $targetFieldsJson = json_encode($targetFields, JSON_UNESCAPED_UNICODE);

        return <<<PROMPT
You are editing a spreadsheet-to-database column mapping based on a
user's natural-language instruction (may be in Arabic or English). You
never apply the edit yourself -- a separate deterministic backend
validates and applies whatever you propose.

Available spreadsheet columns: {$excelColumnsJson}
Available target fields on the chosen table: {$targetFieldsJson}

Instruction: {$command}

Respond with ONLY a JSON object shaped exactly as:
{"action": "reassign"|"split"|"unknown", "excel_column": string|null, "target_fields": string[], "delimiter": string|null, "positions": number[]|null, "explanation": string, "confidence": number between 0 and 1}

Rules:
- "excel_column" must be an exact name from the spreadsheet columns list
  above, or null if the instruction doesn't clearly name one.
- Every entry in "target_fields" must be an exact name from the target
  fields list above. Never invent a column or field name that was not
  given.
- Use action "reassign" when the instruction maps one column to exactly
  one target field (target_fields has 1 entry); use "split" when it maps
  one column to multiple target fields in order (target_fields has 2+
  entries).
- For "split": if the instruction implies splitting by a separator
  (space, comma, dash, etc.), set "delimiter" to that character and leave
  "positions" null. If it implies splitting at fixed character positions,
  set "positions" to that list of integers and leave "delimiter" null.
- For Arabic full-name splits on space: keep "عبد"/"Abd" merged with the
  following word as one part (e.g. "عبد الباقي" is one field, not two).
- If the instruction is unclear, refers to a column/field that isn't in
  the lists above, or can't be safely resolved, respond with
  {"action": "unknown", "excel_column": null, "target_fields": [], "delimiter": null, "positions": null, "explanation": "<short reason in the same language as the instruction>", "confidence": 0}.
- Set "confidence" to how sure you are the instruction was understood correctly
  (1.0 = certain, 0.5 = plausible guess, 0 = unknown).
- Examples (Arabic colloquial):
  - "اضف 1 code الى ISHiring" → reassign "1 code" to "ISHiring"
  - "الصافي -> Total" → reassign "الصافي" to "Total"
  - "قسم الاسم الى Name1 Name2 Name3" → split action
- Match excel_column to the closest real header even with different spacing/case ("code 1" = "1 code").
- Match target_fields to the closest real field name ("ishiring" = "ISHiring").
PROMPT;
    }

    private function buildMappingPrompt(array $sourceColumns, array $targetFields, array $sampleRows = []): string
    {
        $targetFieldsJson = json_encode($targetFields, JSON_UNESCAPED_UNICODE);
        $sourceColumnsJson = json_encode($sourceColumns, JSON_UNESCAPED_UNICODE);
        $sampleRowsJson = json_encode(array_slice($sampleRows, 0, 5), JSON_UNESCAPED_UNICODE);

        return <<<PROMPT
You are assisting a data-import tool. Given source spreadsheet column
names (possibly in Arabic or English), sample cell values, and a list of
target database fields, propose the best mapping for each source column
AND proactively detect columns that hold a person's FULL NAME that should
be split across several name-part fields on the target table.

Source columns: {$sourceColumnsJson}
Sample data rows (first few): {$sampleRowsJson}
Target fields: {$targetFieldsJson}

Respond with ONLY a JSON object shaped exactly as:
{
  "mappings": [{"excel_column": string, "target_field": string|null, "confidence": number between 0 and 1, "reason": string, "transformation": string|null}],
  "split_suggestions": [{"excel_column": string, "target_fields": string[], "delimiter": string|null, "confidence": number between 0 and 1, "reason": string, "arabic_name_aware": boolean}]
}

Rules for mappings:
- Include one mapping entry for every source column, even if target_field is null (confidence 0).
- Do not invent target fields that were not provided.

Rules for split_suggestions (proactive — do NOT wait for user instruction):
- Inspect sample values: if a column consistently holds multi-part personal
  names (e.g. "أحمد محمد علي", "فاطمة حسن") while the target table has
  separate fields like FirstName/FatherName/GrandFatherName or Name1/Name2/Name3,
  propose splitting that column across those fields in order.
- Only suggest splits when at least 2 matching name-part fields exist on
  the target table AND sample values clearly contain 2+ name tokens.
- Prefer space " " as delimiter unless sample data uses another separator.
- For Arabic personal names split by space: NEVER split between "عبد" (or
  Latin "Abd") and the word that follows it — treat "عبد الباقي", "عبد
  العظيم", "Abd Al-Azim" each as ONE name part. Example: "أحمد محمد عبد
  الباقي" → ["أحمد", "محمد", "عبد الباقي"], NOT ["أحمد", "محمد", "عبد", "الباقي"].
- Set "arabic_name_aware": true on split_suggestions that use space delimiter
  for name columns.
- Leave split_suggestions empty if no column qualifies.
PROMPT;
    }
}

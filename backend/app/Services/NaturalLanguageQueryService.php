<?php

namespace App\Services;

/**
 * Deterministic bilingual read-only database bot.
 *
 * It resolves common database questions locally before Gemini is involved,
 * so a missing/slow Gemini key never disables ordinary questions about the
 * selected database. Gemini remains an optional semantic planner for queries
 * this local layer cannot resolve safely.
 */
class NaturalLanguageQueryService
{
    /**
     * @param array<string, array<int, array{name:string,type:string}>> $schema
     * @return array<string,mixed>|null
     */
    public function resolve(string $question, array $schema, ?string $tableHint = null): ?array
    {
        $q = $this->normalize($question);
        $tables = array_keys($schema);

        if ($this->asksForTables($q)) {
            return ['kind' => 'tables', 'tables' => $tables];
        }

        $explicitTable = $this->findExplicitTable($question, $tables);
        $table = $explicitTable ?? (($tableHint && isset($schema[$tableHint])) ? $tableHint : null);

        if ($this->asksForCount($q)) {
            $table ??= $this->bestPeopleTable($tables);
            if ($table !== null) {
                return ['kind' => 'count', 'table' => $table];
            }
        }

        if ($table !== null && $this->asksForTableContents($q)) {
            return [
                'kind' => 'sample',
                'table' => $table,
                'select' => array_column($schema[$table], 'name'),
                'limit' => 20,
            ];
        }

        // Employee/person questions search ACROSS all relevant tables in the
        // selected database. A table is restricted only when the user explicitly
        // names it in the question. table_hint is a UI convenience, not a hard
        // database scope, so it must never hide a valid record in another table.
        if ($this->looksLikePeopleQuestion($q)) {
            $personName = $this->extractPersonName($question);

            if ($personName !== null) {
                $candidateTables = $explicitTable !== null ? [$explicitTable] : $tables;
                $searches = [];

                foreach ($candidateTables as $candidateTable) {
                    if (! isset($schema[$candidateTable])) continue;

                    $fields = array_column($schema[$candidateTable], 'name');
                    $nameFields = $this->bestNameFields($fields);
                    if ($nameFields === []) continue;

                    $select = $fields;
                    if ($this->asksForSalary($q)) {
                        $salaryFields = $this->salaryFields($fields);
                        // Keep name-bearing tables even when salary lives elsewhere.
                        // Their employee/national identifiers are needed for the
                        // second-hop search across related tables.
                        if ($salaryFields !== []) {
                            $select = array_values(array_unique(array_merge($nameFields, $salaryFields)));
                        }
                    }

                    $searches[] = [
                        'table' => $candidateTable,
                        'select' => $select,
                        'where_any' => array_map(
                            fn (string $field) => ['field' => $field, 'op' => 'like', 'value' => $personName],
                            $nameFields
                        ),
                    ];
                }

                if ($searches !== []) {
                    return [
                        'kind' => 'search_all',
                        'searches' => $searches,
                        'limit' => 20,
                        'answer_mode' => $this->asksForSalary($q) ? 'salary' : ($this->asksForExistence($q) ? 'exists' : 'rows'),
                        'person_name' => $personName,
                    ];
                }
            }
        }

        return null;
    }

    private function normalize(string $text): string
    {
        $text = strtolower(trim($text));
        $text = preg_replace('/[ًٌٍَُِّْـ]/u', '', $text) ?? $text;
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']);
        $text = str_replace(['؟', '?', '!', '،', ',', '.', ':', '"', "'"], ' ', $text);
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private function asksForTables(string $q): bool
    {
        return str_contains($q, 'ما الجداول')
            || str_contains($q, 'الجداول المتاحه')
            || str_contains($q, 'شنو الجداول')
            || str_contains($q, 'اي جداول')
            || str_contains($q, 'what tables')
            || str_contains($q, 'available tables')
            || str_contains($q, 'list tables');
    }

    private function asksForCount(string $q): bool
    {
        return preg_match('/(?:كم\s+عدد|عدد\s+(?:الموظف|الموظفين|المستخدم|المستخدمين|السجل|السجلات|الاشخاص)|كم\s+(?:موظف|موظفين|مستخدم|مستخدمين|سجل|سجلات))/u', $q) === 1
            || preg_match('/\b(?:how many|count of|record count|number of)\b/u', $q) === 1
            || (str_contains($q, 'عدد') && (str_contains($q, 'موظ') || str_contains($q, 'سجل') || str_contains($q, 'مستخدم')));
    }

    private function asksForTableContents(string $q): bool
    {
        return str_contains($q, 'محتوى جدول')
            || str_contains($q, 'محتويات جدول')
            || str_contains($q, 'اعرض بيانات')
            || str_contains($q, 'ارني بيانات')
            || str_contains($q, 'اعرض جدول')
            || str_contains($q, 'عرض جدول')
            || str_contains($q, 'بيانات جدول')
            || str_contains($q, 'what is in table')
            || str_contains($q, 'show table')
            || str_contains($q, 'table contents');
    }

    private function looksLikePeopleQuestion(string $q): bool
    {
        return str_contains($q, 'موظ')
            || str_contains($q, 'راتب')
            || str_contains($q, 'اسم')
            || str_contains($q, 'employee')
            || str_contains($q, 'staff')
            || str_contains($q, 'salary');
    }

    private function asksForSalary(string $q): bool
    {
        return str_contains($q, 'راتب') || str_contains($q, 'salary') || str_contains($q, 'pay');
    }

    private function asksForExistence(string $q): bool
    {
        return str_contains($q, 'هل يوجد')
            || str_contains($q, 'هل موجود')
            || str_contains($q, 'موجود')
            || str_contains($q, 'is there')
            || str_contains($q, 'exists');
    }

    /** @param string[] $tables */
    private function findExplicitTable(string $question, array $tables): ?string
    {
        foreach ($tables as $table) {
            if (stripos($question, $table) !== false) {
                return $table;
            }
        }
        return null;
    }

    /** @param string[] $tables */
    private function bestPeopleTable(array $tables): ?string
    {
        $best = null;
        $bestScore = 0;
        foreach ($tables as $table) {
            $name = strtolower($table);
            $compact = preg_replace('/[^a-z0-9\p{Arabic}]+/u', '', $name) ?? $name;
            $score = 0;
            foreach ([
                'employees' => 16, 'employee' => 15, 'contractedemp' => 15,
                'staff' => 14, 'personnel' => 14, 'emp' => 12, 'worker' => 10,
                'موظف' => 16, 'الموظفين' => 16, 'كادر' => 12,
                'users' => 7, 'user' => 6, 'مستخدم' => 6,
            ] as $needle => $weight) {
                if (str_contains($compact, $needle) || str_contains($name, $needle)) {
                    $score = max($score, $weight);
                }
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $table;
            }
        }
        return $bestScore > 0 ? $best : null;
    }

    /** @param string[] $fields @return string[] */
    private function bestNameFields(array $fields): array
    {
        $scored = [];
        foreach ($fields as $field) {
            $n = strtolower($field);
            $compact = preg_replace('/[^a-z0-9\p{Arabic}]+/u', '', $n) ?? $n;
            $score = 0;
            foreach ([
                'fullname' => 20, 'employeename' => 19, 'empname' => 18,
                'name1' => 17, 'name2' => 16, 'name3' => 15, 'name4' => 14,
                'name' => 13, 'firstname' => 12, 'lastname' => 11,
                'الاسم' => 18, 'اسم' => 15,
            ] as $needle => $weight) {
                if (str_contains($compact, $needle)) $score = max($score, $weight);
            }
            if ($score > 0) $scored[$field] = $score;
        }
        arsort($scored);
        return array_slice(array_keys($scored), 0, 6);
    }

    /** @param string[] $fields @return string[] */
    private function salaryFields(array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $n = strtolower($field);
            $compact = preg_replace('/[^a-z0-9\p{Arabic}]+/u', '', $n) ?? $n;
            if (preg_match('/salary|basesalary|netsalary|pay|wage|راتب|الصافي|الراتب/u', $compact)) {
                $out[] = $field;
            }
        }
        return $out;
    }

    private function extractPersonName(string $question): ?string
    {
        $clean = trim(preg_replace('/[؟?!،,.]+/u', ' ', $question) ?? $question);

        $patterns = [
            '/(?:باسم|اسم)\s+([\p{Arabic}A-Za-z][\p{Arabic}A-Za-z\s\-]{1,80})/u',
            '/(?:راتب|salary\s+of)\s+([\p{Arabic}A-Za-z][\p{Arabic}A-Za-z\s\-]{1,80})/ui',
            '/(?:employee|staff)\s+(?:named\s+)?([A-Za-z][A-Za-z\s\-]{1,80})/ui',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $clean, $m)) {
                $candidate = trim($m[1]);
                $candidate = preg_replace('/\s+(?:موجود|المسجل|في النظام|in the system).*$/ui', '', $candidate) ?? $candidate;
                if ($candidate !== '') return trim($candidate);
            }
        }

        return null;
    }
}

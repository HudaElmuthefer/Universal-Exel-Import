<?php

namespace App\Services\Import;

/**
 * Decides how an import row relates to existing data without treating
 * "same business key" as an automatic duplicate. Supports complementing
 * partial records (same employee ID, different columns from another file)
 * while still blocking exact re-imports and conflicting overwrites.
 */
class ImportDuplicateService
{
    /** @var string[] */
    private const BUSINESS_KEY_FIELDS = [
        'EmpID', 'EmployeeID', 'EmployeeId', 'emp_id', 'employee_id',
        'PersonID', 'StaffID', 'NationalID', 'CardNo', 'Code',
    ];

    /** Target field names (case-insensitive) that look like a full-name column. */
    private const NAME_FIELD_PATTERN = '/^(full[_ ]?name|name|emp(loyee)?[_ ]?name|person[_ ]?name|الاسم([_ ]الكامل)?|اسم)$/iu';

    /**
     * @param array<string, string|null> $mappedFields
     * @param string[] $primaryKeys
     * @param array<int, array{name:string,columns:string[],unique:bool}> $indexes
     * @return array<string, string>
     */
    public function resolveLookupColumns(array $mappedFields, array $primaryKeys, array $indexes): array
    {
        $pkMatch = $this->columnsWithValues($mappedFields, $primaryKeys);
        if (! empty($pkMatch) && count($pkMatch) === count($primaryKeys)) {
            return $pkMatch;
        }

        $indexCandidates = [];
        foreach ($indexes as $index) {
            if (! ($index['unique'] ?? false)) {
                continue;
            }
            $match = $this->columnsWithValues($mappedFields, $index['columns'] ?? []);
            if (! empty($match) && count($match) === count($index['columns'] ?? [])) {
                $indexCandidates[] = $match;
            }
        }

        if (! empty($indexCandidates)) {
            usort($indexCandidates, fn ($a, $b) => count($a) <=> count($b));

            return $indexCandidates[0];
        }

        foreach (self::BUSINESS_KEY_FIELDS as $field) {
            if (isset($mappedFields[$field]) && $this->hasValue($mappedFields[$field])) {
                return [$field => (string) $mappedFields[$field]];
            }
        }

        foreach (array_keys($mappedFields) as $field) {
            if (preg_match('/(emp|employee|staff|person).*id$/i', $field) === 1 && $this->hasValue($mappedFields[$field])) {
                return [$field => (string) $mappedFields[$field]];
            }
        }

        return [];
    }

    /**
     * Explicit, user-chosen key columns (set in the column-mapping step),
     * e.g. employee number or national ID. Takes priority over everything
     * else because the user told us it's more precise than the name -- but
     * only once every one of the chosen fields actually has a value on this
     * row, otherwise we fall back to the next strategy.
     *
     * @param array<string, string|null> $mappedFields
     * @param string[] $matchKeyFields
     * @return array<string, string>
     */
    public function resolveExplicitKeyColumns(array $mappedFields, array $matchKeyFields): array
    {
        if ($matchKeyFields === []) {
            return [];
        }

        return $this->columnsWithValues($mappedFields, $matchKeyFields);
    }

    /**
     * Which target field(s) represent the "full name" for matching
     * purposes. An explicit list (from the mapping step UI) always wins --
     * this is also how a name split across several columns (first/father/
     * grandfather) is declared, by passing all of them in order. With no
     * explicit list, fall back to a single field whose name looks like a
     * name column.
     *
     * @param string[] $targetFieldNames
     * @param string[] $explicitNameMatchFields
     * @return string[]
     */
    public function detectNameMatchFields(array $targetFieldNames, array $explicitNameMatchFields): array
    {
        if ($explicitNameMatchFields !== []) {
            return array_values(array_intersect($explicitNameMatchFields, $targetFieldNames));
        }

        foreach ($targetFieldNames as $field) {
            if (preg_match(self::NAME_FIELD_PATTERN, $field) === 1) {
                return [$field];
            }
        }

        return [];
    }

    /**
     * @param array<string, string|null> $mappedFields
     * @param array<string, mixed>|null $existing
     * @param array<string, string> $lookupColumns
     * @return array{
     *   status: string,
     *   update_fields: array<string, string>,
     *   conflicts: string[],
     *   existing_summary: ?string
     * }
     */
    public function classify(array $mappedFields, ?array $existing, array $lookupColumns): array
    {
        if ($existing === null) {
            return [
                'status' => 'new',
                'update_fields' => [],
                'conflicts' => [],
                'existing_summary' => null,
            ];
        }

        $updateFields = [];
        $conflicts = [];
        $importHasValues = false;

        foreach ($mappedFields as $field => $value) {
            if (! $this->hasValue($value)) {
                continue;
            }
            $importHasValues = true;

            if (! array_key_exists($field, $existing)) {
                $updateFields[$field] = (string) $value;
                continue;
            }

            $existingValue = $existing[$field];
            if (! $this->hasValue($existingValue)) {
                $updateFields[$field] = (string) $value;
            } elseif ($this->valuesEqual($existingValue, $value)) {
                continue;
            } else {
                $conflicts[] = $field;
            }
        }

        $lookupSummary = implode(', ', array_map(
            fn ($col, $val) => "{$col}: {$val}",
            array_keys($lookupColumns),
            array_values($lookupColumns)
        ));

        if (! empty($conflicts)) {
            return [
                'status' => 'conflict',
                'update_fields' => [],
                'conflicts' => $conflicts,
                'existing_summary' => "تعارض في الحقول: " . implode(', ', $conflicts) . " — {$lookupSummary}",
            ];
        }

        if (! empty($updateFields)) {
            return [
                'status' => 'merge',
                'update_fields' => $updateFields,
                'conflicts' => [],
                'existing_summary' => "إكمال بيانات موجودة — {$lookupSummary}",
            ];
        }

        if ($importHasValues) {
            return [
                'status' => 'duplicate',
                'update_fields' => [],
                'conflicts' => [],
                'existing_summary' => "بيانات مطابقة تماماً — {$lookupSummary}",
            ];
        }

        return [
            'status' => 'duplicate',
            'update_fields' => [],
            'conflicts' => [],
            'existing_summary' => "لا توجد بيانات جديدة — {$lookupSummary}",
        ];
    }

    /**
     * @param array<string, string|null> $mappedFields
     * @param array<string, string|null> $priorFields
     * @return array{status:string,update_fields:array<string,string>,conflicts:string[]}
     */
    public function classifyWithinFile(array $mappedFields, array $priorFields): array
    {
        return $this->classify($mappedFields, $priorFields, []);
    }

    /**
     * @param array<string, string|null> $mappedFields
     * @param string[] $columns
     * @return array<string, string>
     */
    private function columnsWithValues(array $mappedFields, array $columns): array
    {
        $match = [];
        foreach ($columns as $column) {
            if (! isset($mappedFields[$column]) || ! $this->hasValue($mappedFields[$column])) {
                return [];
            }
            $match[$column] = (string) $mappedFields[$column];
        }

        return $match;
    }

    private function hasValue(mixed $value): bool
    {
        return $value !== null && trim((string) $value) !== '';
    }

    private function valuesEqual(mixed $a, mixed $b): bool
    {
        $left = trim((string) $a);
        $right = trim((string) $b);

        if ($left === $right) {
            return true;
        }

        if (is_numeric($left) && is_numeric($right)) {
            return (float) $left == (float) $right;
        }

        return mb_strtolower($left) === mb_strtolower($right);
    }
}

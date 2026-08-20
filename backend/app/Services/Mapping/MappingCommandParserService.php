<?php

namespace App\Services\Mapping;

/**
 * Parses natural-language mapping edit commands without calling Gemini.
 * Uses semantic name matching plus several Arabic/English command patterns.
 */
class MappingCommandParserService
{
    /** @var string[] */
    private const FILLER_WORDS = [
        'please', 'the', 'a', 'an', 'this', 'that', 'my', 'from', 'of',
        'من', 'في', 'على', 'عن', 'ل', 'و', 'ال', 'هذا', 'هذه', 'الى', 'إلى',
        'عمود', 'حقل', 'column', 'field', 'excel', 'table', 'جدول',
    ];

    /** @var string[] */
    private const REASSIGN_VERBS = [
        'اضف', 'أضف', 'اربط', 'ربط', 'حط', 'حطّ', 'اجعل', 'اجعلها', 'خلّ', 'خلي',
        'سوّ', 'سوی', 'غيّر', 'غير', 'assign', 'map', 'link', 'connect', 'put', 'move', 'set',
    ];

    public function __construct(
        private SemanticNameMatcher $matcher,
        private ColumnMatchingService $columnMatcher,
    ) {}

    /**
     * @param string[] $excelColumns
     * @param array<int, array{name:string,type:string,nullable?:bool}>|string[] $targetFields
     * @param array{last_excel_column?:?string,pending_split?:bool} $context
     * @return array<string, mixed>|null
     */
    public function parse(string $command, array $excelColumns, array $targetFields, array $context = []): ?array
    {
        $command = trim($command);
        if ($command === '') {
            return null;
        }

        $excelColumns = array_values(array_filter(
            $excelColumns,
            fn ($c) => $c !== null && trim((string) $c) !== ''
        ));
        $targetFieldNames = $this->fieldNames($targetFields);
        $lastColumn = isset($context['last_excel_column']) && is_string($context['last_excel_column'])
            ? $context['last_excel_column']
            : null;
        $pendingSplit = (bool) ($context['pending_split'] ?? false);

        $splitStrategies = [
            fn () => $this->parseSplitFollowUp($command, $excelColumns, $targetFieldNames, $lastColumn, $pendingSplit),
            fn () => $this->parseSplit($command, $excelColumns, $targetFieldNames),
        ];

        if ($this->startsWithSplitVerb($command) || $pendingSplit) {
            foreach ($splitStrategies as $strategy) {
                $result = $strategy();
                if ($result !== null) {
                    return $this->attachContext($result, $lastColumn);
                }
            }

            return null;
        }

        foreach ([
            fn () => $this->parseAutoMap($command, $excelColumns, $targetFields),
            ...$splitStrategies,
            fn () => $this->parseReassignPatterns($command, $excelColumns, $targetFieldNames),
            fn () => $this->parseDelimiterPair($command, $excelColumns, $targetFieldNames),
            fn () => $this->parseEmbeddedPair($command, $excelColumns, $targetFieldNames),
        ] as $strategy) {
            $result = $strategy();
            if ($result !== null) {
                return $this->attachContext($result, $lastColumn);
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function attachContext(array $result, ?string $previousColumn): array
    {
        $action = $result['action'] ?? 'unknown';
        $column = $result['excel_column'] ?? null;

        if ($action === 'split' && is_string($column)) {
            $result['context_update'] = [
                'last_excel_column' => $column,
                'pending_split' => false,
            ];

            return $result;
        }

        if ($action === 'pending_split' && is_string($column)) {
            $result['context_update'] = [
                'last_excel_column' => $column,
                'pending_split' => true,
            ];

            return $result;
        }

        if ($action === 'reassign' && is_string($column)) {
            $result['context_update'] = [
                'last_excel_column' => $column,
                'pending_split' => false,
            ];

            return $result;
        }

        if ($action === 'ambiguous' && is_string($column)) {
            $result['context_update'] = [
                'last_excel_column' => $column,
                'pending_split' => false,
            ];

            return $result;
        }

        if ($previousColumn !== null) {
            $result['context_update'] = [
                'last_excel_column' => $previousColumn,
                'pending_split' => $action === 'pending_split',
            ];
        }

        return $result;
    }

    private function startsWithSplitVerb(string $command): bool
    {
        return (bool) preg_match('/^(?:قسّ?م|قسم|split|divide)\b/ui', $command);
    }

    /**
     * @param string[] $excelColumns
     * @param string[] $targetFieldNames
     */
    private function parseSplitFollowUp(
        string $command,
        array $excelColumns,
        array $targetFieldNames,
        ?string $lastColumn,
        bool $pendingSplit
    ): ?array {
        if (preg_match('/^(?:قسّ?م|قسم|split|divide)\s*(?:ه|ها|هم|it|this|that|ذلك)?\s*(?:الى|إلى|الى|to|into|:)\s*(.+)$/ui', $command, $matches)) {
            $column = $lastColumn ?? $this->resolveColumnFromContext($excelColumns, $lastColumn);

            return $this->buildSplitFromFieldList($column, trim($matches[1]), $targetFieldNames, $excelColumns);
        }

        if ($lastColumn !== null && preg_match('/^(?:الى|إلى|to|into|:)\s*(.+)$/ui', $command, $matches)) {
            return $this->buildSplitFromFieldList($lastColumn, trim($matches[1]), $targetFieldNames, $excelColumns);
        }

        if ($pendingSplit && $lastColumn !== null && $this->looksLikeFieldList($command)) {
            return $this->buildSplitFromFieldList($lastColumn, $command, $targetFieldNames, $excelColumns);
        }

        return null;
    }

    private function looksLikeFieldList(string $command): bool
    {
        if (preg_match('/[,،;|]/u', $command)) {
            return true;
        }

        return (bool) preg_match('/(?:^|\s)(?:name\s*\d+|name\d+|mname\s*\d+|mname\d+)/iu', $command);
    }

    /**
     * @param string[] $excelColumns
     * @param string[] $targetFieldNames
     */
    private function buildSplitFromFieldList(?string $column, string $fieldsPart, array $targetFieldNames, array $excelColumns): ?array
    {
        if ($column === null || ! in_array($column, $excelColumns, true)) {
            return null;
        }

        $fieldsResult = $this->resolveFieldsList($fieldsPart, $targetFieldNames);
        if (($fieldsResult['status'] ?? '') === 'ambiguous') {
            return [
                'action' => 'ambiguous',
                'ambiguous_kind' => 'target_field',
                'excel_column' => $column,
                'target_fields' => [],
                'choices' => $fieldsResult['choices'] ?? [],
                'delimiter' => null,
                'positions' => null,
                'explanation' => $fieldsResult['needle'] ?? null,
                'confidence' => 0.85,
            ];
        }

        $fields = $fieldsResult['fields'] ?? [];
        if (count($fields) < 2) {
            return null;
        }

        return $this->splitResult($column, $fields, 0.9);
    }

    /** @param string[] $excelColumns */
    private function resolveColumnFromContext(array $excelColumns, ?string $lastColumn): ?string
    {
        if ($lastColumn !== null && in_array($lastColumn, $excelColumns, true)) {
            return $lastColumn;
        }

        return null;
    }

    /**
     * @param string[] $excelColumns
     * @param array<int, array{name:string,type:string,nullable?:bool}>|string[] $targetFields
     * @return array{action:string, excel_column:?string, target_fields:string[], delimiter:?string, positions:?array<int>, explanation:?string, confidence:float, batch_mappings?:array<int,array{excel_column:string,target_field:string,confidence:float}>}|null
     */
    private function parseAutoMap(string $command, array $excelColumns, array $targetFields): ?array
    {
        if (! preg_match('/^(?:اطابق|طابق|اكتشف|استكشف|auto\s*map|match\s*all|map\s*all|discover)\b/ui', $command)) {
            return null;
        }

        $targetFieldNames = $this->fieldNames($targetFields);
        $targetFieldObjects = array_map(fn ($name) => ['name' => $name, 'type' => 'string', 'nullable' => true], $targetFieldNames);
        $discovered = $this->columnMatcher->discover($excelColumns, $targetFieldObjects);

        if ($discovered === []) {
            return null;
        }

        return [
            'action' => 'batch_reassign',
            'excel_column' => null,
            'target_fields' => [],
            'delimiter' => null,
            'positions' => null,
            'explanation' => null,
            'confidence' => 0.85,
            'batch_mappings' => $discovered,
        ];
    }

    /**
     * @param string[] $excelColumns
     * @param string[] $targetFieldNames
     * @return array{action:string, excel_column:?string, target_fields:string[], delimiter:?string, positions:?array<int>, explanation:?string, confidence:float}|null
     */
    private function parseReassignPatterns(string $command, array $excelColumns, array $targetFieldNames): ?array
    {
        $patterns = [
            '/^(?:'. $this->verbPattern() .')\s+(.+?)\s+(?:الى|إلى|الى|ل|ب|with|to|into|in|في)\s+(.+)$/ui',
            '/^(.+?)\s*(?:->|→|=>|←|<-|=\s*)\s*(.+)$/u',
            '/^(?:عمود|column)\s+(.+?)\s+(?:الى|إلى|الى|to|into|in|في)\s+(?:حقل|field)?\s*(.+)$/ui',
            '/^(?:حقل|field)\s+(.+?)\s+(?:الى|إلى|الى|to|from|from column)\s+(?:عمود|column)?\s*(.+)$/ui',
        ];

        foreach ($patterns as $pattern) {
            if (! preg_match($pattern, $command, $matches)) {
                continue;
            }

            $left = trim($matches[1]);
            $right = trim($matches[2]);

            if (preg_match('/^(?:حقل|field)/ui', $left)) {
                $fieldState = $this->materializeResolution($this->resolveFieldDetailed($left, $targetFieldNames), $targetFieldNames, 'target_field');
                $columnState = $this->materializeResolution($this->resolveColumnDetailed($right, $excelColumns), $excelColumns, 'excel_column');
            } else {
                $columnState = $this->materializeResolution($this->resolveColumnDetailed($left, $excelColumns), $excelColumns, 'excel_column');
                $fieldState = $this->materializeResolution($this->resolveFieldDetailed($right, $targetFieldNames), $targetFieldNames, 'target_field');
            }

            $result = $this->buildPairResult($columnState, $fieldState, 0.9);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /**
     * Finds column and field names embedded anywhere in free-form text.
     *
     * @param string[] $excelColumns
     * @param string[] $targetFieldNames
     */
    private function parseEmbeddedPair(string $command, array $excelColumns, array $targetFieldNames): ?array
    {
        $columnHit = $this->matcher->findNameInText($command, $excelColumns);
        if ($columnHit === null) {
            return null;
        }

        $remainder = trim(str_ireplace($columnHit['name'], '', $command));
        $remainder = trim($this->stripFillers($remainder));
        $fieldState = $this->materializeResolution(
            $this->resolveFieldDetailed($remainder !== '' ? $remainder : $command, $targetFieldNames),
            $targetFieldNames,
            'target_field'
        );

        if ($fieldState === null) {
            $fieldHit = $this->matcher->findNameInText($command, $targetFieldNames);
            if ($fieldHit !== null && strcasecmp($fieldHit['name'], $columnHit['name']) !== 0) {
                $fieldState = ['kind' => 'target_field', 'status' => 'resolved', 'name' => $fieldHit['name']];
            }
        }

        $columnState = ['kind' => 'excel_column', 'status' => 'resolved', 'name' => $columnHit['name']];
        $confidence = min(0.92, ($columnHit['confidence'] + 0.9) / 2);

        return $this->buildPairResult($columnState, $fieldState, $confidence);
    }

    /**
     * @param string[] $excelColumns
     * @param string[] $targetFieldNames
     */
    private function parseDelimiterPair(string $command, array $excelColumns, array $targetFieldNames): ?array
    {
        $normalized = preg_replace('/\b(?:'. $this->verbPattern() .')\b/ui', ' ', $command) ?? $command;
        $normalized = preg_replace('/(?:->|→|=>|←|<-|،|,|\||\/)/u', '|', $normalized) ?? $normalized;

        if (! str_contains($normalized, '|')) {
            $parts = preg_split('/\s+(?:الى|إلى|to|into|in|في)\s+/ui', $normalized, 2);
            if (count($parts) !== 2) {
                return null;
            }
            [$left, $right] = $parts;
        } else {
            [$left, $right] = array_map('trim', explode('|', $normalized, 2));
        }

        $columnState = $this->materializeResolution($this->resolveColumnDetailed($left, $excelColumns), $excelColumns, 'excel_column');
        if ($columnState === null) {
            $columnState = $this->materializeResolution($this->resolveColumnDetailed($right, $excelColumns), $excelColumns, 'excel_column');
        }

        $fieldState = $this->materializeResolution($this->resolveFieldDetailed($right, $targetFieldNames), $targetFieldNames, 'target_field');
        if ($fieldState === null) {
            $fieldState = $this->materializeResolution($this->resolveFieldDetailed($left, $targetFieldNames), $targetFieldNames, 'target_field');
        }

        return $this->buildPairResult($columnState, $fieldState, 0.87);
    }

    /**
     * @param string[] $excelColumns
     * @param string[] $targetFieldNames
     */
    private function parseSplit(string $command, array $excelColumns, array $targetFieldNames): ?array
    {
        $patterns = [
            '/^(?:قسّ?م|قسم|split|divide)\s+(?:عمود\s+|حقل\s+)?(.+?)\s+(?:الى|إلى|الى|to|into|on|:)\s+(.+)$/ui',
            '/^(?:قسّ?م|split)\s+(.+?)\s+(?:على|over|across)\s+(.+)$/ui',
        ];

        foreach ($patterns as $pattern) {
            if (! preg_match($pattern, $command, $matches)) {
                continue;
            }

            $column = $this->resolveColumn(trim($matches[1]), $excelColumns);
            if ($column === null) {
                continue;
            }

            $result = $this->buildSplitFromFieldList($column, trim($matches[2]), $targetFieldNames, $excelColumns);
            if ($result !== null) {
                return $result;
            }
        }

        if (preg_match('/^(?:قسّ?م|قسم|split|divide)\s+(?:عمود\s+|حقل\s+)?(.+)$/ui', $command, $matches)) {
            $columnPart = trim($matches[1]);
            if (preg_match('/(?:الى|إلى|to|into|:)/ui', $columnPart)) {
                return null;
            }

            $column = $this->resolveColumn($columnPart, $excelColumns);
            if ($column === null) {
                return null;
            }

            $defaultFields = $this->defaultNameSplitFields($targetFieldNames);
            if (count($defaultFields) >= 2) {
                return $this->splitResult($column, $defaultFields, 0.86);
            }

            return [
                'action' => 'pending_split',
                'excel_column' => $column,
                'target_fields' => [],
                'delimiter' => null,
                'positions' => null,
                'explanation' => 'needs_field_list',
                'confidence' => 0.8,
            ];
        }

        return null;
    }

    /**
     * @param string[] $targetFieldNames
     * @return array{status:string, fields?:string[], choices?:string[], needle?:string}
     */
    private function resolveFieldsList(string $fieldsPart, array $targetFieldNames): array
    {
        $fieldsPart = trim($fieldsPart);
        $fieldsPart = preg_replace('/^(?:حقول|fields|to|into|the)\s*/ui', '', $fieldsPart) ?? $fieldsPart;

        $rawTokens = preg_split('/\s*,\s*/u', $fieldsPart, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($rawTokens) === 1) {
            $rawTokens = preg_split('/[\s،、|]+/u', $fieldsPart, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $resolvedFields = [];
        foreach ($rawTokens as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }

            $fieldState = $this->materializeResolution(
                $this->resolveFieldDetailed($token, $targetFieldNames),
                $targetFieldNames,
                'target_field'
            );

            if ($fieldState === null) {
                return ['status' => 'failed'];
            }

            if (($fieldState['status'] ?? '') === 'ambiguous') {
                return [
                    'status' => 'ambiguous',
                    'choices' => $fieldState['choices'] ?? [],
                    'needle' => $fieldState['needle'] ?? $token,
                ];
            }

            $field = $fieldState['name'];
            if (! in_array($field, $resolvedFields, true)) {
                $resolvedFields[] = $field;
            }
        }

        return ['status' => 'resolved', 'fields' => $resolvedFields];
    }

    /** @param string[] $targetFieldNames */
    private function defaultNameSplitFields(array $targetFieldNames): array
    {
        $fields = [];
        for ($i = 1; $i <= 4; $i++) {
            $resolved = $this->matcher->resolveNameDetailed("name{$i}", $targetFieldNames);
            if ($resolved === null) {
                continue;
            }
            if (($resolved['status'] ?? '') === 'resolved') {
                $fields[] = $resolved['name'];
                continue;
            }
            if (($resolved['status'] ?? '') === 'ambiguous') {
                $picked = $this->matcher->pickChoice("name{$i}", $resolved['choices'] ?? []);
                if ($picked !== null) {
                    $fields[] = $picked;
                }
            }
        }

        return $fields;
    }

    /** @param string[] $fields */
    private function splitResult(string $column, array $fields, float $confidence): array
    {
        return [
            'action' => 'split',
            'excel_column' => $column,
            'target_fields' => $fields,
            'delimiter' => ' ',
            'positions' => null,
            'explanation' => null,
            'confidence' => round($confidence, 2),
        ];
    }

    /** @param string[] $candidates */
    private function resolveColumnDetailed(string $needle, array $candidates): ?array
    {
        return $this->matcher->resolveNameDetailed($this->stripFillers($needle), $candidates);
    }

    /** @param string[] $candidates */
    private function resolveFieldDetailed(string $needle, array $candidates): ?array
    {
        $needle = preg_replace('/^(?:حقل|field)\s*/ui', '', $needle) ?? $needle;

        return $this->matcher->resolveNameDetailed($this->stripFillers($needle), $candidates);
    }

    /**
     * @param array{status:string,name?:string,choices?:string[]} $result
     * @param string[] $candidates
     */
    private function materializeResolution(?array $result, array $candidates, string $kind): ?array
    {
        if ($result === null) {
            return null;
        }
        if (($result['status'] ?? '') === 'resolved') {
            return ['kind' => $kind, 'status' => 'resolved', 'name' => $result['name']];
        }
        if (($result['status'] ?? '') === 'ambiguous') {
            return [
                'kind' => $kind,
                'status' => 'ambiguous',
                'choices' => array_values(array_intersect($result['choices'] ?? [], $candidates)),
                'needle' => $result['needle'] ?? null,
            ];
        }

        return null;
    }

    /**
     * @return array{action:string, excel_column:?string, target_fields:string[], delimiter:?string, positions:?array<int>, explanation:?string, confidence:float, ambiguous_kind?:string, choices?:string[]}|null
     */
    private function buildPairResult(?array $columnState, ?array $fieldState, float $confidence = 0.9): ?array
    {
        if ($columnState === null || $fieldState === null) {
            return null;
        }

        if (($columnState['status'] ?? '') === 'ambiguous') {
            return [
                'action' => 'ambiguous',
                'ambiguous_kind' => 'excel_column',
                'excel_column' => null,
                'target_fields' => ($fieldState['status'] ?? '') === 'resolved' ? [$fieldState['name']] : [],
                'pending_target_field' => ($fieldState['status'] ?? '') === 'resolved' ? $fieldState['name'] : null,
                'choices' => $columnState['choices'] ?? [],
                'delimiter' => null,
                'positions' => null,
                'explanation' => null,
                'confidence' => 0.85,
            ];
        }

        if (($fieldState['status'] ?? '') === 'ambiguous') {
            return [
                'action' => 'ambiguous',
                'ambiguous_kind' => 'target_field',
                'excel_column' => $columnState['name'],
                'target_fields' => [],
                'choices' => $fieldState['choices'] ?? [],
                'delimiter' => null,
                'positions' => null,
                'explanation' => null,
                'confidence' => 0.85,
            ];
        }

        if (($columnState['status'] ?? '') === 'resolved' && ($fieldState['status'] ?? '') === 'resolved') {
            return $this->reassign($columnState['name'], $fieldState['name'], $confidence);
        }

        return null;
    }

    /** @param string[] $candidates */
    private function resolveColumn(string $needle, array $candidates): ?string
    {
        $resolved = $this->matcher->resolveName($this->stripFillers($needle), $candidates);

        return $resolved['name'] ?? null;
    }

    /** @param string[] $candidates */
    private function resolveField(string $needle, array $candidates): ?string
    {
        $needle = preg_replace('/^(?:حقل|field)\s*/ui', '', $needle) ?? $needle;
        $resolved = $this->matcher->resolveName($this->stripFillers($needle), $candidates);

        return $resolved['name'] ?? null;
    }

    private function stripFillers(string $text): string
    {
        $pattern = '/\b(?:'. implode('|', array_map(fn ($w) => preg_quote($w, '/'), self::FILLER_WORDS)) .')\b/ui';

        return trim(preg_replace($pattern, ' ', $text) ?? $text);
    }

    private function verbPattern(): string
    {
        return implode('|', array_map(fn ($v) => preg_quote($v, '/'), self::REASSIGN_VERBS));
    }

    /** @return array{action:string, excel_column:string, target_fields:string[], delimiter:null, positions:null, explanation:null, confidence:float} */
    private function reassign(string $column, string $field, float $confidence): array
    {
        return [
            'action' => 'reassign',
            'excel_column' => $column,
            'target_fields' => [$field],
            'delimiter' => null,
            'positions' => null,
            'explanation' => null,
            'confidence' => round($confidence, 2),
        ];
    }

    /**
     * Completes a pending disambiguation when the user picks one option.
     *
     * @param array{excel_column:?string, ambiguous_kind:string, choices:string[], selected_choice:string} $context
     * @return array{action:string, excel_column:?string, target_fields:string[], delimiter:?string, positions:?array<int>, explanation:?string, confidence:float}|null
     */
    public function completeDisambiguation(array $context): ?array
    {
        $choices = $context['choices'] ?? [];
        $selected = $this->matcher->pickChoice((string) ($context['selected_choice'] ?? ''), $choices);
        if ($selected === null) {
            return null;
        }

        $kind = $context['ambiguous_kind'] ?? 'target_field';
        $excelColumn = $context['excel_column'] ?? null;

        if ($kind === 'excel_column') {
            $targetField = $context['pending_target_field'] ?? null;
            if ($targetField === null) {
                return null;
            }

            return $this->reassign($selected, (string) $targetField, 0.95);
        }

        if ($excelColumn === null) {
            return null;
        }

        return $this->reassign($excelColumn, $selected, 0.95);
    }

    /** @param array<int, array{name:string,type:string,nullable?:bool}>|string[] $targetFields */
    private function fieldNames(array $targetFields): array
    {
        if ($targetFields === []) {
            return [];
        }

        return is_string($targetFields[0] ?? null)
            ? array_map('strval', $targetFields)
            : array_column($targetFields, 'name');
    }
}

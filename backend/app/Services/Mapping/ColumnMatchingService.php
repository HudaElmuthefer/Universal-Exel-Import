<?php

namespace App\Services\Mapping;

/**
 * Deterministic column-mapping fallback, used whenever the AI provider is
 * unavailable (no API key, request failure, timeout) so the import flow
 * never blocks on AI availability.
 */
class ColumnMatchingService
{
    public function __construct(
        private SemanticNameMatcher $matcher,
        private PythonMappingClient $pythonMatcher,
    ) {}

    /**
     * @param string[] $sourceColumns
     * @param array<int, array{name:string,type:string,nullable:bool}> $targetFields
     * @param array<int, array<string, mixed>> $sampleRows
     * @return array<int, array{excel_column:string,target_field:?string,confidence:float,reason:string,transformation:?string}>
     */
    public function suggest(array $sourceColumns, array $targetFields, array $sampleRows = []): array
    {
        // Prefer the Python intelligence worker for bilingual/fuzzy matching.
        // If it is unavailable, preserve the original deterministic PHP path.
        $pythonSuggestions = $this->pythonMatcher->suggest($sourceColumns, $targetFields);
        if ($pythonSuggestions !== null) {
            return $pythonSuggestions;
        }

        $results = [];
        $targetNames = array_map(fn ($f) => $f['name'], $targetFields);
        $usedFields = [];

        foreach ($sourceColumns as $column) {
            if ($column === null || trim((string) $column) === '') {
                continue;
            }

            $sampleValue = $this->sampleValueForColumn($column, $sampleRows);
            $match = $this->matcher->matchColumnToField((string) $column, $targetNames, $sampleValue);

            if ($match !== null && ! in_array($match['field'], $usedFields, true)) {
                $usedFields[] = $match['field'];
                $results[] = [
                    'excel_column' => (string) $column,
                    'target_field' => $match['field'],
                    'confidence' => $match['confidence'],
                    'reason' => $match['reason'],
                    'transformation' => null,
                ];
                continue;
            }

            $results[] = [
                'excel_column' => (string) $column,
                'target_field' => null,
                'confidence' => 0.0,
                'reason' => 'no_confident_match',
                'transformation' => null,
            ];
        }

        return $results;
    }

    /**
     * @param string[] $sourceColumns
     * @param array<int, array{name:string,type:string,nullable:bool}> $targetFields
     * @param array<int, array<string, mixed>> $sampleRows
     * @return array<int, array{excel_column:string,target_field:string,confidence:float,reason:string}>
     */
    public function discover(array $sourceColumns, array $targetFields, array $sampleRows = [], float $minConfidence = 0.75): array
    {
        $targetNames = array_map(fn ($f) => $f['name'], $targetFields);
        $usedFields = [];
        $discovered = [];

        foreach ($sourceColumns as $column) {
            if ($column === null || trim((string) $column) === '') {
                continue;
            }

            $sampleValue = $this->sampleValueForColumn((string) $column, $sampleRows);
            $match = $this->matcher->matchColumnToField((string) $column, $targetNames, $sampleValue);
            if ($match === null || $match['confidence'] < $minConfidence) {
                continue;
            }
            if (in_array($match['field'], $usedFields, true)) {
                continue;
            }

            $usedFields[] = $match['field'];
            $discovered[] = [
                'excel_column' => (string) $column,
                'target_field' => $match['field'],
                'confidence' => $match['confidence'],
                'reason' => $match['reason'],
            ];
        }

        return $discovered;
    }

    /** @param array<int, array<string, mixed>> $sampleRows */
    private function sampleValueForColumn(string $column, array $sampleRows): ?string
    {
        foreach ($sampleRows as $row) {
            $value = $row[$column] ?? null;
            if ($value !== null && trim((string) $value) !== '') {
                return (string) $value;
            }
        }

        return null;
    }
}

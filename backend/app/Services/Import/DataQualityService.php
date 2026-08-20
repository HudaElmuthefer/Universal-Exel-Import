<?php

namespace App\Services\Import;

/**
 * Detects common data-quality issues in mapped cell values before import.
 * Never mutates data — only reports issues and a suggested cleaned value
 * for the user to approve explicitly in the preview step.
 */
class DataQualityService
{
    /** @var string[] Patterns for invisible / control characters */
    private const INVISIBLE_CHARS = "/[\x{00AD}\x{200B}\x{200C}\x{200D}\x{FEFF}\x{061C}\x{2060}]/u";

    /**
     * @return array{field:string, original:string, suggested:string, issues:string[]}|null
     */
    public function analyzeField(string $fieldName, string $value, ?string $fieldType = null): ?array
    {
        if ($value === '') {
            return null;
        }

        $issues = [];
        $suggested = $value;

        if ($suggested !== trim($suggested)) {
            $issues[] = 'trim_whitespace';
            $suggested = trim($suggested);
        }

        if (preg_match('/\s{2,}/u', $suggested)) {
            $issues[] = 'double_spaces';
            $suggested = preg_replace('/\s+/u', ' ', $suggested);
        }

        if ($this->hasArabicElongation($suggested)) {
            $issues[] = 'letter_elongation';
            $suggested = $this->normalizeArabicElongation($suggested);
        }

        if ($this->isNumericLikeType($fieldType)) {
            $numeric = $this->analyzeNumericValue($suggested);
            if (! empty($numeric['issues'])) {
                $issues = array_merge($issues, $numeric['issues']);
                $suggested = $numeric['suggested'];
            }
        } elseif ($this->isDateLikeType($fieldType)) {
            $date = $this->analyzeDateLikeValue($suggested);
            if (! empty($date['issues'])) {
                $issues = array_merge($issues, $date['issues']);
                $suggested = $date['suggested'];
            }
        }

        $issues = array_values(array_unique($issues));

        if (empty($issues) || $suggested === $value) {
            return null;
        }

        return [
            'field' => $fieldName,
            'original' => $value,
            'suggested' => $suggested,
            'issues' => $issues,
        ];
    }

    private function hasArabicElongation(string $value): bool
    {
        return (bool) preg_match('/ـ{2,}/u', $value)
            || (bool) preg_match('/([\x{0600}-\x{06FF}])\1{2,}/u', $value);
    }

    private function normalizeArabicElongation(string $value): string
    {
        $value = preg_replace('/ـ+/u', '', $value);
        return preg_replace('/([\x{0600}-\x{06FF}])\1{2,}/u', '$1', $value) ?? $value;
    }

    private function isNumericLikeType(?string $fieldType): bool
    {
        if ($fieldType === null) {
            return false;
        }
        $type = strtolower($fieldType);

        return str_contains($type, 'int')
            || str_contains($type, 'decimal')
            || str_contains($type, 'numeric')
            || str_contains($type, 'float')
            || str_contains($type, 'double')
            || str_contains($type, 'real')
            || str_contains($type, 'number')
            || str_contains($type, 'money');
    }

    private function isDateLikeType(?string $fieldType): bool
    {
        if ($fieldType === null) {
            return false;
        }
        $type = strtolower($fieldType);

        return str_contains($type, 'date') || str_contains($type, 'time');
    }

    /**
     * @return array{issues:string[], suggested:string}
     */
    private function analyzeNumericValue(string $value): array
    {
        $issues = [];
        $suggested = $value;

        if (preg_match(self::INVISIBLE_CHARS, $suggested)) {
            $issues[] = 'invisible_chars';
            $suggested = preg_replace(self::INVISIBLE_CHARS, '', $suggested) ?? $suggested;
        }

        if (preg_match('/[\x{0660}-\x{0669}\x{06F0}-\x{06F9}]/u', $suggested)) {
            $issues[] = 'arabic_digits';
            $suggested = $this->normalizeArabicDigits($suggested);
        }

        if (preg_match('/[^\d.\-+eE,\s]/u', $suggested)) {
            $issues[] = 'unexpected_chars';
            $suggested = preg_replace('/[^\d.\-+eE]/u', '', $suggested) ?? $suggested;
        }

        if (preg_match('/,\d/', $suggested) && ! str_contains($suggested, '.')) {
            $issues[] = 'wrong_decimal_separator';
            $suggested = str_replace(',', '.', $suggested);
        }

        return ['issues' => $issues, 'suggested' => $suggested];
    }

    /**
     * @return array{issues:string[], suggested:string}
     */
    private function analyzeDateLikeValue(string $value): array
    {
        $issues = [];
        $suggested = $value;

        if (preg_match(self::INVISIBLE_CHARS, $suggested)) {
            $issues[] = 'invisible_chars';
            $suggested = preg_replace(self::INVISIBLE_CHARS, '', $suggested) ?? $suggested;
        }

        if (preg_match('/[\x{0660}-\x{0669}\x{06F0}-\x{06F9}]/u', $suggested)) {
            $issues[] = 'arabic_digits';
            $suggested = $this->normalizeArabicDigits($suggested);
        }

        if (preg_match('/[^\d\-\/:.\\s]/u', $suggested)) {
            $issues[] = 'unexpected_chars';
        }

        return ['issues' => $issues, 'suggested' => $suggested];
    }

    private function normalizeArabicDigits(string $value): string
    {
        $eastern = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $latin = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        return str_replace(array_merge($eastern, $persian), array_merge($latin, $latin), $value);
    }
}

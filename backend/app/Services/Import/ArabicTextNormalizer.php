<?php

namespace App\Services\Import;

/**
 * Normalizes a name string for fuzzy matching only (never for display or
 * storage): trims, collapses whitespace, strips Arabic diacritics/tatweel,
 * and unifies common Arabic letter-shape variants (alef forms, ya/alef-
 * maksura, ta-marbuta/ha) so the same person typed two different ways
 * ("أحمد  محمد" vs "احمد محمد") normalizes to the same key.
 */
class ArabicTextNormalizer
{
    /** Arabic diacritics (tashkeel) and the tatweel elongation character. */
    private const DIACRITICS = '/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06DC}\x{06DF}-\x{06E8}\x{06EA}-\x{06ED}\x{0640}]/u';

    public function normalize(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $value = preg_replace(self::DIACRITICS, '', $value) ?? $value;
        $value = preg_replace('/[إأآا]/u', 'ا', $value) ?? $value;
        $value = str_replace('ى', 'ي', $value);
        $value = str_replace('ة', 'ه', $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return mb_strtolower(trim($value));
    }

    /**
     * Join a set of mapped field values (in the given field order) into one
     * normalized string. Used both for an unsplit "full name" field and for
     * a name split across several target fields (first/father/grandfather).
     *
     * @param array<string, string|null> $mappedFields
     * @param string[] $fieldNames
     */
    public function normalizedJoin(array $mappedFields, array $fieldNames): string
    {
        $parts = [];
        foreach ($fieldNames as $field) {
            $value = $mappedFields[$field] ?? null;
            if ($value !== null && trim((string) $value) !== '') {
                $parts[] = trim((string) $value);
            }
        }

        if ($parts === []) {
            return '';
        }

        return $this->normalize(implode(' ', $parts));
    }
}

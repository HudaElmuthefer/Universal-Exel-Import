<?php

namespace App\Services\Mapping;

/**
 * Splits personal names on whitespace while keeping Arabic "عبد" (and Latin
 * "Abd") glued to the following token — e.g. "عبد الباقي" stays one part,
 * not ["عبد", "الباقي"].
 */
class ArabicNameSplitService
{
    /** @var string[] tokens that must merge with the next word */
    private const MERGE_WITH_NEXT = [
        'عبد',
        'abd',
    ];

    /**
     * @return string[]
     */
    public function split(string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            return [];
        }

        $tokens = preg_split('/\s+/u', $value, -1, PREG_SPLIT_NO_EMPTY);
        if ($tokens === false || count($tokens) === 0) {
            return [$value];
        }

        $parts = [];
        $i = 0;
        $count = count($tokens);

        while ($i < $count) {
            $token = $tokens[$i];

            if ($this->shouldMergeWithNext($token) && $i + 1 < $count) {
                $parts[] = $token . ' ' . $tokens[$i + 1];
                $i += 2;
                continue;
            }

            $parts[] = $token;
            $i++;
        }

        return $parts;
    }

    private function shouldMergeWithNext(string $token): bool
    {
        $normalized = trim($token);
        if ($normalized === '') {
            return false;
        }

        if (in_array($this->normalizeLatin($normalized), self::MERGE_WITH_NEXT, true)) {
            return true;
        }

        return $normalized === 'عبد';
    }

    private function normalizeLatin(string $token): string
    {
        if (! preg_match('/^[A-Za-z]+$/', $token)) {
            return $token;
        }

        return strtolower($token);
    }
}

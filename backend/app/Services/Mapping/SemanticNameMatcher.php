<?php

namespace App\Services\Mapping;

/**
 * Shared semantic matching for Excel headers and DB field names.
 * Handles Arabic/English labels, case, spaces, token reordering,
 * synonym dictionaries, ambiguity detection, and sample-value hints.
 */
class SemanticNameMatcher
{
    private const FUZZY_THRESHOLD = 0.68;

    /** @var array<string, string[]> normalized field key => label variants */
    private const FIELD_SYNONYMS = [
        'nationalidnumber' => ['الرقم الوطني', 'رقم الهوية', 'الهوية الوطنية', 'رقم البطاقة', 'national id', 'id number', 'nid'],
        'empid' => ['رقم الموظف', 'معرف الموظف', 'رقم العامل', 'الرقم الوظيفي', 'employee id', 'emp id', 'empid'],
        'name1' => ['الاسم الأول', 'الاسم الاول', 'الاسم', 'first name', 'given name', 'name1', 'name 1'],
        'name2' => ['اسم الأب', 'اسم الاب', 'second name', 'father name', 'name2', 'name 2'],
        'name3' => ['اسم الجد', 'third name', 'grandfather name', 'name3', 'name 3'],
        'name4' => ['اللقب', 'الكنية', 'fourth name', 'family name', 'surname', 'name4', 'name 4'],
        'mname1' => ['اسم الأم', 'اسم الام', 'mother name', 'mname1', 'mname 1'],
        'mname2' => ['اسم جد الأم', 'mother father', 'mname2', 'mname 2'],
        'mname3' => ['اسم جد الجد', 'mname3', 'mname 3'],
        'basesalary' => ['الراتب الاسمي', 'الراتب', 'راتب', 'base salary', 'salary', 'basesalary'],
        'total' => ['الصافي', 'المجموع', 'الإجمالي', 'الاجمالي', 'total', 'net', 'net pay'],
        'degree' => ['الشهادة', 'الدرجة العلمية', 'degree'],
        'degreelevel' => ['مرحلة الشهادة', 'level', 'degree level'],
        'degreeaddr' => ['جهة الشهادة', 'degree addr'],
        'position' => ['المنصب', 'الوظيفة', 'position', 'job title'],
        'section' => ['القسم', 'الشعبة', 'section', 'department'],
        'programname' => ['اسم البرنامج', 'program name', 'programname'],
        'programcode' => ['رمز البرنامج', 'كود البرنامج', 'program code', 'programcode'],
        'certificate' => ['الشهادة', 'certificate'],
        'profession' => ['المهنة', 'profession'],
        'dependency' => ['التابعية', 'dependency'],
        'child' => ['الأطفال', 'child allowance', 'child'],
        'ismale' => ['ذكر', 'male', 'ismale'],
        'isfemail' => ['أنثى', 'انثى', 'female', 'isfemail'],
        'ishiring' => ['1 code', 'code 1', 'تعيين', 'التعيين', 'hiring', 'ishiring', 'is hiring'],
        'isbrought' => ['2 code', 'code 2', 'منسب', 'منسبين', 'brought', 'isbrought'],
        'istransferred' => ['3 code', 'code 3', 'منقول', 'transferred', 'istransferred'],
        'ispoliticalseparation' => ['4 code', 'code 4', 'فصل سياسي', 'political separation'],
        'isterminatedcontracts' => ['5 code', 'code 5', 'عقد منته', 'terminated contracts'],
        'ismaternityleave' => ['6 code', 'code 6', 'إجازة أمومة', 'maternity leave'],
        'isstudyvacation' => ['7 code', 'code 7', 'إجازة دراسية', 'study vacation'],
        'isfiveyearvacation' => ['8 code', 'code 8', 'إجازة خمس سنوات'],
        'isunpaidleave' => ['9 code', 'code 9', 'إجازة بدون أجر', 'unpaid leave'],
        'hazard' => ['خطر', 'hazard', 'danger'],
        'housing' => ['سكن', 'housing'],
        'hospitality' => ['ضيافة', 'hospitality'],
        'transportation' => ['transport', 'transportation', 'مواصلات'],
        'universityservice' => ['خدمة جامعية', 'university service'],
        'geographicallocation' => ['موقع جغرافي', 'geographical location'],
        'medicalcategory' => ['فئة طبية', 'medical category'],
        'governmentpensioncontributions' => ['تقاعد', 'pension', 'government pension'],
    ];

    /**
     * @param string[] $candidates
     * @return array{name:string, confidence:float, reason:string}|null
     */
    public function resolveName(string $needle, array $candidates): ?array
    {
        $detailed = $this->resolveNameDetailed($needle, $candidates);
        if ($detailed === null || ($detailed['status'] ?? '') !== 'resolved') {
            return null;
        }

        return [
            'name' => $detailed['name'],
            'confidence' => $detailed['confidence'],
            'reason' => $detailed['reason'],
        ];
    }

    /**
     * @param string[] $candidates
     * @return array{status:string, name?:string, choices?:string[], confidence:float, reason:string, needle?:string}|null
     */
    public function resolveNameDetailed(string $needle, array $candidates): ?array
    {
        $needle = trim($needle);
        if ($needle === '' || $candidates === []) {
            return null;
        }

        $exactChoice = $this->pickChoice($needle, $candidates);
        if ($exactChoice !== null) {
            return [
                'status' => 'resolved',
                'name' => $exactChoice,
                'confidence' => 1.0,
                'reason' => 'exact_match',
                'needle' => $needle,
            ];
        }

        $normalizedNeedle = $this->normalize($needle);
        $compactNeedle = $this->compactNormalize($needle);
        $needleSignature = $this->tokenSignature($needle);

        $normalizedExact = [];
        $compactExact = [];
        $signatureExact = [];

        foreach ($candidates as $candidate) {
            $candidate = (string) $candidate;
            if ($this->normalize($candidate) === $normalizedNeedle) {
                $normalizedExact[] = $candidate;
            }
            if ($compactNeedle !== '' && $this->compactNormalize($candidate) === $compactNeedle) {
                $compactExact[] = $candidate;
            }
            if ($needleSignature !== '' && $this->tokenSignature($candidate) === $needleSignature) {
                $signatureExact[] = $candidate;
            }
        }

        $normalizedExact = array_values(array_unique($normalizedExact));
        $compactExact = array_values(array_unique($compactExact));
        $signatureExact = array_values(array_unique($signatureExact));

        if (count($compactExact) === 1) {
            return $this->resolved($compactExact[0], 0.96, 'compact_match', $needle);
        }
        if (count($compactExact) > 1) {
            return $this->ambiguous($compactExact, 0.94, 'compact_ambiguous', $needle);
        }

        if (count($normalizedExact) === 1) {
            return $this->resolved($normalizedExact[0], 0.98, 'normalized_match', $needle);
        }
        if (count($normalizedExact) > 1) {
            return $this->ambiguous($normalizedExact, 0.95, 'normalized_ambiguous', $needle);
        }

        if (count($signatureExact) === 1) {
            return $this->resolved($signatureExact[0], 0.95, 'token_reorder_match', $needle);
        }
        if (count($signatureExact) > 1) {
            return $this->ambiguous($signatureExact, 0.93, 'token_reorder_ambiguous', $needle);
        }

        $synonym = $this->resolveBySynonym($normalizedNeedle, $candidates);
        if ($synonym !== null) {
            return $this->resolved($synonym['name'], $synonym['confidence'], $synonym['reason'], $needle);
        }

        $contains = $this->resolveByContainsDetailed($normalizedNeedle, $candidates);
        if ($contains !== null) {
            return $contains + ['needle' => $needle];
        }

        $best = null;
        $bestScore = 0.0;
        foreach ($candidates as $candidate) {
            $candidate = (string) $candidate;
            $score = max(
                $this->similarity($normalizedNeedle, $this->normalize($candidate)),
                $this->similarity($compactNeedle, $this->compactNormalize($candidate)),
                $this->similarity($needleSignature, $this->tokenSignature($candidate))
            );
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $candidate;
            }
        }

        if ($best !== null && $bestScore >= self::FUZZY_THRESHOLD) {
            return $this->resolved($best, round($bestScore, 2), 'fuzzy_match', $needle);
        }

        return null;
    }

    /**
     * @param string[] $choices
     */
    public function pickChoice(string $input, array $choices): ?string
    {
        $input = trim($input);
        if ($input === '') {
            return null;
        }

        foreach ($choices as $choice) {
            if ((string) $choice === $input) {
                return (string) $choice;
            }
        }

        $inputNorm = $this->normalize($input);
        $inputCompact = $this->compactNormalize($input);
        $matches = [];

        foreach ($choices as $choice) {
            $choice = (string) $choice;
            if ($this->normalize($choice) === $inputNorm || $this->compactNormalize($choice) === $inputCompact) {
                $matches[] = $choice;
            }
        }

        $matches = array_values(array_unique($matches));

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * @param string[] $targetFieldNames
     * @return array{field:string, confidence:float, reason:string}|null
     */
    public function matchColumnToField(string $column, array $targetFieldNames, ?string $sampleValue = null): ?array
    {
        $resolved = $this->resolveNameDetailed($column, $targetFieldNames);
        if ($resolved !== null && ($resolved['status'] ?? '') === 'resolved') {
            return ['field' => $resolved['name'], 'confidence' => $resolved['confidence'], 'reason' => $resolved['reason']];
        }

        $targetLookup = $this->buildTargetLookup($targetFieldNames);
        $normalizedColumn = $this->normalize($column);
        $compactColumn = $this->compactNormalize($column);

        foreach (self::FIELD_SYNONYMS as $fieldKey => $labels) {
            if (! isset($targetLookup[$fieldKey])) {
                continue;
            }
            foreach ($labels as $label) {
                $normalizedLabel = $this->normalize($label);
                $compactLabel = $this->compactNormalize($label);
                if ($normalizedColumn === $normalizedLabel || ($compactColumn !== '' && $compactColumn === $compactLabel)) {
                    return ['field' => $targetLookup[$fieldKey], 'confidence' => 0.9, 'reason' => 'synonym_exact'];
                }
                if ($this->partialSynonymMatch($normalizedColumn, $normalizedLabel)) {
                    return ['field' => $targetLookup[$fieldKey], 'confidence' => 0.82, 'reason' => 'synonym_partial'];
                }
            }
        }

        if ($sampleValue !== null && trim($sampleValue) !== '') {
            $hint = $this->inferFieldFromSample($sampleValue, $targetLookup);
            if ($hint !== null) {
                return $hint;
            }
        }

        return null;
    }

    /**
     * @param string[] $candidates
     * @return array{name:string, confidence:float, reason:string}|null
     */
    public function findNameInText(string $text, array $candidates): ?array
    {
        $textNorm = $this->normalize($text);
        $textCompact = $this->compactNormalize($text);
        $best = null;
        $bestScore = 0.0;

        foreach ($candidates as $candidate) {
            $candidate = (string) $candidate;
            $candidateNorm = $this->normalize($candidate);
            $candidateCompact = $this->compactNormalize($candidate);
            if ($candidateNorm === '' || mb_strlen($candidateNorm) < 2) {
                continue;
            }

            if (str_contains($textNorm, $candidateNorm) || ($candidateCompact !== '' && str_contains($textCompact, $candidateCompact))) {
                $score = 0.95 + min(0.04, mb_strlen($candidateNorm) / 100);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $candidate;
                }
            }
        }

        if ($best !== null) {
            return ['name' => $best, 'confidence' => round($bestScore, 2), 'reason' => 'embedded_in_text'];
        }

        foreach (self::FIELD_SYNONYMS as $fieldKey => $labels) {
            foreach ($labels as $label) {
                $labelNorm = $this->normalize($label);
                if ($labelNorm === '' || mb_strlen($labelNorm) < 2) {
                    continue;
                }
                if (! str_contains($textNorm, $labelNorm) && ! str_contains($textCompact, $this->compactNormalize($label))) {
                    continue;
                }
                foreach ($candidates as $candidate) {
                    if ($this->normalize((string) $candidate) === $fieldKey) {
                        return ['name' => (string) $candidate, 'confidence' => 0.86, 'reason' => 'synonym_in_text'];
                    }
                }
            }
        }

        return null;
    }

    public function normalize(string $value): string
    {
        $value = trim($value);
        $value = preg_replace('/[\s_\-]+/u', ' ', $value) ?? $value;
        $value = mb_strtolower($value);
        $value = preg_replace('/[\x{0640}\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', $value) ?? $value;
        $value = str_replace(['أ', 'إ', 'آ', 'ى'], ['ا', 'ا', 'ا', 'ي'], $value);
        $value = str_replace('ة', 'ه', $value);

        return trim($value);
    }

    public function compactNormalize(string $value): string
    {
        return preg_replace('/\s+/u', '', $this->normalize($value)) ?? '';
    }

    /** @return string[] */
    public function tokenize(string $value): array
    {
        $parts = preg_split('/[\s_\-]+/u', $this->normalize($value), -1, PREG_SPLIT_NO_EMPTY);

        return $parts ?: [];
    }

    public function tokenSignature(string $value): string
    {
        $tokens = $this->tokenize($value);
        sort($tokens);

        return implode(' ', $tokens);
    }

    /** @param string[] $choices */
    private function ambiguous(array $choices, float $confidence, string $reason, string $needle): array
    {
        return [
            'status' => 'ambiguous',
            'choices' => array_values(array_unique($choices)),
            'confidence' => $confidence,
            'reason' => $reason,
            'needle' => $needle,
        ];
    }

    private function resolved(string $name, float $confidence, string $reason, string $needle): array
    {
        return [
            'status' => 'resolved',
            'name' => $name,
            'confidence' => $confidence,
            'reason' => $reason,
            'needle' => $needle,
        ];
    }

    /** @param string[] $targetFieldNames */
    private function buildTargetLookup(array $targetFieldNames): array
    {
        $lookup = [];
        foreach ($targetFieldNames as $name) {
            $lookup[$this->normalize($name)] = $name;
        }

        return $lookup;
    }

    /** @param string[] $candidates */
    private function resolveBySynonym(string $normalizedNeedle, array $candidates): ?array
    {
        $targetLookup = $this->buildTargetLookup($candidates);
        $compactNeedle = preg_replace('/\s+/u', '', $normalizedNeedle) ?? $normalizedNeedle;

        foreach (self::FIELD_SYNONYMS as $fieldKey => $labels) {
            if (! isset($targetLookup[$fieldKey])) {
                continue;
            }
            foreach ($labels as $label) {
                $labelNorm = $this->normalize($label);
                if ($labelNorm === $normalizedNeedle || preg_replace('/\s+/u', '', $labelNorm) === $compactNeedle) {
                    return [
                        'name' => $targetLookup[$fieldKey],
                        'confidence' => 0.9,
                        'reason' => 'synonym_exact',
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @param string[] $candidates
     * @return array{status:string, name?:string, choices?:string[], confidence:float, reason:string}|null
     */
    private function resolveByContainsDetailed(string $normalizedNeedle, array $candidates): ?array
    {
        $matches = [];
        $compactNeedle = preg_replace('/\s+/u', '', $normalizedNeedle) ?? $normalizedNeedle;

        foreach ($candidates as $candidate) {
            $candidate = (string) $candidate;
            $normalizedCandidate = $this->normalize($candidate);
            $compactCandidate = preg_replace('/\s+/u', '', $normalizedCandidate) ?? $normalizedCandidate;
            if ($normalizedNeedle === '' || $normalizedCandidate === '') {
                continue;
            }
            if (str_contains($normalizedCandidate, $normalizedNeedle)
                || str_contains($normalizedNeedle, $normalizedCandidate)
                || ($compactNeedle !== '' && (str_contains($compactCandidate, $compactNeedle) || str_contains($compactNeedle, $compactCandidate)))) {
                $matches[] = $candidate;
            }
        }

        $matches = array_values(array_unique($matches));
        if (count($matches) === 1) {
            return ['status' => 'resolved', 'name' => $matches[0], 'confidence' => 0.8, 'reason' => 'contains_match'];
        }
        if (count($matches) > 1) {
            return ['status' => 'ambiguous', 'choices' => $matches, 'confidence' => 0.78, 'reason' => 'contains_ambiguous'];
        }

        return null;
    }

    private function partialSynonymMatch(string $column, string $label): bool
    {
        if ($column === $label) {
            return true;
        }
        if (mb_strlen($label) < 4) {
            return false;
        }

        return str_contains($column, $label) || str_contains($label, $column);
    }

    /** @param array<string, string> $targetLookup */
    private function inferFieldFromSample(string $sampleValue, array $targetLookup): ?array
    {
        $value = trim($sampleValue);
        if (preg_match('/^\d{10,14}$/', $value) && isset($targetLookup['nationalidnumber'])) {
            return ['field' => $targetLookup['nationalidnumber'], 'confidence' => 0.75, 'reason' => 'sample_national_id'];
        }
        if (preg_match('/^[01]$|^(?:yes|no|نعم|لا)$/ui', $value)) {
            return null;
        }
        if (preg_match('/^\d+(?:\.\d+)?$/', $value) && (float) $value >= 100000 && isset($targetLookup['basesalary'])) {
            return ['field' => $targetLookup['basesalary'], 'confidence' => 0.6, 'reason' => 'sample_salary_hint'];
        }

        return null;
    }

    private function similarity(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }
        similar_text($a, $b, $percent);

        return $percent / 100.0;
    }
}

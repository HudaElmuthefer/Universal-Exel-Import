<?php

namespace App\Services\Mapping;

/**
 * Builds a short Arabic description for a target table so the user can
 * tell employee/payroll tables apart from settings/users tables before
 * choosing where to import.
 */
class TableDescriptionService
{
    /** @var array<string, string> */
    private const KNOWN_TABLES = [
        'MELAKINFO' => 'ملف الموظفين الرسميين (الملاك): رواتب، بدلات، شهادات، وأسماء.',
        'CONTRACTEDEMP' => 'ملف موظفي العقود: بيانات تعاقدية منفصلة عن جدول الملاك.',
        'SYSTEM_SETTINGS' => 'إعدادات النظام — ليس جدولاً لاستيراد بيانات موظفين.',
        'USERS' => 'حسابات مستخدمي النظام — ليس جدول بيانات موظفين.',
    ];

    /**
     * @param array<int, array{name:string,type:string,nullable?:bool}> $fields
     */
    public function describe(string $table, array $fields, ?int $rowCount = null): string
    {
        $upper = mb_strtoupper($table);
        $parts = [];

        if (isset(self::KNOWN_TABLES[$upper])) {
            $parts[] = self::KNOWN_TABLES[$upper];
        } else {
            $parts[] = $this->inferFromFields($fields);
        }

        $fieldCount = count($fields);
        if ($fieldCount > 0) {
            $parts[] = "{$fieldCount} حقل";
        }

        if ($rowCount !== null) {
            $parts[] = $rowCount === 0
                ? 'فارغ حالياً — مناسب لملء بيانات جديدة'
                : "{$rowCount} سجل موجود";
        }

        $highlights = $this->fieldHighlights($fields);
        if ($highlights !== '') {
            $parts[] = $highlights;
        }

        return implode(' · ', array_filter($parts));
    }

    /**
     * @param array<int, array{name:string,type:string,nullable?:bool}> $fields
     */
    private function inferFromFields(array $fields): string
    {
        $names = array_map(fn ($f) => mb_strtolower($f['name']), $fields);
        $joined = implode(' ', $names);

        if ($this->hasAny($names, ['empid', 'nationalidnumber']) && $this->hasAny($names, ['basesalary', 'total', 'salary'])) {
            return 'يبدو جدول رواتب/موظفين — أسماء، هوية، ورواتب.';
        }

        if ($this->hasAny($names, ['name1', 'name2', 'firstname', 'fullname']) && $this->hasAny($names, ['empid', 'employee'])) {
            return 'يبدو جدول بيانات موظفين — أسماء ومعرفات.';
        }

        if ($this->hasAny($names, ['username', 'password', 'email', 'role'])) {
            return 'يبدو جدول مستخدمين/صلاحيات — ليس لاستيراد Excel عادي.';
        }

        if ($this->hasAny($names, ['setting', 'config', 'key', 'value']) && count($names) <= 8) {
            return 'يبدو جدول إعدادات — غالباً ليس هدف استيراد بيانات.';
        }

        if (str_contains($joined, 'contract') || str_contains($joined, 'program')) {
            return 'يبدو جدول عقود أو برامج — راجع الحقول قبل الاستيراد.';
        }

        return 'جدول بيانات — راجع الحقول والوصف قبل الاختيار.';
    }

    /**
     * @param array<int, array{name:string,type:string,nullable?:bool}> $fields
     */
    private function fieldHighlights(array $fields): string
    {
        $labels = [
            'empid' => 'رقم موظف',
            'nationalidnumber' => 'هوية',
            'basesalary' => 'راتب',
            'total' => 'صافي',
            'name1' => 'اسم',
            'programcode' => 'برنامج',
            'section' => 'قسم',
        ];

        $names = array_map(fn ($f) => mb_strtolower($f['name']), $fields);
        $found = [];
        foreach ($labels as $field => $label) {
            if (in_array($field, $names, true)) {
                $found[] = $label;
            }
        }

        if (empty($found)) {
            return '';
        }

        return 'حقول بارزة: ' . implode('، ', array_slice($found, 0, 5));
    }

    /** @param string[] $names */
    private function hasAny(array $names, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (in_array($needle, $names, true)) {
                return true;
            }
        }

        return false;
    }
}

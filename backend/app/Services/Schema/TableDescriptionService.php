<?php

namespace App\Services\Schema;

/**
 * Generates short, human-readable descriptions for database tables
 * based on table/column naming patterns — no AI required, but designed
 * so an AI layer can override these when available.
 */
class TableDescriptionService
{
    /** @var array<string, string> normalized table name => description_key */
    private const EXACT_TABLE_KEYS = [
        'users' => 'schema.table.users',
        'user' => 'schema.table.users',
        'systemsettings' => 'schema.table.settings',
        'systemsetting' => 'schema.table.settings',
        'settings' => 'schema.table.settings',
        'contractedemp' => 'schema.table.contracted_employees',
        'contractedemployee' => 'schema.table.contracted_employees',
        'contractedemployees' => 'schema.table.contracted_employees',
        'employees' => 'schema.table.employees',
        'employee' => 'schema.table.employees',
        'melakinfo' => 'schema.table.application_info',
        'departments' => 'schema.table.departments',
        'department' => 'schema.table.departments',
        'jobs' => 'schema.table.jobs',
        'jobtitles' => 'schema.table.job_titles',
        'salaries' => 'schema.table.salaries',
        'payroll' => 'schema.table.payroll',
        'attendance' => 'schema.table.attendance',
        'customers' => 'schema.table.customers',
        'products' => 'schema.table.products',
        'orders' => 'schema.table.orders',
        'invoices' => 'schema.table.invoices',
        'auditlog' => 'schema.table.audit_log',
        'auditlogs' => 'schema.table.audit_log',
    ];

    /** @var array<string, string> token => description_key (longer tokens checked first) */
    private const TOKEN_KEYS = [
        'contractedemp' => 'schema.table.contracted_employees',
        'contracted' => 'schema.table.contracted_employees',
        'systemsetting' => 'schema.table.settings',
        'jobtitle' => 'schema.table.job_titles',
        'employee' => 'schema.table.employees',
        'attendance' => 'schema.table.attendance',
        'department' => 'schema.table.departments',
        'melakinfo' => 'schema.table.application_info',
        'payroll' => 'schema.table.payroll',
        'customer' => 'schema.table.customers',
        'product' => 'schema.table.products',
        'invoice' => 'schema.table.invoices',
        'account' => 'schema.table.accounts',
        'history' => 'schema.table.history',
        'setting' => 'schema.table.settings',
        'config' => 'schema.table.settings',
        'audit' => 'schema.table.audit_log',
        'staff' => 'schema.table.employees',
        'person' => 'schema.table.persons',
        'salary' => 'schema.table.salaries',
        'wage' => 'schema.table.salaries',
        'dept' => 'schema.table.departments',
        'title' => 'schema.table.job_titles',
        'position' => 'schema.table.jobs',
        'contract' => 'schema.table.contracts',
        'leave' => 'schema.table.leaves',
        'order' => 'schema.table.orders',
        'bank' => 'schema.table.banking',
        'user' => 'schema.table.users',
        'info' => 'schema.table.application_info',
        'emp' => 'schema.table.employees',
        'job' => 'schema.table.jobs',
        'log' => 'schema.table.audit_log',
    ];

    /**
     * @param string[] $fieldNames
     * @return array{description:string, description_key:string, description_params:array<string, string|int>}
     */
    public function describe(string $tableName, array $fieldNames = []): array
    {
        foreach ($this->normalizeVariants($tableName) as $normalized) {
            if (isset(self::EXACT_TABLE_KEYS[$normalized])) {
                return $this->pack(self::EXACT_TABLE_KEYS[$normalized], $tableName);
            }
        }

        $normalized = $this->normalize($tableName);
        $tokenKey = $this->matchTokenKey($normalized);
        if ($tokenKey !== null) {
            return $this->pack($tokenKey, $tableName);
        }

        $fieldKey = $this->inferFromFields($fieldNames, $normalized);
        if ($fieldKey !== null) {
            return $this->pack($fieldKey, $tableName);
        }

        return $this->pack('schema.table.generic', $tableName);
    }

    /** @return string[] */
    private function normalizeVariants(string $name): array
    {
        $lower = strtolower(trim($name));
        $variants = [
            preg_replace('/[^a-z0-9]/', '', $lower) ?? '',
            str_replace('_', '', $lower),
            str_replace('-', '', $lower),
        ];

        return array_values(array_unique(array_filter($variants)));
    }

    private function normalize(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($name)) ?? '';
    }

    private function matchTokenKey(string $normalized): ?string
    {
        if (str_contains($normalized, 'contract') && str_contains($normalized, 'emp')) {
            return 'schema.table.contracted_employees';
        }
        if (str_contains($normalized, 'melak') && str_contains($normalized, 'info')) {
            return 'schema.table.application_info';
        }
        if (str_contains($normalized, 'system') && str_contains($normalized, 'setting')) {
            return 'schema.table.settings';
        }

        $tokens = array_keys(self::TOKEN_KEYS);
        usort($tokens, fn ($a, $b) => strlen($b) <=> strlen($a));

        foreach ($tokens as $token) {
            if (str_contains($normalized, $token)) {
                return self::TOKEN_KEYS[$token];
            }
        }

        return null;
    }

    /** @param string[] $fieldNames */
    private function inferFromFields(array $fieldNames, string $normalizedTable): ?string
    {
        // Table name already carries meaning — avoid mislabeling wide tables from one column.
        if ($this->matchTokenKey($normalizedTable) !== null) {
            return null;
        }

        $haystack = strtolower(implode(' ', $fieldNames));

        if (preg_match('/\b(username|password|login|email)\b/', $haystack) && ! str_contains($haystack, 'salary')) {
            return 'schema.table.users';
        }

        if (preg_match('/\b(employee|empname|staff|contract|nationalid|fullname)\b/', $haystack)) {
            return str_contains($haystack, 'contract') ? 'schema.table.contracted_employees' : 'schema.table.employees';
        }

        if (preg_match('/\b(version|license|companyname|appname|program)\b/', $haystack)) {
            return 'schema.table.application_info';
        }

        if (preg_match('/\b(setting|config|preference|option)\b/', $haystack)) {
            return 'schema.table.settings';
        }

        $salaryMentions = preg_match_all('/\b(salary|payroll|wage|basicpay|netpay)\b/', $haystack);
        if ($salaryMentions >= 2) {
            return 'schema.table.salaries';
        }

        if (preg_match('/\b(department|deptname)\b/', $haystack)) {
            return 'schema.table.departments';
        }

        if (preg_match('/\b(jobtitle|position|designation)\b/', $haystack)) {
            return 'schema.table.job_titles';
        }

        if (preg_match('/\b(attendance|checkin|checkout|timein|timeout)\b/', $haystack)) {
            return 'schema.table.attendance';
        }

        return null;
    }

    /** @return array{description:string, description_key:string, description_params:array<string, string|int>} */
    private function pack(string $key, string $tableName): array
    {
        $labels = $this->fallbackLabels();
        $template = $labels[$key]['ar'] ?? 'جدول {table}';

        return [
            'description' => $this->interpolate($template, ['table' => $tableName]),
            'description_key' => $key,
            'description_params' => ['table' => $tableName],
        ];
    }

    /** @param array<string, string|int> $params */
    private function interpolate(string $template, array $params): string
    {
        return preg_replace_callback(
            '/\{(\w+)\}/',
            fn ($m) => (string) ($params[$m[1]] ?? $m[0]),
            $template
        ) ?? $template;
    }

    private function fallbackLabels(): array
    {
        return [
            'schema.table.users' => ['ar' => 'حسابات المستخدمين وصلاحيات الدخول', 'en' => 'User accounts and login credentials'],
            'schema.table.settings' => ['ar' => 'إعدادات النظام العامة', 'en' => 'General system settings'],
            'schema.table.contracted_employees' => ['ar' => 'بيانات الموظفين المتعاقدين', 'en' => 'Contracted employee records'],
            'schema.table.employees' => ['ar' => 'بيانات الموظفين', 'en' => 'Employee records'],
            'schema.table.application_info' => ['ar' => 'معلومات البرنامج والترخيص', 'en' => 'Application and license information'],
            'schema.table.departments' => ['ar' => 'الأقسام والوحدات التنظيمية', 'en' => 'Departments and organizational units'],
            'schema.table.jobs' => ['ar' => 'الوظائف والمناصب', 'en' => 'Jobs and positions'],
            'schema.table.job_titles' => ['ar' => 'المسميات الوظيفية', 'en' => 'Job titles'],
            'schema.table.salaries' => ['ar' => 'الرواتب والمستحقات', 'en' => 'Salaries and compensation'],
            'schema.table.payroll' => ['ar' => 'كشوف الرواتب', 'en' => 'Payroll records'],
            'schema.table.attendance' => ['ar' => 'الحضور والانصراف', 'en' => 'Attendance records'],
            'schema.table.customers' => ['ar' => 'بيانات العملاء', 'en' => 'Customer records'],
            'schema.table.products' => ['ar' => 'المنتجات والخدمات', 'en' => 'Products and services'],
            'schema.table.orders' => ['ar' => 'الطلبات والمبيعات', 'en' => 'Orders and sales'],
            'schema.table.invoices' => ['ar' => 'الفواتير', 'en' => 'Invoices'],
            'schema.table.audit_log' => ['ar' => 'سجل العمليات والتدقيق', 'en' => 'Audit and activity log'],
            'schema.table.history' => ['ar' => 'سجل تاريخي للتغييرات', 'en' => 'Historical change log'],
            'schema.table.leaves' => ['ar' => 'الإجازات والغياب', 'en' => 'Leave and absence records'],
            'schema.table.persons' => ['ar' => 'بيانات الأشخاص', 'en' => 'Person records'],
            'schema.table.contracts' => ['ar' => 'العقود', 'en' => 'Contracts'],
            'schema.table.accounts' => ['ar' => 'الحسابات', 'en' => 'Accounts'],
            'schema.table.banking' => ['ar' => 'البيانات البنكية', 'en' => 'Banking data'],
            'schema.table.generic' => ['ar' => 'جدول بيانات: {table}', 'en' => 'Data table: {table}'],
        ];
    }
}

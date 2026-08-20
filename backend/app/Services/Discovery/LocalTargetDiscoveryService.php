<?php

namespace App\Services\Discovery;

/**
 * Deterministic-first detection of what database technology a local
 * file/folder likely represents. Never guesses silently: if nothing
 * matches with confidence, it returns 'unknown' plus the raw file list so
 * the human can decide.
 */
class LocalTargetDiscoveryService
{
    private const SQLITE_EXTENSIONS = ['db', 'sqlite', 'sqlite3'];

    /** @var string[] Directory names skipped during recursive search */
    private const SKIP_DIR_NAMES = [
        'node_modules', 'vendor', '.git', 'windows', 'microsoft.net',
        'runtimes', 'packages', 'cache', 'logs', 'log', 'temp', 'tmp',
    ];

    /** @var string[] Subfolder names that commonly hold app databases */
    private const DB_FOLDER_HINTS = [
        'data', 'database', 'db', 'appdata', 'app_data', 'sql', 'sqlite', 'storage',
    ];

    public function analyze(string $path): array
    {
        if (! file_exists($path)) {
            return $this->result('unknown', 0, [], "المسار غير موجود: {$path}", [], 'discovery.path_not_found', ['path' => $path]);
        }

        if (is_file($path)) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            // Selecting the program executable → scan its install folder.
            if (in_array($ext, ['exe', 'dll', 'bat', 'cmd'], true)) {
                $programHint = pathinfo($path, PATHINFO_FILENAME);

                return $this->analyzeDirectory(dirname($path), $programHint);
            }

            return $this->analyzeFile($path);
        }

        return $this->analyzeDirectory($path);
    }

    private function analyzeFile(string $path): array
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (in_array($ext, self::SQLITE_EXTENSIONS, true)) {
            if ($this->isSqliteFile($path)) {
                return $this->result('sqlite', 0.98, [
                    'database_type' => 'sqlite',
                    'database_name' => $path,
                    'program_folder' => dirname($path),
                ], 'تم التأكد من بايتات ترويسة SQLite الفعلية.', [], 'discovery.sqlite_header_verified');
            }

            return $this->result('unknown', 0.2, [], 'الامتداد يشير لـ SQLite لكن الترويسة الداخلية غير متطابقة.', [], 'discovery.sqlite_extension_mismatch');
        }

        return $this->result('unknown', 0.1, [], "امتداد الملف ({$ext}) غير معروف كقاعدة بيانات مباشرة.", [], 'discovery.unknown_extension', ['ext' => $ext]);
    }

    private function analyzeDirectory(string $path, ?string $programHint = null): array
    {
        $entries = @scandir($path) ?: [];
        $entries = array_values(array_diff($entries, ['.', '..']));

        // 1) SQLite file directly inside the folder
        foreach ($entries as $entry) {
            $full = $path . DIRECTORY_SEPARATOR . $entry;
            if (! is_file($full)) {
                continue;
            }
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (in_array($ext, self::SQLITE_EXTENSIONS, true) && $this->isSqliteFile($full)) {
                return $this->result('sqlite', 0.95, [
                    'database_type' => 'sqlite',
                    'database_name' => $full,
                    'program_folder' => $path,
                ], 'تم العثور على ملف SQLite في مجلد البرنامج.', [], 'discovery.sqlite_in_program_folder');
            }
        }

        // 2) Laravel-style .env
        $envPath = $path . DIRECTORY_SEPARATOR . '.env';
        if (is_file($envPath)) {
            $content = @file_get_contents($envPath) ?: '';
            if (preg_match('/^DB_CONNECTION=(\w+)/m', $content, $m)) {
                $driver = strtolower($m[1]);
                $type = match ($driver) {
                    'mysql' => 'mysql',
                    'pgsql' => 'postgresql',
                    'sqlsrv' => 'sqlserver',
                    'sqlite' => 'sqlite',
                    default => 'unknown',
                };
                $prefill = array_filter([
                    'database_type' => $type,
                    'host' => $this->extractEnvValue($content, 'DB_HOST'),
                    'port' => ($p = $this->extractEnvValue($content, 'DB_PORT')) ? (int) $p : null,
                    'username' => $this->extractEnvValue($content, 'DB_USERNAME'),
                    'program_folder' => $path,
                ]);

                if ($type === 'sqlite') {
                    $dbRelative = $this->extractEnvValue($content, 'DB_DATABASE');
                    if ($dbRelative) {
                        $resolved = $this->resolveRelativePath($path, $dbRelative);
                        if ($resolved && $this->isSqliteFile($resolved)) {
                            $prefill['database_name'] = $resolved;
                        }
                    }
                } else {
                    $prefill['database_name'] = $this->extractEnvValue($content, 'DB_DATABASE');
                }

                return $this->result($type, 0.9, $prefill, 'تم العثور على ملف .env يحدد نوع قاعدة البيانات صريحاً. (كلمة السر لم تُستخرج تلقائياً لأسباب أمنية، يرجى إدخالها يدوياً)', [], 'discovery.env_file_found');
            }
        }

        // 3) .NET appsettings.json (+ Development variant)
        foreach (['appsettings.json', 'appsettings.Development.json'] as $configName) {
            $appsettingsPath = $path . DIRECTORY_SEPARATOR . $configName;
            if (! is_file($appsettingsPath)) {
                continue;
            }
            $json = json_decode(@file_get_contents($appsettingsPath) ?: '', true);
            if (! is_array($json)) {
                continue;
            }
            $connStr = $json['ConnectionStrings']['DefaultConnection']
                ?? $json['ConnectionStrings']['Default']
                ?? null;
            if (! $connStr) {
                continue;
            }

            $sqlitePath = $this->extractSqlitePathFromConnectionString($connStr, $path);
            if ($sqlitePath && $this->isSqliteFile($sqlitePath)) {
                return $this->result('sqlite', 0.88, [
                    'database_type' => 'sqlite',
                    'database_name' => $sqlitePath,
                    'program_folder' => $path,
                ], "تم استخراج مسار SQLite من {$configName}.", [], 'discovery.appsettings_sqlite_found');
            }

            $type = 'unknown';
            if (stripos($connStr, 'Server=') !== false || stripos($connStr, 'Data Source=') !== false && stripos($connStr, '.db') === false) {
                $type = stripos($connStr, 'Server=') !== false ? 'sqlserver' : 'unknown';
            }

            return $this->result($type, $type === 'unknown' ? 0.3 : 0.75, [
                'database_type' => $type,
                'program_folder' => $path,
            ], 'تم العثور على appsettings.json يحتوي سلسلة اتصال.', [], 'discovery.appsettings_found');
        }

        // 4) Laravel config/database.php driver hint
        $dbConfigPath = $path . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
        if (is_file($dbConfigPath)) {
            $content = @file_get_contents($dbConfigPath) ?: '';
            if (preg_match("/'default'\s*=>\s*env\('DB_CONNECTION',\s*'(\w+)'\)/", $content, $m)) {
                $driver = strtolower($m[1]);
                $type = match ($driver) {
                    'mysql' => 'mysql', 'pgsql' => 'postgresql', 'sqlsrv' => 'sqlserver', 'sqlite' => 'sqlite',
                    default => 'unknown',
                };

                return $this->result($type, 0.6, [
                    'database_type' => $type,
                    'program_folder' => $path,
                ], 'تم استنتاج النوع من إعدادات Laravel الافتراضية (config/database.php).', [], 'discovery.laravel_config_inferred');
            }
        }

        // 5) Recursive search for SQLite databases in subfolders (typical desktop apps)
        $candidates = $this->findSqliteCandidates($path, 5);
        if (! empty($candidates)) {
            $best = $this->rankSqliteCandidates($candidates, $path, $programHint);
            $relative = $this->relativePath($path, $best['path']);

            return $this->result('sqlite', $best['score'], [
                'database_type' => 'sqlite',
                'database_name' => $best['path'],
                'program_folder' => $path,
            ], "تم اكتشاف قاعدة بيانات SQLite داخل المجلد: {$relative}", array_column($candidates, 'name'), 'discovery.sqlite_found_recursive', ['relative' => $relative]);
        }

        $dbFiles = array_values(array_filter($entries, fn ($e) => in_array(strtolower(pathinfo($e, PATHINFO_EXTENSION)), self::SQLITE_EXTENSIONS, true)));

        return $this->result('unknown', 0, [
            'program_folder' => $path,
        ], 'لم يتم العثور على ملف تهيئة أو قاعدة بيانات معروفة داخل هذا المجلد.', $entries, 'discovery.nothing_found');
    }

    /** @return array<int, array{path:string, name:string, size:int, in_db_folder:bool, name_match:bool}> */
    private function findSqliteCandidates(string $root, int $maxDepth): array
    {
        $candidates = [];
        $this->walkDirectory($root, $root, 0, $maxDepth, $candidates);

        return $candidates;
    }

    /**
     * @param array<int, array{path:string, name:string, size:int, in_db_folder:bool, name_match:bool}> $candidates
     */
    private function walkDirectory(string $root, string $current, int $depth, int $maxDepth, array &$candidates): void
    {
        if ($depth > $maxDepth || count($candidates) >= 50) {
            return;
        }

        $entries = @scandir($current) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $full = $current . DIRECTORY_SEPARATOR . $entry;

            if (is_dir($full)) {
                if ($depth < $maxDepth && ! $this->shouldSkipDir($entry)) {
                    $this->walkDirectory($root, $full, $depth + 1, $maxDepth, $candidates);
                }
                continue;
            }

            if (! is_file($full)) {
                continue;
            }

            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (! in_array($ext, self::SQLITE_EXTENSIONS, true)) {
                continue;
            }

            if (! $this->isSqliteFile($full)) {
                continue;
            }

            $parentName = strtolower(basename(dirname($full)));
            $candidates[] = [
                'path' => $full,
                'name' => $entry,
                'size' => (int) (@filesize($full) ?: 0),
                'in_db_folder' => in_array($parentName, self::DB_FOLDER_HINTS, true),
            ];
        }
    }

    private function shouldSkipDir(string $name): bool
    {
        return in_array(strtolower($name), self::SKIP_DIR_NAMES, true);
    }

    /**
     * @param array<int, array{path:string, name:string, size:int, in_db_folder:bool}> $candidates
     * @return array{path:string, score:float}
     */
    private function rankSqliteCandidates(array $candidates, string $programFolder, ?string $programHint): array
    {
        $hint = $programHint ? strtolower($programHint) : null;
        $best = $candidates[0];
        $bestScore = 0.0;

        foreach ($candidates as $candidate) {
            $score = 0.72;
            if ($candidate['in_db_folder']) {
                $score += 0.12;
            }
            if ($candidate['size'] > 8192) {
                $score += 0.05;
            }
            if ($hint) {
                $nameLower = strtolower(pathinfo($candidate['name'], PATHINFO_FILENAME));
                if (str_contains($nameLower, $hint) || str_contains($hint, $nameLower)) {
                    $score += 0.1;
                }
            }
            if (dirname($candidate['path']) === $programFolder) {
                $score += 0.08;
            }
            if (count($candidates) === 1) {
                $score += 0.05;
            }
            $score = min($score, 0.92);

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $candidate;
            }
        }

        return ['path' => $best['path'], 'score' => $bestScore];
    }

    private function isSqliteFile(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }
        $handle = @fopen($path, 'rb');
        if (! $handle) {
            return false;
        }
        $header = fread($handle, 16) ?: '';
        fclose($handle);

        return str_starts_with($header, "SQLite format 3\000");
    }

    private function extractSqlitePathFromConnectionString(string $connStr, string $programFolder): ?string
    {
        if (! preg_match('/Data Source=([^;]+)/i', $connStr, $m)) {
            return null;
        }

        $raw = trim($m[1], " \t\"'");
        $resolved = $this->resolveRelativePath($programFolder, $raw);

        return $resolved && is_file($resolved) ? $resolved : null;
    }

    private function resolveRelativePath(string $baseFolder, string $rawPath): ?string
    {
        $rawPath = trim($rawPath);
        if ($rawPath === '') {
            return null;
        }

        // Already absolute on Windows or Unix
        if (preg_match('#^[A-Za-z]:[\\\\/]#', $rawPath) || str_starts_with($rawPath, '/')) {
            return realpath($rawPath) ?: $rawPath;
        }

        $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $rawPath);
        $normalized = ltrim($normalized, '.\\' . DIRECTORY_SEPARATOR);

        $candidate = $baseFolder . DIRECTORY_SEPARATOR . $normalized;

        return realpath($candidate) ?: $candidate;
    }

    private function relativePath(string $base, string $full): string
    {
        $base = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $base), DIRECTORY_SEPARATOR);
        $full = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $full);
        if (str_starts_with($full, $base . DIRECTORY_SEPARATOR)) {
            return substr($full, strlen($base) + 1);
        }

        return basename($full);
    }

    private function extractEnvValue(string $content, string $key): ?string
    {
        if (preg_match('/^' . preg_quote($key, '/') . '=(.*)$/m', $content, $m)) {
            return trim($m[1], " \t\"'");
        }

        return null;
    }

    private function result(
        string $type,
        float $confidence,
        array $prefill,
        string $explanation,
        array $filesFound = [],
        ?string $explanationKey = null,
        array $explanationParams = []
    ): array {
        return [
            'type' => $type,
            'confidence' => $confidence,
            'prefill' => $prefill,
            'explanation' => $explanation,
            'explanation_key' => $explanationKey,
            'explanation_params' => $explanationParams,
            'files_found' => array_slice($filesFound, 0, 30),
        ];
    }
}

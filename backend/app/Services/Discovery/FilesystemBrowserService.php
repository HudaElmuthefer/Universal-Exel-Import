<?php

namespace App\Services\Discovery;

/**
 * Server-side directory listing used to implement the "Browse" button in
 * the UI. A browser cannot open a native OS folder picker that returns an
 * arbitrary absolute path for security reasons -- this endpoint gives the
 * same end-user experience (navigate folders, pick one) by having the
 * backend (which already runs on the user's own machine for this tool)
 * do the listing instead.
 */
class FilesystemBrowserService
{
    public function list(?string $path): array
    {
        if (! $path) {
            return $this->listDrives();
        }

        if (! is_dir($path)) {
            return [
                'path' => $path,
                'entries' => [],
                'error' => 'المسار غير موجود أو ليس مجلداً',
                'error_key' => 'filesystem.path_not_found',
            ];
        }

        $entries = @scandir($path) ?: [];
        $result = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = rtrim($path, '\\/') . DIRECTORY_SEPARATOR . $entry;
            $isDir = is_dir($full);
            $extension = $isDir ? null : strtolower(pathinfo($full, PATHINFO_EXTENSION));
            $modifiedAt = @filemtime($full);
            $result[] = [
                'name' => $entry,
                'path' => $full,
                'is_dir' => $isDir,
                'is_db_file' => ! $isDir && in_array($extension, ['db', 'sqlite', 'sqlite3'], true),
                'size_bytes' => $isDir ? null : (@filesize($full) ?: 0),
                'modified_at' => $modifiedAt ? date('c', $modifiedAt) : null,
                'extension' => $extension,
            ];
        }

        usort($result, fn ($a, $b) => [$b['is_dir'], $a['name']] <=> [$a['is_dir'], $b['name']]);

        return [
            'path' => $path,
            'parent' => dirname($path) !== $path ? dirname($path) : null,
            'entries' => $result,
            'quick_access' => $this->quickAccessLocations(),
        ];
    }

    /** @return array<int, array{id:string, name:string, path:string}> */
    private function quickAccessLocations(): array
    {
        $home = getenv('USERPROFILE') ?: getenv('HOME');
        if (! $home) {
            return [];
        }

        $candidates = [
            ['id' => 'desktop', 'name' => 'Desktop', 'path' => $home . DIRECTORY_SEPARATOR . 'Desktop'],
            ['id' => 'documents', 'name' => 'Documents', 'path' => $home . DIRECTORY_SEPARATOR . 'Documents'],
            ['id' => 'downloads', 'name' => 'Downloads', 'path' => $home . DIRECTORY_SEPARATOR . 'Downloads'],
        ];

        return array_values(array_filter(
            $candidates,
            fn ($item) => is_dir($item['path'])
        ));
    }

    private function listDrives(): array
    {
        $drives = [];
        if (PHP_OS_FAMILY === 'Windows') {
            foreach (range('A', 'Z') as $letter) {
                $drive = "{$letter}:\\";
                if (is_dir($drive)) {
                    $drives[] = ['name' => $drive, 'path' => $drive, 'is_dir' => true, 'is_db_file' => false];
                }
            }
        } else {
            $drives[] = ['name' => '/', 'path' => '/', 'is_dir' => true, 'is_db_file' => false];
        }

        return [
            'path' => null,
            'parent' => null,
            'entries' => $drives,
            'quick_access' => $this->quickAccessLocations(),
        ];
    }
}

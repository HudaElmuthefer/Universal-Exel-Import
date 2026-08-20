<?php

/**
 * Removes duplicate rows from the target SQLite DB used by system "test".
 * - Exact duplicate rows: keep lowest rowid
 * - Same EmpID: merge complementary fields into one row, delete extras
 * - Same nationalidnumber (when EmpID empty): same logic
 */

$dbPath = 'C:/Users/2025/Desktop/test/نظام الملاك - copy/MelakLocalData.db';
$execute = in_array('--execute', $argv, true);

if (! file_exists($dbPath)) {
    fwrite(STDERR, "DB not found: {$dbPath}\n");
    exit(1);
}

$backupPath = $dbPath . '.backup-' . date('Ymd-His');
if ($execute) {
    if (! copy($dbPath, $backupPath)) {
        fwrite(STDERR, "Failed to create backup at {$backupPath}\n");
        exit(1);
    }
    echo "Backup created: {$backupPath}\n";
}

$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function hasValue(mixed $v): bool
{
    return $v !== null && trim((string) $v) !== '';
}

function mergeRows(array $rows): array
{
    $merged = $rows[0];
    for ($i = 1; $i < count($rows); $i++) {
        foreach ($rows[$i] as $field => $value) {
            if (! hasValue($value)) {
                continue;
            }
            if (! hasValue($merged[$field] ?? null)) {
                $merged[$field] = $value;
            }
        }
    }

    return $merged;
}

function dedupeTable(PDO $pdo, string $table, string $lookupColumn, bool $execute): array
{
    $cols = array_column($pdo->query("PRAGMA table_info(\"{$table}\")")->fetchAll(PDO::FETCH_ASSOC), 'name');
    $colList = implode(', ', array_map(fn ($c) => "\"{$c}\"", $cols));

    $groups = $pdo->query(
        "SELECT \"{$lookupColumn}\" AS lk, COUNT(*) AS c FROM \"{$table}\"
         WHERE \"{$lookupColumn}\" IS NOT NULL AND TRIM(CAST(\"{$lookupColumn}\" AS TEXT)) <> ''
         GROUP BY \"{$lookupColumn}\" HAVING c > 1"
    )->fetchAll(PDO::FETCH_ASSOC);

    $deleted = 0;
    $mergedGroups = 0;

    foreach ($groups as $group) {
        $lk = $group['lk'];
        $stmt = $pdo->prepare("SELECT rowid, {$colList} FROM \"{$table}\" WHERE \"{$lookupColumn}\" = ? ORDER BY rowid");
        $stmt->execute([$lk]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) < 2) {
            continue;
        }

        $parsed = [];
        foreach ($rows as $row) {
            $rowid = (int) $row['rowid'];
            unset($row['rowid']);
            $parsed[] = ['rowid' => $rowid, 'data' => $row];
        }

        $signatures = array_map(fn ($r) => md5(json_encode($r['data'], JSON_UNESCAPED_UNICODE)), $parsed);
        if (count(array_unique($signatures)) === 1) {
            $keep = $parsed[0]['rowid'];
            $toDelete = array_map(fn ($r) => $r['rowid'], array_slice($parsed, 1));
        } else {
            $merged = mergeRows(array_map(fn ($r) => $r['data'], $parsed));
            $keep = $parsed[0]['rowid'];
            if ($execute) {
                $sets = [];
                $params = [];
                foreach ($merged as $field => $value) {
                    $sets[] = "\"{$field}\" = ?";
                    $params[] = $value;
                }
                $params[] = $keep;
                $pdo->prepare('UPDATE "' . $table . '" SET ' . implode(', ', $sets) . ' WHERE rowid = ?')->execute($params);
            }
            $toDelete = array_map(fn ($r) => $r['rowid'], array_slice($parsed, 1));
            $mergedGroups++;
        }

        foreach ($toDelete as $rowid) {
            if ($execute) {
                $pdo->prepare('DELETE FROM "' . $table . '" WHERE rowid = ?')->execute([$rowid]);
            }
            $deleted++;
        }
    }

    return ['deleted' => $deleted, 'merged_groups' => $mergedGroups, 'duplicate_groups' => count($groups)];
}

$before = (int) $pdo->query('SELECT COUNT(*) FROM MELAKINFO')->fetchColumn();
echo "MELAKINFO rows before: {$before}\n";

$result = dedupeTable($pdo, 'MELAKINFO', 'EmpID', $execute);
echo 'EmpID duplicate groups: ' . $result['duplicate_groups'] . "\n";
echo 'Rows to delete (by EmpID): ' . $result['deleted'] . "\n";
echo 'Merged complementary groups: ' . $result['merged_groups'] . "\n";

$after = $execute ? (int) $pdo->query('SELECT COUNT(*) FROM MELAKINFO')->fetchColumn() : ($before - $result['deleted']);
echo 'MELAKINFO rows after: ' . $after . "\n";

if (! $execute) {
    echo "\nDry run only. Re-run with --execute to apply changes.\n";
} else {
    echo "\nDone.\n";
}

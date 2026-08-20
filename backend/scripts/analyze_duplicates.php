<?php

$dbPath = 'C:/Users/2025/Desktop/test/نظام الملاك - copy/MelakLocalData.db';
if (! file_exists($dbPath)) {
    fwrite(STDERR, "DB not found: {$dbPath}\n");
    exit(1);
}

$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$tables = ['MELAKINFO', 'CONTRACTEDEMP'];
foreach ($tables as $table) {
    echo "=== {$table} ===\n";
    $count = (int) $pdo->query("SELECT COUNT(*) FROM \"{$table}\"")->fetchColumn();
    echo "rows: {$count}\n";

    $cols = $pdo->query("PRAGMA table_info(\"{$table}\")")->fetchAll(PDO::FETCH_ASSOC);
    $colNames = array_column($cols, 'name');
    echo 'columns: ' . implode(', ', $colNames) . "\n";

    $keyCandidates = array_values(array_filter($colNames, fn ($c) => preg_match('/(emp|id|code|no)/i', $c)));
    echo 'key candidates: ' . implode(', ', $keyCandidates) . "\n";

    foreach ($keyCandidates as $key) {
        $sql = "SELECT \"{$key}\", COUNT(*) c FROM \"{$table}\" WHERE \"{$key}\" IS NOT NULL AND TRIM(CAST(\"{$key}\" AS TEXT)) <> '' GROUP BY \"{$key}\" HAVING c > 1 ORDER BY c DESC LIMIT 10";
        $dupes = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        if ($dupes) {
            echo "duplicates by {$key}:\n";
            foreach ($dupes as $d) {
                echo "  {$key}={$d[$key]} count={$d['c']}\n";
            }
        }
    }

    // exact duplicate rows (all columns)
    $allCols = implode(', ', array_map(fn ($c) => "\"{$c}\"", $colNames));
    $groupCols = implode(', ', array_map(fn ($c) => "COALESCE(CAST(\"{$c}\" AS TEXT), '')", $colNames));
    $exactDupes = (int) $pdo->query("SELECT COUNT(*) FROM (SELECT {$groupCols} FROM \"{$table}\" GROUP BY {$groupCols} HAVING COUNT(*) > 1)")->fetchColumn();
    echo "exact duplicate groups: {$exactDupes}\n\n";
}

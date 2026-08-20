<?php

$dbPath = 'C:/Users/2025/Desktop/test/نظام الملاك - copy/MelakLocalData.db';
$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$empId = '142691184';
$rows = $pdo->query("SELECT rowid, * FROM MELAKINFO WHERE EmpID = '{$empId}'")->fetchAll(PDO::FETCH_ASSOC);
echo 'rows for EmpID ' . $empId . ': ' . count($rows) . "\n";
foreach ($rows as $i => $row) {
    unset($row['rowid']);
    $nonEmpty = array_filter($row, fn ($v) => $v !== null && trim((string) $v) !== '');
    echo 'row ' . ($i + 1) . ' non-empty fields: ' . count($nonEmpty) . "\n";
}

// Compare row signatures
$sigCounts = [];
$all = $pdo->query('SELECT rowid, EmpID FROM MELAKINFO')->fetchAll(PDO::FETCH_ASSOC);
$cols = array_column($pdo->query('PRAGMA table_info(MELAKINFO)')->fetchAll(PDO::FETCH_ASSOC), 'name');
$colList = implode(', ', array_map(fn ($c) => "\"{$c}\"", $cols));

$groups = $pdo->query("SELECT EmpID, COUNT(*) c FROM MELAKINFO WHERE EmpID IS NOT NULL AND TRIM(EmpID) <> '' GROUP BY EmpID HAVING c > 1")->fetchAll(PDO::FETCH_ASSOC);
$identicalPairs = 0;
$complementaryPairs = 0;
foreach ($groups as $g) {
    $emp = $pdo->quote($g['EmpID']);
    $rows = $pdo->query("SELECT rowid, {$colList} FROM MELAKINFO WHERE EmpID = {$emp}")->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) < 2) continue;
    $sigs = [];
    foreach ($rows as $r) {
        $rid = $r['rowid'];
        unset($r['rowid']);
        $sigs[] = md5(json_encode($r, JSON_UNESCAPED_UNICODE));
    }
    if (count(array_unique($sigs)) === 1) {
        $identicalPairs++;
    } else {
        $complementaryPairs++;
    }
}
echo "EmpID duplicate groups identical: {$identicalPairs}\n";
echo "EmpID duplicate groups different: {$complementaryPairs}\n";

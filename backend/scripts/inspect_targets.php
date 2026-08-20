<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\TargetSystem;
use App\Services\ConnectorFactory;

foreach (TargetSystem::with('connection')->get() as $system) {
    echo "SYSTEM {$system->id}: {$system->name}\n";
    $conn = $system->connection;
    if (! $conn) {
        echo "  (no connection)\n\n";
        continue;
    }
    echo "  type={$conn->database_type} db={$conn->database_name}\n";
    try {
        $connector = ConnectorFactory::make($conn);
        foreach ($connector->getTables() as $table) {
            $pks = $connector->getPrimaryKeys($table);
            echo "  table={$table} pk=" . json_encode($pks, JSON_UNESCAPED_UNICODE) . "\n";
        }
    } catch (Throwable $e) {
        echo "  connector error: {$e->getMessage()}\n";
    }
    echo "\n";
}

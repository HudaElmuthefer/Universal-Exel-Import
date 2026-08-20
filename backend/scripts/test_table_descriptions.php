<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\TargetSystem;
use App\Services\ConnectorFactory;
use App\Services\Mapping\TableDescriptionService;

$system = TargetSystem::with('connection')->find(8);
if (! $system?->connection) {
    echo "System 8 not found\n";
    exit(1);
}

$connector = ConnectorFactory::make($system->connection);
$desc = app(TableDescriptionService::class);

foreach (['MELAKINFO', 'CONTRACTEDEMP', 'SYSTEM_SETTINGS', 'USERS'] as $table) {
    $fields = $connector->getFields($table);
    $count = $connector->countTableRecords($table);
    echo $table . ': ' . $desc->describe($table, $fields, $count) . PHP_EOL;
}

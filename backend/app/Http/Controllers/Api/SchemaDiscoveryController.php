<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TargetSystem;
use App\Services\ConnectorFactory;
use App\Services\Schema\TableDescriptionService;
use Illuminate\Http\Request;

class SchemaDiscoveryController extends Controller
{
    public function tables(Request $request, TargetSystem $targetSystem, TableDescriptionService $descriptions)
    {
        $connector = ConnectorFactory::make($this->requireConnection($targetSystem));

        $tableNames = $connector->getTables();
        $summaries = [];

        foreach ($tableNames as $table) {
            $fields = $connector->getFields($table);
            $fieldNames = array_column($fields, 'name');
            $desc = $descriptions->describe($table, $fieldNames);

            $summaries[] = [
                'name' => $table,
                'description' => $desc['description'],
                'description_key' => $desc['description_key'],
                'description_params' => $desc['description_params'],
                'field_count' => count($fields),
            ];
        }

        AuditLog::create([
            'user_id' => $request->user()->id,
            'target_system_id' => $targetSystem->id,
            'action' => 'schema.discovered',
            'context' => ['table_count' => count($summaries)],
        ]);

        return response()->json([
            'tables' => array_column($summaries, 'name'),
            'table_summaries' => $summaries,
        ]);
    }

    public function tableDetail(Request $request, TargetSystem $targetSystem, string $table)
    {
        $connector = ConnectorFactory::make($this->requireConnection($targetSystem));

        return response()->json([
            'table' => $table,
            'fields' => $connector->getFields($table),
            'primary_keys' => $connector->getPrimaryKeys($table),
            'foreign_keys' => $connector->getForeignKeys($table),
            'indexes' => $connector->getIndexes($table),
        ]);
    }

    private function requireConnection(TargetSystem $targetSystem)
    {
        $connection = $targetSystem->connection;
        if (! $connection) {
            abort(response()->json([
                'message' => 'لا توجد بيانات اتصال محفوظة لهذا النظام',
                'message_key' => 'connection.no_saved_data',
            ], 422));
        }
        return $connection;
    }
}

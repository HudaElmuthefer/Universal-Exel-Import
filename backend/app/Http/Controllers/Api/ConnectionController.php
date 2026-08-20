<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ConnectorCapability;
use App\Models\TargetSystem;
use App\Services\ConnectorFactory;
use Illuminate\Http\Request;

class ConnectionController extends Controller
{
    public function test(Request $request, TargetSystem $targetSystem)
    {
        if ($targetSystem->connection_mode !== 'direct_database') {
            return response()->json([
                'success' => false,
                'message' => 'اختبار الاتصال متاح حالياً فقط لوضع "قاعدة بيانات مباشرة" (دعم REST/GraphQL API قادم في مرحلة لاحقة)',
                'message_key' => 'connection.unsupported_mode',
            ], 422);
        }

        $connection = $targetSystem->connection;
        if (! $connection) {
            return response()->json([
                'success' => false,
                'message' => 'لا توجد بيانات اتصال محفوظة لهذا النظام',
                'message_key' => 'connection.no_saved_data',
            ], 422);
        }

        $connector = ConnectorFactory::make($connection);
        $result = $connector->testConnection();

        if ($result['success']) {
            $capabilities = $connector->capabilities();
            ConnectorCapability::create([
                'target_system_id' => $targetSystem->id,
                'capabilities' => $capabilities,
                'checked_at' => now(),
            ]);
        }

        AuditLog::create([
            'user_id' => $request->user()->id,
            'target_system_id' => $targetSystem->id,
            'action' => 'connection.tested',
            'context' => ['success' => $result['success'], 'message' => $result['message']],
        ]);

        return response()->json($result);
    }
}

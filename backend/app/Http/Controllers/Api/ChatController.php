<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TargetSystem;
use App\Services\ConnectorFactory;
use App\Services\GeminiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class ChatController extends Controller
{
    public function ask(Request $request, GeminiService $gemini)
    {
        $validated = $request->validate([
            'target_system_id' => ['required', 'integer', 'exists:target_systems,id'],
            'question' => ['required', 'string', 'min:2', 'max:1000'],
        ]);

        try {
            $system = TargetSystem::query()
                ->with('connection')
                ->findOrFail((int) $validated['target_system_id']);

            if (! $system->connection) {
                return response()->json([
                    'message' => 'النظام المختار لا يحتوي إعداد اتصال بقاعدة البيانات.',
                ], 422);
            }

            $connector = ConnectorFactory::make($system->connection);
            $connectionTest = $connector->testConnection();

            if (! ($connectionTest['success'] ?? false)) {
                return response()->json([
                    'message' => $connectionTest['message'] ?? 'تعذر الاتصال بقاعدة البيانات المختارة.',
                ], 422);
            }

            $result = $gemini->askDatabase($connector, trim($validated['question']));

            try {
                AuditLog::query()->create([
                    'user_id' => $request->user()?->id,
                    'target_system_id' => $system->id,
                    'action' => 'ai_database_chat',
                    'details' => [
                        'question' => $validated['question'],
                        'sources' => $result['sources'],
                        'result_count' => $result['result_count'],
                    ],
                ]);
            } catch (Throwable $auditError) {
                Log::warning('Chat audit log failed', ['message' => $auditError->getMessage()]);
            }

            return response()->json([
                'agent_version' => 'full-schema-v17',
                'answer' => $result['answer'],
                'sources' => $result['sources'],
                'rows' => $result['rows'],
                'result_count' => $result['result_count'],
                'schema_tables' => $result['schema_tables'],
                'sql' => $result['sql'] ?? null,
            ]);
        } catch (Throwable $e) {
            Log::error('Full-schema chat failed', [
                'target_system_id' => $validated['target_system_id'] ?? null,
                'question' => $validated['question'] ?? null,
                'message' => $e->getMessage(),
                'class' => $e::class,
            ]);

            return response()->json([
                'agent_version' => 'full-schema-v17',
                'message' => config('app.debug')
                    ? $e->getMessage()
                    : 'تعذر تنفيذ سؤال الدردشة على قاعدة البيانات. تحقق من الاتصال ومفتاح Gemini ثم حاول مرة أخرى.',
            ], 500);
        }
    }
}

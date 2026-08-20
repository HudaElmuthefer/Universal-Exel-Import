<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TargetSystem;
use Illuminate\Http\Request;

class TargetSystemController extends Controller
{
    public function index(Request $request)
    {
        return TargetSystem::with('connection', 'capability')->orderByDesc('id')->get();
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:100', 'unique:target_systems,code'],
            'description' => ['nullable', 'string'],
            'environment' => ['required', 'in:development,testing,production'],
            'connection_mode' => ['required', 'in:rest_api,graphql_api,direct_database,custom_connector'],

            // direct_database mode fields (all optional at the DB level; enforced below when relevant)
            'database_type' => ['nullable', 'in:mysql,mariadb,postgresql,sqlserver,sqlite,oracle'],
            'host' => ['nullable', 'string'],
            'port' => ['nullable', 'integer'],
            'database_name' => ['nullable', 'string'],
            'schema_name' => ['nullable', 'string'],
            'username' => ['nullable', 'string'],
            'password' => ['nullable', 'string'],
            'ssl_enabled' => ['boolean'],
            'ssh_tunnel_enabled' => ['boolean'],
            'connection_timeout' => ['nullable', 'integer'],
            'read_timeout' => ['nullable', 'integer'],
            'write_timeout' => ['nullable', 'integer'],
        ]);

        if ($validated['connection_mode'] === 'direct_database' && empty($validated['database_type'])) {
            return response()->json([
                'message' => 'نوع قاعدة البيانات مطلوب في وضع "قاعدة بيانات مباشرة"',
                'message_key' => 'targetSystem.database_type_required',
            ], 422);
        }

        $system = TargetSystem::create([
            'name' => $validated['name'],
            'code' => $validated['code'],
            'description' => $validated['description'] ?? null,
            'environment' => $validated['environment'],
            'connection_mode' => $validated['connection_mode'],
        ]);

        if ($validated['connection_mode'] === 'direct_database') {
            $system->connection()->create([
                'database_type' => $validated['database_type'],
                'host' => $validated['host'] ?? null,
                'port' => $validated['port'] ?? null,
                'database_name' => $validated['database_name'] ?? null,
                'schema_name' => $validated['schema_name'] ?? null,
                'username' => $validated['username'] ?? null,
                'password' => $validated['password'] ?? null,
                'ssl_enabled' => $validated['ssl_enabled'] ?? false,
                'ssh_tunnel_enabled' => $validated['ssh_tunnel_enabled'] ?? false,
                'connection_timeout' => $validated['connection_timeout'] ?? 10,
                'read_timeout' => $validated['read_timeout'] ?? 30,
                'write_timeout' => $validated['write_timeout'] ?? 30,
            ]);
        }

        AuditLog::create([
            'user_id' => $request->user()->id,
            'target_system_id' => $system->id,
            'action' => 'target_system.created',
            'context' => ['name' => $system->name, 'connection_mode' => $system->connection_mode],
        ]);

        return response()->json($system->load('connection'), 201);
    }

    public function show(TargetSystem $targetSystem)
    {
        return $targetSystem->load('connection', 'capability');
    }

    public function update(Request $request, TargetSystem $targetSystem)
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'environment' => ['sometimes', 'in:development,testing,production'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $targetSystem->update($validated);

        AuditLog::create([
            'user_id' => $request->user()->id,
            'target_system_id' => $targetSystem->id,
            'action' => 'target_system.updated',
            'context' => $validated,
        ]);

        return $targetSystem->load('connection');
    }

    public function destroy(Request $request, TargetSystem $targetSystem)
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'target_system_id' => $targetSystem->id,
            'action' => 'target_system.deleted',
            'context' => ['name' => $targetSystem->name],
        ]);

        $targetSystem->delete();
        return response()->json(['message' => 'تم الحذف', 'message_key' => 'common.deleted']);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TargetConnection extends Model
{
    protected $fillable = [
        'target_system_id',
        'database_type',
        'host',
        'port',
        'database_name',
        'schema_name',
        'username',
        'password',
        'token',
        'base_url',
        'api_url',
        'ssl_enabled',
        'ssh_tunnel_enabled',
        'connection_timeout',
        'read_timeout',
        'write_timeout',
    ];

    // Encrypted at rest automatically on save/read via Eloquent's built-in cast.
    // Never returned in plain text: also excluded from array/JSON serialization.
    protected $casts = [
        'password' => 'encrypted',
        'token' => 'encrypted',
        'ssl_enabled' => 'boolean',
        'ssh_tunnel_enabled' => 'boolean',
    ];

    protected $hidden = [
        'password',
        'token',
    ];

    public function targetSystem(): BelongsTo
    {
        return $this->belongsTo(TargetSystem::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TargetSystem extends Model
{
    protected $fillable = [
        'name',
        'code',
        'description',
        'environment',
        'connection_mode',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function connection(): HasOne
    {
        return $this->hasOne(TargetConnection::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function capability(): HasOne
    {
        return $this->hasOne(ConnectorCapability::class)->latestOfMany();
    }
}

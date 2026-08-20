<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConnectorCapability extends Model
{
    protected $fillable = [
        'target_system_id',
        'capabilities',
        'checked_at',
    ];

    protected $casts = [
        'capabilities' => 'array',
        'checked_at' => 'datetime',
    ];

    public function targetSystem(): BelongsTo
    {
        return $this->belongsTo(TargetSystem::class);
    }
}

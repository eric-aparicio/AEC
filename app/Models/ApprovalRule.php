<?php

namespace App\Models;

use App\Models\Concerns\HasTenancy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ApprovalRule extends Model
{
    use HasUuids, SoftDeletes, HasTenancy;

    protected $fillable = [
        'tenant_id', 'name', 'description', 'priority', 'is_active',
        'conditions', 'steps_config', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'conditions'   => 'array',
        'steps_config' => 'array',
        'is_active'    => 'boolean',
    ];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }
}

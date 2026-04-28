<?php

namespace App\Models;

use App\Models\Concerns\HasTenancy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Asset extends Model
{
    use HasUuids, SoftDeletes, HasTenancy;

    const TYPE_SYSTEM          = 'system';
    const TYPE_APPLICATION     = 'application';
    const TYPE_SERVER          = 'server';
    const TYPE_DATABASE        = 'database';
    const TYPE_POLICY          = 'policy';
    const TYPE_CONTROL         = 'control';
    const TYPE_SERVICE_ACCOUNT = 'service_account';
    const TYPE_CODEBASE        = 'codebase';

    protected $fillable = [
        'tenant_id', 'type', 'name', 'description', 'owner_id',
        'criticality', 'environment', 'external_id', 'attributes', 'is_active',
    ];

    protected $casts = [
        'attributes' => 'array',
        'is_active'  => 'boolean',
    ];

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function exceptionRequests()
    {
        return $this->hasMany(ExceptionRequest::class, 'asset_target_id');
    }
}

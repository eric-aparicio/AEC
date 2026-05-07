<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    use HasUuids, SoftDeletes, HasFactory;

    protected $fillable = [
        'name', 'slug', 'domain', 'plan',
        'max_active_exceptions', 'max_users', 'max_approval_rules',
        'max_extensions_default', 'data_retention_years', 'periodic_review_days',
        'is_active', 'settings', 'timezone', 'locale', 'onboarded_at',
    ];

    protected $casts = [
        'settings'      => 'array',
        'is_active'     => 'boolean',
        'onboarded_at'  => 'datetime',
    ];

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function exceptionRequests()
    {
        return $this->hasMany(ExceptionRequest::class);
    }

    public function assets()
    {
        return $this->hasMany(Asset::class);
    }

    public function approvalRules()
    {
        return $this->hasMany(ApprovalRule::class);
    }
}

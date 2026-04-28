<?php

namespace App\Models;

use App\Models\Concerns\HasTenancy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Vendor extends Model
{
    use HasUuids, HasTenancy;

    protected $fillable = [
        'tenant_id', 'name', 'contact_email', 'nda_status', 'nda_expiry_date', 'is_active',
    ];

    protected $casts = [
        'nda_expiry_date' => 'date',
        'is_active'       => 'boolean',
    ];
}

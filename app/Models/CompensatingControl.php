<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CompensatingControl extends Model
{
    use HasUuids;

    protected $fillable = [
        'exception_request_id', 'description', 'type', 'owner_id',
        'status', 'verified_at', 'verified_by', 'evidence_attachment_id',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
    ];

    const STATUS_PLANNED  = 'planned';
    const STATUS_ACTIVE   = 'active';
    const STATUS_VERIFIED = 'verified';

    const TYPES = [
        'monitoring', 'network_segmentation', 'mfa_alternative',
        'audit_logging', 'access_restriction', 'other',
    ];

    public function exceptionRequest()
    {
        return $this->belongsTo(ExceptionRequest::class);
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function verifiedBy()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}

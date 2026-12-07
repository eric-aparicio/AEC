<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ExtensionRequest extends Model
{
    use HasUuids;

    const STATE_PENDING  = 'pending';
    const STATE_APPROVED = 'approved';
    const STATE_REJECTED = 'rejected';

    protected $fillable = [
        'exception_request_id', 'requested_by', 'new_date_end', 'reason',
        'risk_delta_justification', 'state', 'approved_by', 'rejected_by',
        'reviewed_at', 'is_reapproval_required',
    ];

    protected $casts = [
        'new_date_end'           => 'date',
        'reviewed_at'            => 'datetime',
        'is_reapproval_required' => 'boolean',
    ];

    public function exceptionRequest()
    {
        return $this->belongsTo(ExceptionRequest::class);
    }

    public function requestedBy()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejectedBy()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }
}

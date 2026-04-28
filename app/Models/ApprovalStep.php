<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ApprovalStep extends Model
{
    use HasUuids;

    const STATE_PENDING   = 'pending';
    const STATE_APPROVED  = 'approved';
    const STATE_REJECTED  = 'rejected';
    const STATE_DELEGATED = 'delegated';
    const STATE_EXPIRED   = 'expired';
    const STATE_SKIPPED   = 'skipped';

    protected $fillable = [
        'exception_request_id', 'step_order', 'approver_type',
        'approver_id', 'group_id', 'state', 'decided_at', 'decided_by',
        'comment', 'delegated_to', 'timeout_hours', 'escalate_to_id',
        'is_quorum', 'quorum_required_count', 'escalated_at',
    ];

    protected $casts = [
        'decided_at'   => 'datetime',
        'escalated_at' => 'datetime',
        'is_quorum'    => 'boolean',
    ];

    public function exceptionRequest()
    {
        return $this->belongsTo(ExceptionRequest::class);
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    public function decidedBy()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

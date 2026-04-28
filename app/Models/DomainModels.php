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

class RiskAssessment extends Model
{
    use HasUuids;

    protected $fillable = [
        'exception_request_id',
        'privilege_type_score', 'environment_score', 'data_sensitivity_score',
        'duration_score', 'vendor_score', 'total_score', 'risk_level',
        'manual_override', 'override_justification', 'overridden_by',
    ];

    protected $casts = [
        'manual_override' => 'boolean',
    ];

    public function exceptionRequest()
    {
        return $this->belongsTo(ExceptionRequest::class);
    }

    /**
     * Calculate total score from component scores.
     * max = 25 + 25 + 25 + 15 + 10 = 100
     */
    public function calculateTotal(): int
    {
        return $this->privilege_type_score
             + $this->environment_score
             + $this->data_sensitivity_score
             + $this->duration_score
             + $this->vendor_score;
    }

    public static function deriveLevelFromScore(int $score): string
    {
        return match (true) {
            $score <= 25 => 'low',
            $score <= 50 => 'medium',
            $score <= 75 => 'high',
            default      => 'critical',
        };
    }
}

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

    public function exceptionRequest()
    {
        return $this->belongsTo(ExceptionRequest::class);
    }
}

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
}

class Attachment extends Model
{
    use HasUuids, HasTenancy, SoftDeletes;

    protected $fillable = [
        'tenant_id', 'exception_request_id', 'uploaded_by',
        'filename', 'disk_path', 'mime_type', 'size_bytes', 'purpose', 'is_private',
    ];

    protected $casts = [
        'is_private' => 'boolean',
    ];

    public function exceptionRequest()
    {
        return $this->belongsTo(ExceptionRequest::class);
    }
}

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

class BusinessUnit extends Model
{
    use HasUuids, HasTenancy;

    protected $fillable = ['tenant_id', 'name', 'code', 'head_user_id'];

    public function exceptionRequests()
    {
        return $this->hasMany(ExceptionRequest::class);
    }
}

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

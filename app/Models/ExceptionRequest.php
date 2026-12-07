<?php

namespace App\Models;

use App\Models\Concerns\HasTenancy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ExceptionRequest extends Model
{
    use HasUuids, SoftDeletes, HasTenancy;

    // State machine constants
    const STATE_DRAFT               = 'draft';
    const STATE_SUBMITTED           = 'submitted';
    const STATE_UNDER_REVIEW        = 'under_review';
    const STATE_AWAITING_APPROVAL   = 'awaiting_approval';
    const STATE_APPROVED            = 'approved';
    const STATE_EXPIRING_SOON       = 'expiring_soon';
    const STATE_EXTENSION_REQUESTED = 'extension_requested';
    const STATE_EXTENSION_APPROVED  = 'extension_approved';
    const STATE_EXTENSION_REJECTED  = 'extension_rejected';
    const STATE_EXPIRED             = 'expired';
    const STATE_PENDING_CLOSURE     = 'pending_closure';
    const STATE_CLOSED              = 'closed';
    const STATE_REJECTED            = 'rejected';
    const STATE_REVOKED             = 'revoked';
    const STATE_ARCHIVED            = 'archived';

    // Type constants
    const TYPE_ACCESS_ELEVATION = 'access_elevation';
    const TYPE_MFA_EXCEPTION    = 'mfa_exception';
    const TYPE_VENDOR_ACCESS    = 'vendor_access';
    const TYPE_BREAK_GLASS      = 'break_glass';
    const TYPE_SOD_EXCEPTION    = 'sod_exception';
    const TYPE_SHADOW_IT        = 'shadow_it';
    const TYPE_LEGACY_SYSTEM    = 'legacy_system';

    // Criticality constants
    const CRITICALITY_LOW      = 'low';
    const CRITICALITY_MEDIUM   = 'medium';
    const CRITICALITY_HIGH     = 'high';
    const CRITICALITY_CRITICAL = 'critical';

    // Valid state transitions map: current_state => [allowed_next_states]
    const TRANSITIONS = [
        self::STATE_DRAFT               => [self::STATE_SUBMITTED],
        self::STATE_SUBMITTED           => [self::STATE_UNDER_REVIEW, self::STATE_REJECTED],
        self::STATE_UNDER_REVIEW        => [self::STATE_AWAITING_APPROVAL, self::STATE_REJECTED],
        self::STATE_AWAITING_APPROVAL   => [self::STATE_APPROVED, self::STATE_REJECTED, self::STATE_REVOKED],
        self::STATE_APPROVED            => [self::STATE_EXPIRING_SOON, self::STATE_EXTENSION_REQUESTED, self::STATE_EXPIRED, self::STATE_PENDING_CLOSURE, self::STATE_CLOSED, self::STATE_REVOKED],
        self::STATE_EXPIRING_SOON       => [self::STATE_EXTENSION_REQUESTED, self::STATE_EXPIRED, self::STATE_PENDING_CLOSURE, self::STATE_CLOSED, self::STATE_REVOKED],
        // An extension decision returns the exception to an active state
        self::STATE_EXTENSION_REQUESTED => [self::STATE_APPROVED, self::STATE_EXPIRING_SOON, self::STATE_EXTENSION_APPROVED, self::STATE_EXTENSION_REJECTED, self::STATE_EXPIRED, self::STATE_PENDING_CLOSURE, self::STATE_CLOSED, self::STATE_REVOKED],
        self::STATE_EXTENSION_APPROVED  => [self::STATE_APPROVED],
        self::STATE_EXTENSION_REJECTED  => [self::STATE_EXPIRED],
        self::STATE_EXPIRED             => [self::STATE_PENDING_CLOSURE],
        self::STATE_PENDING_CLOSURE     => [self::STATE_CLOSED],
        self::STATE_CLOSED              => [self::STATE_ARCHIVED],
        self::STATE_REJECTED            => [self::STATE_ARCHIVED],
        self::STATE_REVOKED             => [self::STATE_ARCHIVED],
        self::STATE_ARCHIVED            => [],
    ];

    protected $fillable = [
        'tenant_id', 'human_readable_id', 'type', 'title',
        'business_justification', 'technical_justification',
        'requester_id', 'asset_target_id', 'asset_target_type',
        'risk_score', 'risk_score_manual_override', 'risk_override_reason',
        'criticality', 'environment', 'date_start', 'date_end', 'duration_days',
        'max_extensions', 'extensions_used',
        'compensating_controls_required', 'compensating_controls_met',
        'state', 'previous_state',
        'submitted_at', 'approved_at', 'expired_at', 'closed_at', 'revoked_at',
        'closed_by', 'revoked_by', 'revoked_reason', 'closure_evidence',
        'is_break_glass', 'break_glass_reviewed_at', 'break_glass_reviewer_id', 'break_glass_incident_flag',
        'tags', 'business_unit_id', 'vendor_id', 'watchers', 'origin', 'anonymized_at',
        'last_periodic_review_at', 'last_periodic_reviewer_id',
    ];

    protected $casts = [
        'date_start'                    => 'date',
        'date_end'                      => 'date',
        'submitted_at'                  => 'datetime',
        'approved_at'                   => 'datetime',
        'expired_at'                    => 'datetime',
        'closed_at'                     => 'datetime',
        'revoked_at'                    => 'datetime',
        'break_glass_reviewed_at'       => 'datetime',
        'anonymized_at'                 => 'datetime',
        'last_periodic_review_at'       => 'datetime',
        'tags'                          => 'array',
        'watchers'                      => 'array',
        'is_break_glass'                => 'boolean',
        'break_glass_incident_flag'     => 'boolean',
        'compensating_controls_required'=> 'boolean',
        'compensating_controls_met'     => 'boolean',
    ];

    // -----------------------------------------------------------------------
    // Relationships
    // -----------------------------------------------------------------------

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function lastPeriodicReviewer()
    {
        return $this->belongsTo(User::class, 'last_periodic_reviewer_id');
    }

    public function asset()
    {
        return $this->belongsTo(Asset::class, 'asset_target_id');
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function businessUnit()
    {
        return $this->belongsTo(BusinessUnit::class);
    }

    public function riskAssessment()
    {
        return $this->hasOne(RiskAssessment::class);
    }

    public function compensatingControls()
    {
        return $this->hasMany(CompensatingControl::class);
    }

    public function approvalSteps()
    {
        return $this->hasMany(ApprovalStep::class)->orderBy('step_order');
    }

    public function currentApprovalStep()
    {
        return $this->hasOne(ApprovalStep::class)->where('state', 'pending')->orderBy('step_order');
    }

    public function extensionRequests()
    {
        return $this->hasMany(ExtensionRequest::class);
    }

    public function attachments()
    {
        return $this->hasMany(Attachment::class);
    }

    public function auditLogs()
    {
        return $this->hasMany(AuditLog::class, 'entity_id')
                    ->where('entity_type', 'exception_request')
                    ->orderBy('id', 'desc');
    }

    // -----------------------------------------------------------------------
    // State machine helpers
    // -----------------------------------------------------------------------

    public function canTransitionTo(string $newState): bool
    {
        return in_array($newState, self::TRANSITIONS[$this->state] ?? [], true);
    }

    public function isActive(): bool
    {
        return in_array($this->state, [
            self::STATE_APPROVED,
            self::STATE_EXPIRING_SOON,
            self::STATE_EXTENSION_REQUESTED,
        ], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this->state, [
            self::STATE_CLOSED,
            self::STATE_REVOKED,
            self::STATE_ARCHIVED,
        ], true);
    }

    public function canBeArchived(): bool
    {
        return $this->canTransitionTo(self::STATE_ARCHIVED);
    }

    /**
     * Active exceptions must be re-confirmed every periodic_review_days.
     */
    public function isPeriodicReviewDue(?int $periodDays): bool
    {
        if (! $periodDays || ! in_array($this->state, [self::STATE_APPROVED, self::STATE_EXPIRING_SOON], true)) {
            return false;
        }
        $since = $this->last_periodic_review_at ?? $this->approved_at;

        return $since !== null && $since->lte(now()->subDays($periodDays));
    }

    public function canBeRevoked(): bool
    {
        return $this->isActive() || $this->state === self::STATE_AWAITING_APPROVAL;
    }

    public function needsBreakGlassReview(): bool
    {
        return $this->is_break_glass
            && $this->approved_at !== null
            && $this->break_glass_reviewed_at === null;
    }

    public function effectiveRiskScore(): int
    {
        return (int) ($this->risk_score_manual_override ?? $this->risk_score);
    }

    public function getRiskLevel(): string
    {
        $score = $this->effectiveRiskScore();
        return match (true) {
            $score <= 25  => 'low',
            $score <= 50  => 'medium',
            $score <= 75  => 'high',
            default       => 'critical',
        };
    }

    public function requiresCompensatingControls(): bool
    {
        return in_array($this->getRiskLevel(), ['high', 'critical'], true);
    }

    /**
     * Generate unique human-readable ID: AEC-YYYY-NNNNN
     */
    public static function generateHumanReadableId(string $tenantId): string
    {
        $year    = now()->year;
        $prefix  = "AEC-{$year}-";
        // human_readable_id is globally unique: include other tenants and soft-deleted rows
        $latest  = static::withoutGlobalScope(\App\Models\Scopes\TenantScope::class)
                         ->withTrashed()
                         ->where('human_readable_id', 'like', $prefix . '%')
                         ->lockForUpdate()
                         ->max('human_readable_id');

        $nextNum = $latest ? (intval(substr($latest, -5)) + 1) : 1;
        return $prefix . str_pad($nextNum, 5, '0', STR_PAD_LEFT);
    }
}

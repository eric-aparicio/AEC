<?php

namespace App\Http\Controllers;

use App\Models\ApprovalRule;
use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index()
    {
        $user = Auth::user();

        $baseQuery = fn () => ExceptionRequest::query();

        // Role-based data scope for dashboard
        if ($user->isRequester()) {
            $baseQuery = fn () => ExceptionRequest::where('requester_id', $user->id);
        }

        $stats = [
            'active'            => ($baseQuery)()->whereIn('state', ['approved', 'expiring_soon', 'extension_requested'])->count(),
            'expiring_soon'     => ($baseQuery)()->where('state', 'expiring_soon')->count(),
            'pending_approval'  => ($baseQuery)()->whereIn('state', ['submitted', 'under_review', 'awaiting_approval'])->count(),
            'pending_closure'   => ($baseQuery)()->where('state', 'pending_closure')->count(),
            'critical_active'   => ($baseQuery)()->where('criticality', 'critical')->whereIn('state', ['approved', 'expiring_soon'])->count(),
            'break_glass_unreviewed' => ($baseQuery)()->where('is_break_glass', true)
                                                         ->whereNotNull('approved_at')
                                                         ->whereNull('break_glass_reviewed_at')
                                                         ->count(),
        ];

        // Recent exceptions for quick access
        $recent = ($baseQuery)()
            ->with(['requester', 'riskAssessment'])
            ->whereNotIn('state', ['closed', 'archived'])
            ->orderBy('updated_at', 'desc')
            ->limit(8)
            ->get();

        // Expiring in next 7 days
        $expiring = ($baseQuery)()
            ->with(['requester'])
            ->whereIn('state', ['approved', 'expiring_soon', 'extension_requested'])
            ->whereDate('date_end', '<=', today()->addDays(7))
            ->orderBy('date_end', 'asc')
            ->limit(5)
            ->get();

        // Pending approvals for this user (if they can approve)
        $pendingApprovals = [];
        if ($user->canApprove()) {
            $pendingApprovals = app(\App\Services\ApprovalEngine::class)->actionableStepsQuery($user)
                ->with(['exceptionRequest.requester'])
                ->orderBy('created_at', 'asc')
                ->limit(5)
                ->get();
        }

        return Inertia::render('Dashboard', [
            'focus'           => $this->focus($user),
            'stats'           => $stats,
            'recent'          => $recent,
            'expiring'        => $expiring,
            'pendingApprovals'=> $pendingApprovals,
            'user'            => $user->only('id', 'name', 'role', 'tenant_id'),
        ]);
    }

    /**
     * Role-specific panel: what this person should look at first.
     */
    protected function focus(User $user): array
    {
        return match (true) {
            $user->isPlatformAdmin()  => $this->platformFocus(),
            $user->isAuditor()        => $this->auditorFocus($user),
            $user->isRequester()      => $this->requesterFocus($user),
            default                   => $this->reviewerFocus($user),
        };
    }

    protected function requesterFocus(User $user): array
    {
        $mine = ExceptionRequest::where('requester_id', $user->id);

        return [
            'kind'   => 'requester',
            'counts' => [
                'draft'       => (clone $mine)->where('state', ExceptionRequest::STATE_DRAFT)->count(),
                'in_approval' => (clone $mine)->whereIn('state', ['submitted', 'under_review', 'awaiting_approval'])->count(),
                'active'      => (clone $mine)->whereIn('state', ['approved', 'expiring_soon', 'extension_requested'])->count(),
                'rejected'    => (clone $mine)->where('state', ExceptionRequest::STATE_REJECTED)->count(),
            ],
            'items' => (clone $mine)
                ->where(fn ($q) => $q
                    ->where('state', ExceptionRequest::STATE_DRAFT)
                    ->orWhere('state', 'pending_closure')
                    ->orWhere(fn ($q) => $q->where('state', 'expiring_soon')))
                ->orderBy('date_end')
                ->limit(8)
                ->get(['id', 'human_readable_id', 'title', 'state', 'date_end'])
                ->map(fn ($e) => $this->item($e, match ($e->state) {
                    'draft'           => __('Finish and submit the draft'),
                    'pending_closure' => __('Provide closure evidence'),
                    default           => __('Expiring: request an extension or let it close'),
                })),
        ];
    }

    protected function reviewerFocus(User $user): array
    {
        $items = collect();
        $tenant = $user->tenant;

        if ($user->hasRole('security_reviewer', 'tenant_admin')) {
            ExceptionRequest::where('is_break_glass', true)
                ->whereNotNull('approved_at')->whereNull('break_glass_reviewed_at')
                ->where('requester_id', '!=', $user->id)
                ->limit(10)->get(['id', 'human_readable_id', 'title', 'state', 'date_end'])
                ->each(fn ($e) => $items->push($this->item($e, __('Break-glass post-hoc review'), 'urgent')));

            ExceptionRequest::whereIn('state', ['approved', 'expiring_soon', 'extension_requested'])
                ->where('requester_id', '!=', $user->id)
                ->limit(200)->get()
                ->filter(fn ($e) => $e->isPeriodicReviewDue($tenant?->periodic_review_days))
                ->take(10)
                ->each(fn ($e) => $items->push($this->item($e, __('Periodic re-certification due'), 'warning')));
        }

        if ($user->hasRole('security_reviewer', 'asset_owner', 'tenant_admin')) {
            ExceptionRequest::whereIn('state', ['approved', 'expiring_soon', 'extension_requested'])
                ->where('requester_id', '!=', $user->id)
                ->whereHas('compensatingControls', fn ($q) => $q->where('status', '!=', 'verified'))
                ->limit(10)->get(['id', 'human_readable_id', 'title', 'state', 'date_end'])
                ->each(fn ($e) => $items->push($this->item($e, __('Compensating controls to verify'))));
        }

        $focus = ['kind' => 'reviewer', 'items' => $items->values()];

        if ($user->isTenantAdmin() && $tenant) {
            $focus['kind']  = 'admin';
            $focus['usage'] = [
                ['label' => __('Users'),           'used' => User::where('is_active', true)->count(), 'max' => $tenant->max_users],
                ['label' => __('Open exceptions'), 'used' => ExceptionRequest::whereNotIn('state', ['closed', 'rejected', 'revoked', 'archived', 'expired'])->count(), 'max' => $tenant->max_active_exceptions],
                ['label' => __('Approval rules'),  'used' => ApprovalRule::count(), 'max' => $tenant->max_approval_rules],
            ];
        }

        return $focus;
    }

    protected function auditorFocus(User $user): array
    {
        $since = now()->subDays(30);

        return [
            'kind'  => 'auditor',
            'chain' => AuditLog::verifyChain($user->tenant_id),
            'counts' => [
                'events_30d'      => AuditLog::where('created_at', '>=', $since)->count(),
                'break_glass_30d' => ExceptionRequest::where('is_break_glass', true)->where('created_at', '>=', $since)->count(),
                'risk_overrides'  => AuditLog::where('action', 'risk_overridden')->where('created_at', '>=', $since)->count(),
                'revoked_30d'     => AuditLog::where('action', 'revoked')->where('created_at', '>=', $since)->count(),
            ],
            'byState' => ExceptionRequest::selectRaw('state, count(*) as total')
                ->groupBy('state')->orderByDesc('total')->pluck('total', 'state'),
        ];
    }

    protected function platformFocus(): array
    {
        return [
            'kind'   => 'platform',
            'counts' => [
                'tenants'        => Tenant::count(),
                'active_tenants' => Tenant::where('is_active', true)->count(),
                'users'          => User::count(),
                'exceptions'     => ExceptionRequest::count(),
            ],
        ];
    }

    protected function item(ExceptionRequest $e, string $reason, string $tone = 'default'): array
    {
        return [
            'id'                => $e->id,
            'human_readable_id' => $e->human_readable_id,
            'title'             => $e->title,
            'state'             => $e->state,
            'date_end'          => $e->date_end,
            'reason'            => $reason,
            'tone'              => $tone,
        ];
    }
}

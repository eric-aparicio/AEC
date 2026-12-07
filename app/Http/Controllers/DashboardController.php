<?php

namespace App\Http\Controllers;

use App\Models\ExceptionRequest;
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
            'stats'           => $stats,
            'recent'          => $recent,
            'expiring'        => $expiring,
            'pendingApprovals'=> $pendingApprovals,
            'user'            => $user->only('id', 'name', 'role', 'tenant_id'),
        ]);
    }
}

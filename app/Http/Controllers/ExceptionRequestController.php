<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Models\User;
use App\Services\ApprovalEngine;
use App\Services\ExceptionRequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class ExceptionRequestController extends Controller
{
    public function __construct(
        protected ExceptionRequestService $service,
        protected ApprovalEngine          $engine,
    ) {}

    /**
     * GET /exceptions - Operational inbox with filters
     */
    public function index(Request $request): Response
    {
        $query = ExceptionRequest::with(['requester', 'asset', 'vendor', 'riskAssessment'])
                                  ->orderBy('date_end', 'asc');

        // Apply filters
        if ($request->filled('state')) {
            $query->where('state', $request->state);
        }
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('criticality')) {
            $query->where('criticality', $request->criticality);
        }
        if ($request->filled('environment')) {
            $query->where('environment', $request->environment);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('human_readable_id', 'like', "%{$search}%")
                  ->orWhere('business_justification', 'like', "%{$search}%");
            });
        }

        // Role-based filtering: Requesters only see their own
        /** @var User $user */
        $user = Auth::user();
        if ($user->isRequester()) {
            $query->where('requester_id', $user->id);
        }

        $exceptions = $query->paginate(25)->withQueryString();

        return Inertia::render('Exceptions/Index', [
            'exceptions' => $exceptions,
            'filters'    => $request->only(['state', 'type', 'criticality', 'environment', 'search']),
            'stats'      => $this->getDashboardStats($user->tenant_id),
        ]);
    }

    /**
     * GET /exceptions/create - Request wizard step 1
     */
    public function create(): Response
    {
        $user = Auth::user();

        return Inertia::render('Exceptions/Create', [
            'assets'        => \App\Models\Asset::select('id', 'name', 'type', 'criticality', 'environment')->get(),
            'vendors'       => \App\Models\Vendor::where('is_active', true)->select('id', 'name')->get(),
            'businessUnits' => \App\Models\BusinessUnit::select('id', 'name')->get(),
            'types'         => [
                ExceptionRequest::TYPE_ACCESS_ELEVATION => 'Elevación de Privilegios',
                ExceptionRequest::TYPE_MFA_EXCEPTION    => 'Excepción de MFA',
                ExceptionRequest::TYPE_VENDOR_ACCESS    => 'Acceso de Proveedor',
                ExceptionRequest::TYPE_BREAK_GLASS      => 'Break-Glass (Emergencia)',
                ExceptionRequest::TYPE_SOD_EXCEPTION    => 'Excepción de Segregación de Funciones',
                ExceptionRequest::TYPE_SHADOW_IT        => 'Shadow IT Controlado',
                ExceptionRequest::TYPE_LEGACY_SYSTEM    => 'Sistema Legacy',
            ],
        ]);
    }

    /**
     * POST /exceptions - Create new exception request
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'type'                   => 'required|string|in:access_elevation,mfa_exception,vendor_access,break_glass,sod_exception,shadow_it,legacy_system',
            'title'                  => 'required|string|max:255',
            'business_justification' => 'required|string|min:50',
            'technical_justification'=> 'nullable|string',
            'asset_target_id'        => 'nullable|uuid',
            'date_start'             => 'required|date|after_or_equal:today',
            'date_end'               => 'required|date|after:date_start',
            'environment'            => 'required|in:prod,pre,qa,dev',
            'vendor_id'              => 'nullable|uuid',
            'business_unit_id'       => 'nullable|uuid',
            'tags'                   => 'nullable|array',
            'compensating_controls_required' => 'nullable|boolean',
        ]);

        // Shadow IT: enforce max 90 days
        if ($data['type'] === ExceptionRequest::TYPE_SHADOW_IT) {
            $days = now()->diffInDays($data['date_end']);
            if ($days > 90) {
                return back()->withErrors(['date_end' => 'Shadow IT exceptions cannot exceed 90 days.']);
            }
        }

        /** @var User $user */
        $user      = Auth::user();
        $exception = $this->service->create($data, $user);

        return redirect()->route('exceptions.show', $exception->id)
                         ->with('success', "Exception {$exception->human_readable_id} created.");
    }

    /**
     * GET /exceptions/{id} - Exception detail with timeline
     */
    public function show(ExceptionRequest $exception): Response
    {
        $this->authorize('view', $exception);

        $exception->load([
            'requester',
            'asset',
            'vendor',
            'businessUnit',
            'riskAssessment',
            'compensatingControls.owner',
            'approvalSteps.approver',
            'approvalSteps.decidedBy',
            'extensionRequests.requestedBy',
            'attachments',
            'auditLogs.actor',
        ]);

        return Inertia::render('Exceptions/Show', [
            'exception' => $exception,
        ]);
    }

    /**
     * POST /exceptions/{id}/submit
     */
    public function submit(ExceptionRequest $exception)
    {
        $this->authorize('update', $exception);
        $user = Auth::user();

        $exception = $this->service->submit($exception, $user);

        return redirect()->route('exceptions.show', $exception->id)
                         ->with('success', 'Exception submitted for approval.');
    }

    /**
     * POST /exceptions/{id}/revoke
     */
    public function revoke(Request $request, ExceptionRequest $exception)
    {
        $this->authorize('revoke', $exception);

        $data = $request->validate([
            'reason' => 'required|string|min:20',
        ]);

        $this->service->revoke($exception, Auth::user(), $data['reason']);

        return redirect()->route('exceptions.show', $exception->id)
                         ->with('success', 'Exception revoked.');
    }

    /**
     * POST /exceptions/{id}/close
     */
    public function close(Request $request, ExceptionRequest $exception)
    {
        $this->authorize('close', $exception);

        $data = $request->validate([
            'closure_evidence' => 'nullable|string',
        ]);

        $this->service->close($exception, Auth::user(), $data['closure_evidence'] ?? null);

        return redirect()->route('exceptions.show', $exception->id)
                         ->with('success', 'Exception closed successfully.');
    }

    // -----------------------------------------------------------------------
    // Dashboard stats helper
    // -----------------------------------------------------------------------

    protected function getDashboardStats(string $tenantId): array
    {
        $base = ExceptionRequest::where('tenant_id', $tenantId);

        return [
            'active'           => (clone $base)->where('state', 'approved')->count(),
            'expiring_soon'    => (clone $base)->where('state', 'expiring_soon')->count(),
            'pending_approval' => (clone $base)->whereIn('state', ['submitted', 'under_review', 'awaiting_approval'])->count(),
            'pending_closure'  => (clone $base)->where('state', 'pending_closure')->count(),
            'critical'         => (clone $base)->where('criticality', 'critical')->whereIn('state', ['approved', 'expiring_soon'])->count(),
        ];
    }
}

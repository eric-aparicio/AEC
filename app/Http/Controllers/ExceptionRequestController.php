<?php

namespace App\Http\Controllers;

use App\Exceptions\WorkflowException;
use App\Models\Asset;
use App\Models\BusinessUnit;
use App\Models\CompensatingControl;
use App\Models\ExceptionRequest;
use App\Models\ExtensionRequest;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ApprovalEngine;
use App\Services\ExceptionRequestService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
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
        foreach (['state', 'type', 'criticality', 'environment'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, (string) $request->input($filter));
            }
        }
        if ($request->filled('search')) {
            $search = (string) $request->input('search');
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
            'stats'      => $this->getDashboardStats($user),
        ]);
    }

    /**
     * GET /exceptions/create - Request wizard
     */
    public function create(): Response
    {
        return Inertia::render('Exceptions/Create', [
            'assets'        => Asset::where('is_active', true)
                                    ->get(['id', 'name', 'type', 'criticality', 'environment', 'attributes'])
                                    ->map(fn (Asset $a) => [
                                        'id'                  => $a->id,
                                        'name'                => $a->name,
                                        'type'                => $a->type,
                                        'criticality'         => $a->criticality,
                                        'environment'         => $a->environment,
                                        'data_classification' => $a->getAttribute('attributes')['data_classification'] ?? 'internal',
                                    ]),
            'vendors'       => Vendor::where('is_active', true)->select('id', 'name')->get(),
            'businessUnits' => BusinessUnit::select('id', 'name')->get(),
            'controlTypes'  => CompensatingControl::TYPES,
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
     * POST /exceptions - Create a new exception request.
     * With submit=true (the wizard default) it is submitted right away.
     */
    public function store(Request $request)
    {
        /** @var User $user */
        $user     = Auth::user();
        $tenantId = $user->tenant_id;
        $inTenant = fn (string $table) => Rule::exists($table, 'id')->where('tenant_id', $tenantId);

        $data = $request->validate([
            'type'                   => 'required|string|in:access_elevation,mfa_exception,vendor_access,break_glass,sod_exception,shadow_it,legacy_system',
            'title'                  => 'required|string|min:5|max:255',
            'business_justification' => 'required|string|min:50',
            'technical_justification'=> 'nullable|string|max:10000',
            'asset_target_id'        => ['nullable', 'uuid', $inTenant('assets')->whereNull('deleted_at')->where('is_active', true)],
            'date_start'             => 'required|date|after_or_equal:today',
            'date_end'               => 'required|date|after:date_start',
            'environment'            => 'required|in:prod,pre,qa,dev',
            'vendor_id'              => ['nullable', 'uuid', $inTenant('vendors')->where('is_active', true)],
            'business_unit_id'       => ['nullable', 'uuid', $inTenant('business_units')],
            'tags'                   => 'nullable|array',
            'tags.*'                 => 'string|max:50',
            'compensating_controls'               => 'nullable|array|max:20',
            'compensating_controls.*.type'        => ['required', Rule::in(CompensatingControl::TYPES)],
            'compensating_controls.*.description' => 'required|string|min:10|max:2000',
        ]);

        // Vendor access must name the vendor
        if ($data['type'] === ExceptionRequest::TYPE_VENDOR_ACCESS && empty($data['vendor_id'])) {
            return back()->withErrors(['vendor_id' => 'Vendor access exceptions must specify the vendor.'])->withInput();
        }

        // Shadow IT: enforce max 90 days
        if ($data['type'] === ExceptionRequest::TYPE_SHADOW_IT
            && Carbon::parse($data['date_start'])->diffInDays(Carbon::parse($data['date_end'])) > 90) {
            return back()->withErrors(['date_end' => 'Shadow IT exceptions cannot exceed 90 days.'])->withInput();
        }

        $exception = $this->service->create($data, $user);

        if (! $request->boolean('submit', true)) {
            return redirect()->route('exceptions.show', $exception->id)
                             ->with('success', "Draft {$exception->human_readable_id} saved.");
        }

        try {
            $exception = $this->service->submit($exception, $user);
        } catch (WorkflowException $e) {
            // Keep the draft so the requester can fix it from the detail page
            return redirect()->route('exceptions.show', $exception->id)
                             ->with('error', "Draft {$exception->human_readable_id} saved, but it could not be submitted: {$e->getMessage()}");
        }

        $message = $exception->is_break_glass
            ? "Break-glass {$exception->human_readable_id} activated. A post-hoc security review is required within 24h."
            : "Exception {$exception->human_readable_id} submitted for approval.";

        return redirect()->route('exceptions.show', $exception->id)->with('success', $message);
    }

    /**
     * GET /exceptions/{id} - Exception detail with timeline
     */
    public function show(ExceptionRequest $exception): Response
    {
        $this->authorize('view', $exception);

        /** @var User $user */
        $user = Auth::user();

        $exception->load([
            'requester',
            'asset',
            'vendor',
            'businessUnit',
            'riskAssessment',
            'compensatingControls.owner',
            'compensatingControls.verifiedBy',
            'approvalSteps.approver',
            'approvalSteps.decidedBy',
            'extensionRequests.requestedBy',
            'attachments',
            'auditLogs.actor',
        ]);

        $decidableStepIds = $this->engine->actionableStepsQuery($user)
            ->where('exception_request_id', $exception->id)
            ->pluck('id');

        return Inertia::render('Exceptions/Show', [
            'exception'      => $exception,
            'controlTypes'   => CompensatingControl::TYPES,
            'delegates'      => $decidableStepIds->isEmpty() ? [] : User::where('is_active', true)
                ->whereIn('role', [User::ROLE_MANAGER, User::ROLE_SECURITY_REVIEWER, User::ROLE_ASSET_OWNER, User::ROLE_TENANT_ADMIN])
                ->whereNotIn('id', [$user->id, $exception->requester_id])
                ->orderBy('name')
                ->get(['id', 'name', 'role']),
            'can'            => [
                'submit'             => $user->can('submit', $exception),
                'revoke'             => $user->can('revoke', $exception),
                'close'              => $user->can('close', $exception),
                'addControl'         => $user->can('addControl', $exception),
                'verifyControls'     => $user->can('verifyControls', $exception),
                'reviewBreakGlass'   => $user->can('reviewBreakGlass', $exception),
                'requestExtension'   => $user->can('requestExtension', $exception),
                'decideExtension'    => $user->can('decideExtension', $exception),
                'decideStepIds'      => $decidableStepIds,
            ],
        ]);
    }

    /**
     * POST /exceptions/{id}/submit
     */
    public function submit(ExceptionRequest $exception)
    {
        $this->authorize('submit', $exception);

        $exception = $this->service->submit($exception, Auth::user());

        return redirect()->route('exceptions.show', $exception->id)
                         ->with('success', $exception->is_break_glass
                             ? 'Break-glass activated.'
                             : 'Exception submitted for approval.');
    }

    /**
     * POST /exceptions/{id}/revoke
     */
    public function revoke(Request $request, ExceptionRequest $exception)
    {
        $this->authorize('revoke', $exception);

        $data = $request->validate([
            'reason' => 'required|string|min:20|max:2000',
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
            'closure_evidence' => 'nullable|string|max:10000',
        ]);

        $this->service->close($exception, Auth::user(), $data['closure_evidence'] ?? null);

        return redirect()->route('exceptions.show', $exception->id)
                         ->with('success', 'Exception closed successfully.');
    }

    /**
     * POST /exceptions/{id}/controls
     */
    public function addControl(Request $request, ExceptionRequest $exception)
    {
        $this->authorize('addControl', $exception);

        $data = $request->validate([
            'type'        => ['required', Rule::in(CompensatingControl::TYPES)],
            'description' => 'required|string|min:10|max:2000',
        ]);

        $this->service->addControl($exception, Auth::user(), $data);

        return back()->with('success', 'Compensating control added.');
    }

    /**
     * POST /exceptions/{id}/controls/{control}/verify
     */
    public function verifyControl(ExceptionRequest $exception, CompensatingControl $control)
    {
        abort_unless($control->exception_request_id === $exception->id, 404);
        $this->authorize('verifyControls', $exception);

        $this->service->verifyControl($control, Auth::user());

        return back()->with('success', 'Compensating control verified.');
    }

    /**
     * POST /exceptions/{id}/break-glass-review
     */
    public function reviewBreakGlass(Request $request, ExceptionRequest $exception)
    {
        $this->authorize('reviewBreakGlass', $exception);

        $data = $request->validate([
            'incident' => 'required|boolean',
            'notes'    => 'required|string|min:10|max:5000',
        ]);

        $this->service->reviewBreakGlass($exception, Auth::user(), (bool) $data['incident'], $data['notes']);

        return back()->with('success', 'Break-glass review recorded.');
    }

    /**
     * POST /exceptions/{id}/extensions
     */
    public function requestExtension(Request $request, ExceptionRequest $exception)
    {
        $this->authorize('requestExtension', $exception);

        $data = $request->validate([
            'new_date_end'             => 'required|date|after:today',
            'reason'                   => 'required|string|min:20|max:5000',
            'risk_delta_justification' => 'nullable|string|max:5000',
        ]);

        $this->service->requestExtension($exception, Auth::user(), $data);

        return back()->with('success', 'Extension requested.');
    }

    /**
     * POST /exceptions/{id}/extensions/{extension}/decide
     */
    public function decideExtension(Request $request, ExceptionRequest $exception, ExtensionRequest $extension)
    {
        abort_unless($extension->exception_request_id === $exception->id, 404);
        $this->authorize('decideExtension', $exception);

        $data = $request->validate([
            'decision' => 'required|in:approve,reject',
            'comment'  => 'nullable|string|max:2000|required_if:decision,reject',
        ]);

        $this->service->decideExtension($extension, Auth::user(), $data['decision'], $data['comment'] ?? null);

        return back()->with('success', $data['decision'] === 'approve' ? 'Extension approved.' : 'Extension rejected.');
    }

    // -----------------------------------------------------------------------
    // Dashboard stats helper
    // -----------------------------------------------------------------------

    protected function getDashboardStats(User $user): array
    {
        $base = ExceptionRequest::query()
            ->when($user->isRequester(), fn ($q) => $q->where('requester_id', $user->id));

        return [
            'active'           => (clone $base)->whereIn('state', ['approved', 'expiring_soon', 'extension_requested'])->count(),
            'expiring_soon'    => (clone $base)->where('state', 'expiring_soon')->count(),
            'pending_approval' => (clone $base)->whereIn('state', ['submitted', 'under_review', 'awaiting_approval'])->count(),
            'pending_closure'  => (clone $base)->where('state', 'pending_closure')->count(),
            'critical'         => (clone $base)->where('criticality', 'critical')->whereIn('state', ['approved', 'expiring_soon', 'extension_requested'])->count(),
        ];
    }
}

<?php

namespace App\Http\Controllers;

use App\Exceptions\WorkflowException;
use App\Models\Asset;
use App\Models\Attachment;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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

        // Archived requests are hidden unless explicitly requested
        if ($request->input('state') !== ExceptionRequest::STATE_ARCHIVED) {
            $query->where('state', '!=', ExceptionRequest::STATE_ARCHIVED);
        }
        if ($request->filled('tag')) {
            $query->whereJsonContains('tags', (string) $request->input('tag'));
        }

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
            'filters'    => $request->only(['state', 'type', 'criticality', 'environment', 'search', 'tag']),
            'stats'      => $this->getDashboardStats($user),
        ]);
    }

    /**
     * GET /exceptions/create - Request wizard
     */
    public function create(): Response
    {
        $this->authorize('create', ExceptionRequest::class);
        return Inertia::render('Exceptions/Create', $this->formProps());
    }

    /**
     * GET /exceptions/{id}/edit - Same wizard, prefilled (drafts only)
     */
    public function edit(ExceptionRequest $exception): Response
    {
        $this->authorize('update', $exception);

        return Inertia::render('Exceptions/Create', $this->formProps() + [
            'exception' => $exception->only([
                'id', 'human_readable_id', 'type', 'title', 'business_justification', 'technical_justification',
                'asset_target_id', 'vendor_id', 'business_unit_id', 'environment', 'tags',
            ]) + [
                'date_start' => $exception->date_start->toDateString(),
                'date_end'   => $exception->date_end->toDateString(),
                'controls'   => $exception->compensatingControls()->count(),
            ],
        ]);
    }

    /**
     * PUT /exceptions/{id} - Update a draft (optionally submitting it)
     */
    public function update(Request $request, ExceptionRequest $exception)
    {
        $this->authorize('update', $exception);

        /** @var User $user */
        $user      = Auth::user();
        $exception = $this->service->update($exception, $this->validateExceptionData($request), $user);

        if (! $request->boolean('submit')) {
            return redirect()->route('exceptions.show', $exception->id)->with('success', __('Draft updated.'));
        }

        try {
            $exception = $this->service->submit($exception, $user);
        } catch (WorkflowException $e) {
            return redirect()->route('exceptions.show', $exception->id)
                             ->with('error', __('Draft updated, but it could not be submitted: :reason', ['reason' => $e->getMessage()]));
        }

        return redirect()->route('exceptions.show', $exception->id)->with('success', $exception->is_break_glass
            ? __('Break-glass :id activated. A post-hoc security review is required within 24h.', ['id' => $exception->human_readable_id])
            : __('Exception :id submitted for approval.', ['id' => $exception->human_readable_id]));
    }

    /**
     * DELETE /exceptions/{id} - Delete a draft
     */
    public function destroy(ExceptionRequest $exception)
    {
        $this->authorize('delete', $exception);

        $this->service->delete($exception, Auth::user());

        return redirect()->route('exceptions.index')->with('success', __('Draft :id deleted.', ['id' => $exception->human_readable_id]));
    }

    /**
     * POST /exceptions/{id}/risk-override
     */
    public function overrideRisk(Request $request, ExceptionRequest $exception)
    {
        $this->authorize('overrideRisk', $exception);

        $data = $request->validate([
            'score'         => 'required|integer|min:0|max:100',
            'justification' => 'required|string|min:20|max:2000',
        ]);

        $this->service->overrideRisk($exception, Auth::user(), (int) $data['score'], $data['justification']);

        return back()->with('success', __('Risk score adjusted.'));
    }

    /**
     * POST /exceptions/{id}/attachments
     */
    public function storeAttachment(Request $request, ExceptionRequest $exception)
    {
        $this->authorize('attach', $exception);

        $data = $request->validate([
            'file'       => 'required|file|max:10240|mimes:pdf,png,jpg,jpeg,gif,txt,csv,log,json,doc,docx,xls,xlsx,zip',
            'purpose'    => ['required', Rule::in(Attachment::PURPOSES)],
            'is_private' => 'boolean',
            'control_id' => ['nullable', 'uuid', Rule::exists('compensating_controls', 'id')->where('exception_request_id', $exception->id)],
        ]);

        $this->service->addAttachment($exception, Auth::user(), $request->file('file'), $data);

        return back()->with('success', __('File uploaded.'));
    }

    /**
     * GET /exceptions/{id}/attachments/{attachment}
     */
    public function downloadAttachment(ExceptionRequest $exception, Attachment $attachment)
    {
        abort_unless($attachment->exception_request_id === $exception->id, 404);
        abort_unless(Auth::user()->can('viewAttachment', [$exception, $attachment]), 403);
        abort_unless(Storage::disk('local')->exists($attachment->disk_path), 404);

        return Storage::disk('local')->download($attachment->disk_path, $attachment->filename);
    }

    /**
     * PUT /exceptions/{id}/watchers
     */
    public function updateWatchers(Request $request, ExceptionRequest $exception)
    {
        $this->authorize('manageWatchers', $exception);

        $data = $request->validate([
            'watchers'   => 'present|array|max:20',
            'watchers.*' => ['uuid', Rule::exists('users', 'id')->where('tenant_id', Auth::user()->tenant_id)->whereNull('deleted_at')],
        ]);

        $this->service->updateWatchers($exception, Auth::user(), $data['watchers']);

        return back()->with('success', __('Watchers updated.'));
    }

    /**
     * POST /exceptions/{id}/archive
     */
    public function archive(ExceptionRequest $exception)
    {
        $this->authorize('archive', $exception);
        $this->service->archive($exception, Auth::user());

        return back()->with('success', __('Exception archived.'));
    }

    /**
     * POST /exceptions/{id}/periodic-review
     */
    public function periodicReview(Request $request, ExceptionRequest $exception)
    {
        $this->authorize('periodicReview', $exception);

        $data = $request->validate(['notes' => 'required|string|min:10|max:2000']);
        $this->service->confirmPeriodicReview($exception, Auth::user(), $data['notes']);

        return back()->with('success', __('Periodic review recorded.'));
    }

    protected function formProps(): array
    {
        return [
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
                ExceptionRequest::TYPE_ACCESS_ELEVATION => __('Access Elevation'),
                ExceptionRequest::TYPE_MFA_EXCEPTION    => __('MFA Exception'),
                ExceptionRequest::TYPE_VENDOR_ACCESS    => __('Vendor Access'),
                ExceptionRequest::TYPE_BREAK_GLASS      => __('Break-Glass (Emergency)'),
                ExceptionRequest::TYPE_SOD_EXCEPTION    => __('Segregation of Duties Exception'),
                ExceptionRequest::TYPE_SHADOW_IT        => __('Controlled Shadow IT'),
                ExceptionRequest::TYPE_LEGACY_SYSTEM    => __('Legacy System'),
            ],
        ];
    }

    /**
     * Shared validation for creating and editing a request.
     */
    protected function validateExceptionData(Request $request): array
    {
        $tenantId = Auth::user()->tenant_id;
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
            throw ValidationException::withMessages(['vendor_id' => 'Vendor access exceptions must specify the vendor.']);
        }

        // Shadow IT: enforce max 90 days
        if ($data['type'] === ExceptionRequest::TYPE_SHADOW_IT
            && Carbon::parse($data['date_start'])->diffInDays(Carbon::parse($data['date_end'])) > 90) {
            throw ValidationException::withMessages(['date_end' => 'Shadow IT exceptions cannot exceed 90 days.']);
        }

        return $data;
    }

    /**
     * POST /exceptions - Create a new exception request.
     * With submit=true (the wizard default) it is submitted right away.
     */
    public function store(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();
        $this->authorize('create', ExceptionRequest::class);
        $data = $this->validateExceptionData($request);

        $exception = $this->service->create($data, $user);

        if (! $request->boolean('submit', true)) {
            return redirect()->route('exceptions.show', $exception->id)
                             ->with('success', __('Draft :id saved.', ['id' => $exception->human_readable_id]));
        }

        try {
            $exception = $this->service->submit($exception, $user);
        } catch (WorkflowException $e) {
            // Keep the draft so the requester can fix it from the detail page
            return redirect()->route('exceptions.show', $exception->id)
                             ->with('error', __('Draft :id saved, but it could not be submitted: :reason', ['id' => $exception->human_readable_id, 'reason' => $e->getMessage()]));
        }

        $message = $exception->is_break_glass
            ? __('Break-glass :id activated. A post-hoc security review is required within 24h.', ['id' => $exception->human_readable_id])
            : __('Exception :id submitted for approval.', ['id' => $exception->human_readable_id]);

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
            'attachments.uploader',
            'auditLogs.actor',
            'lastPeriodicReviewer:id,name',
        ]);

        // Hide private attachments from people not allowed to see them
        $exception->setRelation('attachments', $exception->attachments
            ->filter(fn (Attachment $a) => $user->can('viewAttachment', [$exception, $a]))
            ->values());

        $decidableStepIds = $this->engine->actionableStepsQuery($user)
            ->where('exception_request_id', $exception->id)
            ->pluck('id');

        return Inertia::render('Exceptions/Show', [
            'exception'      => $exception,
            'controlTypes'   => CompensatingControl::TYPES,
            'watchers'       => User::whereIn('id', $exception->watchers ?? [])->get(['id', 'name', 'role']),
            'watcherOptions' => $user->can('manageWatchers', $exception)
                ? User::where('is_active', true)->where('id', '!=', $exception->requester_id)->orderBy('name')->get(['id', 'name', 'role'])
                : [],
            'periodicReviewDue' => $exception->isPeriodicReviewDue($exception->tenant->periodic_review_days),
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
                'update'             => $user->can('update', $exception),
                'delete'             => $user->can('delete', $exception),
                'overrideRisk'       => $user->can('overrideRisk', $exception),
                'attach'             => $user->can('attach', $exception),
                'manageWatchers'     => $user->can('manageWatchers', $exception),
                'archive'            => $user->can('archive', $exception),
                'periodicReview'     => $user->can('periodicReview', $exception),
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
                             ? __('Break-glass activated.')
                             : __('Exception submitted for approval.'));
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
                         ->with('success', __('Exception revoked.'));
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
                         ->with('success', __('Exception closed successfully.'));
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

        return back()->with('success', __('Compensating control added.'));
    }

    /**
     * POST /exceptions/{id}/controls/{control}/verify
     */
    public function verifyControl(ExceptionRequest $exception, CompensatingControl $control)
    {
        abort_unless($control->exception_request_id === $exception->id, 404);
        $this->authorize('verifyControls', $exception);

        $this->service->verifyControl($control, Auth::user());

        return back()->with('success', __('Compensating control verified.'));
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

        return back()->with('success', __('Break-glass review recorded.'));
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

        return back()->with('success', __('Extension requested.'));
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

        return back()->with('success', $data['decision'] === 'approve' ? __('Extension approved.') : __('Extension rejected.'));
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

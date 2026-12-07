<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\WorkflowException;
use App\Http\Controllers\Controller;
use App\Models\ApprovalRule;
use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Tenant-configurable approval rules. Rules are evaluated by ascending
 * priority; the first whose conditions all match generates the steps.
 */
class ApprovalRuleController extends Controller
{
    const RISK_LEVELS  = ['low', 'medium', 'high', 'critical'];
    const ENVIRONMENTS = ['prod', 'pre', 'qa', 'dev'];
    const APPROVER_ROLES = [User::ROLE_MANAGER, User::ROLE_SECURITY_REVIEWER, User::ROLE_ASSET_OWNER, User::ROLE_TENANT_ADMIN];

    public function index()
    {
        return Inertia::render('Admin/Rules', [
            'rules'   => ApprovalRule::orderBy('priority')->get(),
            'options' => [
                'riskLevels'   => self::RISK_LEVELS,
                'environments' => self::ENVIRONMENTS,
                'types'        => $this->types(),
                'roles'        => self::APPROVER_ROLES,
                'users'        => User::where('is_active', true)
                    ->whereIn('role', self::APPROVER_ROLES)
                    ->orderBy('name')->get(['id', 'name', 'role']),
            ],
            'maxRules' => Auth::user()->tenant->max_approval_rules,
        ]);
    }

    public function store(Request $request)
    {
        $tenant = Auth::user()->tenant;
        if ($tenant->max_approval_rules && ApprovalRule::count() >= $tenant->max_approval_rules) {
            throw new WorkflowException(__('Your plan allows up to :max approval rules.', ['max' => $tenant->max_approval_rules]));
        }

        $rule = new ApprovalRule([
            'tenant_id'  => $tenant->id,
            'created_by' => Auth::id(),
        ]);
        $rule->fill($this->validated($request))->save();

        $this->audit($rule, 'created', null, $rule->only('name', 'priority', 'is_active', 'conditions', 'steps_config'));

        return back()->with('success', __('Approval rule created.'));
    }

    public function update(Request $request, ApprovalRule $rule)
    {
        $old = $rule->only('name', 'priority', 'is_active', 'conditions', 'steps_config');
        $rule->fill($this->validated($request) + ['updated_by' => Auth::id()])->save();

        $this->audit($rule, 'updated', $old, $rule->only('name', 'priority', 'is_active', 'conditions', 'steps_config'));

        return back()->with('success', __('Approval rule updated.'));
    }

    public function destroy(ApprovalRule $rule)
    {
        $rule->delete(); // soft delete: kept for audit history
        $this->audit($rule, 'deleted', $rule->only('name', 'priority'), null);

        return back()->with('success', __('Approval rule deleted.'));
    }

    protected function validated(Request $request): array
    {
        $tenantId = Auth::user()->tenant_id;

        $data = $request->validate([
            'name'                          => 'required|string|max:255',
            'description'                   => 'nullable|string|max:2000',
            'priority'                      => 'required|integer|min:1|max:1000',
            'is_active'                     => 'boolean',
            'conditions'                    => 'array',
            'conditions.risk_level'         => 'array',
            'conditions.risk_level.*'       => Rule::in(self::RISK_LEVELS),
            'conditions.environment'        => 'array',
            'conditions.environment.*'      => Rule::in(self::ENVIRONMENTS),
            'conditions.type'               => 'array',
            'conditions.type.*'             => Rule::in(array_keys($this->types())),
            'conditions.has_vendor'         => 'nullable|in:yes,no',
            'steps'                         => 'required|array|min:1|max:8',
            'steps.*.approver_type'         => 'required|in:role,dynamic_owner,user',
            'steps.*.role'                  => ['nullable', 'required_if:steps.*.approver_type,role', Rule::in(self::APPROVER_ROLES)],
            'steps.*.approver_id'           => ['nullable', 'required_if:steps.*.approver_type,user', 'uuid',
                                                Rule::exists('users', 'id')->where('tenant_id', $tenantId)->whereNull('deleted_at')],
            'steps.*.timeout_hours'         => 'required|integer|min:1|max:720',
            'steps.*.quorum_required_count' => 'nullable|integer|min:2|max:10',
        ]);

        // Only non-empty conditions are stored; an empty set matches everything
        $conditions = [];
        foreach (['risk_level', 'environment', 'type'] as $key) {
            if (! empty($data['conditions'][$key])) {
                $conditions[$key] = array_values(array_unique($data['conditions'][$key]));
            }
        }
        if (! empty($data['conditions']['has_vendor'])) {
            $conditions['has_vendor'] = $data['conditions']['has_vendor'] === 'yes';
        }

        $steps = array_map(function (array $s) {
            $step = ['approver_type' => $s['approver_type'], 'timeout_hours' => (int) $s['timeout_hours']];
            if ($s['approver_type'] === 'role') {
                $step['role'] = $s['role'];
                if (! empty($s['quorum_required_count'])) {
                    $step['is_quorum'] = true;
                    $step['quorum_required_count'] = (int) $s['quorum_required_count'];
                }
            }
            if ($s['approver_type'] === 'user') {
                $step['approver_id'] = $s['approver_id'];
            }
            return $step;
        }, $data['steps']);

        return [
            'name'         => $data['name'],
            'description'  => $data['description'] ?? null,
            'priority'     => $data['priority'],
            'is_active'    => (bool) ($data['is_active'] ?? false),
            'conditions'   => $conditions,
            'steps_config' => $steps,
        ];
    }

    protected function types(): array
    {
        return [
            ExceptionRequest::TYPE_ACCESS_ELEVATION => 'Access Elevation',
            ExceptionRequest::TYPE_MFA_EXCEPTION    => 'MFA Exception',
            ExceptionRequest::TYPE_VENDOR_ACCESS    => 'Vendor Access',
            ExceptionRequest::TYPE_SOD_EXCEPTION    => 'SoD Exception',
            ExceptionRequest::TYPE_SHADOW_IT        => 'Shadow IT',
            ExceptionRequest::TYPE_LEGACY_SYSTEM    => 'Legacy System',
        ];
    }

    protected function audit(ApprovalRule $rule, string $action, ?array $old, ?array $new): void
    {
        AuditLog::record(
            tenantId:   Auth::user()->tenant_id,
            entityType: 'approval_rule',
            entityId:   $rule->id,
            action:     $action,
            actorId:    Auth::id(),
            oldValue:   $old,
            newValue:   $new,
        );
    }
}

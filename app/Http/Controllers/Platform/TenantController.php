<?php

namespace App\Http\Controllers\Platform;

use App\Exceptions\WorkflowException;
use App\Http\Controllers\Admin\AdminResourceController;
use App\Models\AuditLog;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Platform administration of organizations: plan, limits and suspension.
 * Organizations are created by self-service sign-up, not here.
 */
class TenantController extends AdminResourceController
{
    const PLANS = ['starter', 'business', 'enterprise'];

    protected function resource(): string   { return 'platform.tenants'; }
    protected function entityType(): string { return 'tenant'; }
    protected function title(): string      { return 'Organizations'; }
    protected function singular(): string  { return 'Organization'; }
    protected function newModel(): Model    { return new Tenant(); }

    protected function canCreate(): bool
    {
        return false;
    }

    public function store(Request $request)
    {
        abort(405, 'Organizations are created by signing up.');
    }

    protected function query(): Builder
    {
        return Tenant::query()
            ->withCount(['users', 'exceptionRequests as open_exceptions_count' => fn ($q) => $q
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->whereNotIn('state', ['closed', 'rejected', 'revoked', 'archived', 'expired'])])
            ->orderBy('name');
    }

    protected function columns(): array
    {
        return [
            ['key' => 'name',   'label' => 'Organization'],
            ['key' => 'plan',   'label' => 'Plan', 'type' => 'badge'],
            ['key' => 'users',  'label' => 'Users'],
            ['key' => 'open',   'label' => 'Open exceptions'],
            ['key' => 'rules',  'label' => 'Max rules'],
            ['key' => 'since',  'label' => 'Since'],
            ['key' => 'is_active', 'label' => 'Active', 'type' => 'bool'],
        ];
    }

    protected function fields(): array
    {
        return [
            ['key' => 'name',                  'label' => 'Name', 'type' => 'text', 'required' => true],
            ['key' => 'plan',                  'label' => 'Plan', 'type' => 'select', 'required' => true, 'options' => $this->options(self::PLANS)],
            ['key' => 'max_users',             'label' => 'Max users', 'type' => 'number', 'required' => true],
            ['key' => 'max_active_exceptions', 'label' => 'Max open exceptions', 'type' => 'number', 'required' => true],
            ['key' => 'max_approval_rules',    'label' => 'Max approval rules', 'type' => 'number', 'required' => true],
            ['key' => 'is_active',             'label' => 'Active (users can sign in)', 'type' => 'checkbox'],
        ];
    }

    protected function rules(Request $request, ?Model $model): array
    {
        return [
            'name'                  => 'required|string|max:255',
            'plan'                  => ['required', Rule::in(self::PLANS)],
            'max_users'             => 'required|integer|min:1|max:100000',
            'max_active_exceptions' => 'required|integer|min:1|max:1000000',
            'max_approval_rules'    => 'required|integer|min:1|max:1000',
            'is_active'             => 'boolean',
        ];
    }

    protected function guard(Request $request, ?Model $model, array $data): void
    {
        if ($model && $model->getKey() === Auth::user()->tenant_id && ! ($data['is_active'] ?? false)) {
            throw new WorkflowException(__('You cannot suspend the platform organization.'));
        }
    }

    protected function fill(Model $model, array $data): void
    {
        $data['is_active'] = (bool) ($data['is_active'] ?? false);
        $model->fill($data);
    }

    /** Changes are written to the affected organization's own audit chain */
    protected function audit(Model $model, string $action, ?array $old, ?array $new): void
    {
        AuditLog::record(
            tenantId:   $model->getKey(),
            entityType: 'tenant',
            entityId:   $model->getKey(),
            action:     $action === 'updated' ? 'platform_updated' : $action,
            actorId:    Auth::id(),
            oldValue:   $old,
            newValue:   $new,
        );
    }

    protected function display(Model $model): array
    {
        return [
            'name'      => $model->name,
            'plan'      => $model->plan,
            'users'     => "{$model->users_count} / {$model->max_users}",
            'open'      => "{$model->open_exceptions_count} / {$model->max_active_exceptions}",
            'rules'     => $model->max_approval_rules,
            'since'     => $model->created_at?->toDateString(),
            'is_active' => (bool) $model->is_active,
        ];
    }

    protected function values(Model $model): array
    {
        return $model->only(['name', 'plan', 'max_users', 'max_active_exceptions', 'max_approval_rules']) + [
            'is_active' => (bool) $model->is_active,
        ];
    }
}

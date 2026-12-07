<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\WorkflowException;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends AdminResourceController
{
    const ROLES = [
        User::ROLE_REQUESTER, User::ROLE_MANAGER, User::ROLE_SECURITY_REVIEWER,
        User::ROLE_ASSET_OWNER, User::ROLE_AUDITOR, User::ROLE_TENANT_ADMIN,
    ];

    protected function resource(): string   { return 'admin.users'; }
    protected function entityType(): string { return 'user'; }
    protected function title(): string      { return 'Users'; }
    protected function singular(): string   { return 'User'; }
    protected function newModel(): Model    { return new User(['tenant_id' => Auth::user()->tenant_id]); }

    protected function query(): Builder
    {
        return User::with('manager')->orderBy('name');
    }

    protected function columns(): array
    {
        return [
            ['key' => 'name',       'label' => 'Name'],
            ['key' => 'email',      'label' => 'Email'],
            ['key' => 'role',       'label' => 'Role', 'type' => 'badge'],
            ['key' => 'department', 'label' => 'Department'],
            ['key' => 'manager',    'label' => 'Manager'],
            ['key' => 'last_login', 'label' => 'Last sign-in'],
            ['key' => 'is_active',  'label' => 'Active', 'type' => 'bool'],
        ];
    }

    protected function fields(): array
    {
        return [
            ['key' => 'name',       'label' => 'Name',       'type' => 'text',  'required' => true],
            ['key' => 'email',      'label' => 'Email',      'type' => 'email', 'required' => true],
            ['key' => 'role',       'label' => 'Role',       'type' => 'select', 'required' => true, 'options' => $this->options(self::ROLES)],
            ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
            ['key' => 'manager_id', 'label' => 'Manager',    'type' => 'select', 'options' => $this->userOptions([User::ROLE_MANAGER, User::ROLE_TENANT_ADMIN]),
                'help' => 'Used as first approver when no rule matches.'],
            ['key' => 'external_id', 'label' => 'External ID (SSO / LDAP)', 'type' => 'text',
                'help' => 'Identifier in your directory, used to match accounts in integrations.'],
            ['key' => 'password',   'label' => 'Password',   'type' => 'password',
                'help' => 'Required for new users (min. 8 characters). Leave empty to keep the current one.'],
            ['key' => 'is_active',  'label' => 'Active (can sign in)', 'type' => 'checkbox'],
        ];
    }

    protected function rules(Request $request, ?Model $model): array
    {
        $tenantId = Auth::user()->tenant_id;

        return [
            'name'       => 'required|string|max:255',
            // Email is the login identifier: unique across all organizations
            'email'      => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')->ignore($model?->getKey())],
            'role'       => ['required', Rule::in(self::ROLES)],
            'department' => 'nullable|string|max:255',
            'external_id'=> ['nullable', 'string', 'max:255', Rule::unique('users', 'external_id')->where('tenant_id', $tenantId)->ignore($model?->getKey())],
            'manager_id' => ['nullable', 'uuid', Rule::exists('users', 'id')->where('tenant_id', $tenantId)->whereNull('deleted_at')],
            'password'   => [$model ? 'nullable' : 'required', Password::min(8)],
            'is_active'  => 'boolean',
        ];
    }

    protected function guard(Request $request, ?Model $model, array $data): void
    {
        /** @var User $actor */
        $actor = Auth::user();

        if (! $model) {
            $tenant = $actor->tenant;
            if ($tenant->max_users && User::count() >= $tenant->max_users) {
                throw new WorkflowException(__('Your plan allows up to :max users.', ['max' => $tenant->max_users]));
            }
            return;
        }

        if (($data['manager_id'] ?? null) === $model->getKey()) {
            throw new WorkflowException(__('A user cannot be their own manager.'));
        }

        $losesAdmin = $model->role === User::ROLE_TENANT_ADMIN
            && ($data['role'] !== User::ROLE_TENANT_ADMIN || ! ($data['is_active'] ?? true));

        if ($model->getKey() === $actor->id && ($losesAdmin || ! ($data['is_active'] ?? true))) {
            throw new WorkflowException(__('You cannot deactivate yourself or remove your own administrator role.'));
        }

        if ($losesAdmin && User::where('role', User::ROLE_TENANT_ADMIN)->where('is_active', true)->count() <= 1) {
            throw new WorkflowException(__('The organization must keep at least one active administrator.'));
        }
    }

    protected function fill(Model $model, array $data): void
    {
        if (empty($data['password'])) {
            unset($data['password']); // keep the current password
        }
        $data['is_active'] = (bool) ($data['is_active'] ?? false);

        $model->fill($data);
        if (! $model->exists) {
            $model->email_verified_at = now(); // created by an administrator
        }
    }

    protected function display(Model $model): array
    {
        return [
            'name'       => $model->name,
            'email'      => $model->email,
            'role'       => str_replace('_', ' ', $model->role),
            'department' => $model->department,
            'manager'    => $model->manager?->name,
            'last_login' => $model->last_login_at?->diffForHumans() ?? 'never',
            'is_active'  => (bool) $model->is_active,
        ];
    }

    protected function values(Model $model): array
    {
        return [
            'name'       => $model->name,
            'email'      => $model->email,
            'role'       => $model->role,
            'department' => $model->department,
            'manager_id' => $model->manager_id,
            'external_id'=> $model->external_id,
            'password'   => '',
            'is_active'  => (bool) $model->is_active,
        ];
    }
}

<?php

namespace App\Services;

use App\Models\ApprovalRule;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates a new organization (tenant) with its first administrator and the
 * default MVP approval rules. Used by self-service registration and seeding.
 */
class TenantProvisioner
{
    public function provision(string $organization, array $adminAttributes): User
    {
        return DB::transaction(function () use ($organization, $adminAttributes) {
            $tenant = Tenant::create([
                'name'         => $organization,
                'slug'         => $this->uniqueSlug($organization),
                'plan'         => 'starter',
                'is_active'    => true,
                'onboarded_at' => now(),
            ]);

            $admin = User::create(array_merge([
                'role'      => User::ROLE_TENANT_ADMIN,
                'is_active' => true,
            ], $adminAttributes, ['tenant_id' => $tenant->id]));

            $this->createDefaultApprovalRules($tenant, $admin);

            return $admin;
        });
    }

    public function createDefaultApprovalRules(Tenant $tenant, User $createdBy): void
    {
        $rules = [
            [
                'name'         => 'Low Risk Non-Production',
                'priority'     => 10,
                'conditions'   => ['risk_level' => 'low', 'environment' => ['dev', 'qa', 'pre']],
                'steps_config' => [
                    ['approver_type' => 'role', 'role' => User::ROLE_MANAGER, 'timeout_hours' => 24],
                ],
            ],
            [
                'name'         => 'Medium Risk Standard',
                'priority'     => 20,
                'conditions'   => ['risk_level' => 'medium'],
                'steps_config' => [
                    ['approver_type' => 'role', 'role' => User::ROLE_MANAGER,           'timeout_hours' => 24],
                    ['approver_type' => 'role', 'role' => User::ROLE_SECURITY_REVIEWER, 'timeout_hours' => 48],
                ],
            ],
            [
                'name'         => 'High Risk Multi-Step',
                'priority'     => 30,
                'conditions'   => ['risk_level' => 'high'],
                'steps_config' => [
                    ['approver_type' => 'role',          'role' => User::ROLE_MANAGER,           'timeout_hours' => 24],
                    ['approver_type' => 'dynamic_owner', 'timeout_hours' => 24],
                    ['approver_type' => 'role',          'role' => User::ROLE_SECURITY_REVIEWER, 'timeout_hours' => 48],
                ],
            ],
            [
                'name'         => 'Critical Risk Full Board',
                'priority'     => 40,
                'conditions'   => ['risk_level' => 'critical'],
                'steps_config' => [
                    ['approver_type' => 'role',          'role' => User::ROLE_MANAGER,           'timeout_hours' => 12],
                    ['approver_type' => 'dynamic_owner', 'timeout_hours' => 12],
                    // Two different security reviewers (topped up with admins if needed)
                    ['approver_type' => 'role',          'role' => User::ROLE_SECURITY_REVIEWER, 'timeout_hours' => 24, 'is_quorum' => true, 'quorum_required_count' => 2],
                    ['approver_type' => 'role',          'role' => User::ROLE_TENANT_ADMIN,      'timeout_hours' => 24],
                ],
            ],
        ];

        foreach ($rules as $rule) {
            ApprovalRule::create($rule + [
                'tenant_id'  => $tenant->id,
                'is_active'  => true,
                'created_by' => $createdBy->id,
            ]);
        }
    }

    protected function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'org';
        $slug = $base;
        while (Tenant::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base . '-' . Str::lower(Str::random(5));
        }

        return $slug;
    }
}

<?php

namespace Database\Seeders;

use App\Models\ApprovalRule;
use App\Models\Asset;
use App\Models\BusinessUnit;
use App\Models\ExceptionRequest;
use App\Models\RiskAssessment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vendor;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // ── Tenant demo ───────────────────────────────────────────────────
        $tenant = Tenant::create([
            'name'                   => 'Acme Corp (Demo)',
            'slug'                   => 'acme-demo',
            'domain'                 => 'acme.aec.local',
            'plan'                   => 'business',
            'max_active_exceptions'  => 200,
            'max_users'              => 100,
            'max_approval_rules'     => 20,
            'max_extensions_default' => 2,
            'data_retention_years'   => 5,
            'periodic_review_days'   => 30,
            'is_active'              => true,
            'timezone'               => 'Europe/Madrid',
            'onboarded_at'           => now(),
        ]);

        // ── Users ─────────────────────────────────────────────────────────
        $admin = User::create([
            'tenant_id'  => $tenant->id,
            'name'       => 'Admin User',
            'email'      => 'admin@acme.local',
            'password'   => Hash::make('password'),
            'role'       => 'tenant_admin',
            'department' => 'IT',
            'is_active'  => true,
        ]);

        $manager = User::create([
            'tenant_id'  => $tenant->id,
            'name'       => 'Maria García',
            'email'      => 'manager@acme.local',
            'password'   => Hash::make('password'),
            'role'       => 'manager',
            'department' => 'Engineering',
            'is_active'  => true,
        ]);

        $security = User::create([
            'tenant_id'  => $tenant->id,
            'name'       => 'Carlos Ruiz',
            'email'      => 'security@acme.local',
            'password'   => Hash::make('password'),
            'role'       => 'security_reviewer',
            'department' => 'Information Security',
            'is_active'  => true,
        ]);

        $auditor = User::create([
            'tenant_id'  => $tenant->id,
            'name'       => 'Laura Sánchez',
            'email'      => 'auditor@acme.local',
            'password'   => Hash::make('password'),
            'role'       => 'auditor',
            'department' => 'Compliance',
            'is_active'  => true,
        ]);

        $requester = User::create([
            'tenant_id'  => $tenant->id,
            'name'       => 'Pedro Martínez',
            'email'      => 'requester@acme.local',
            'password'   => Hash::make('password'),
            'role'       => 'requester',
            'department' => 'DevOps',
            'manager_id' => $manager->id,
            'is_active'  => true,
        ]);

        $assetOwner = User::create([
            'tenant_id'  => $tenant->id,
            'name'       => 'Ana López',
            'email'      => 'assetowner@acme.local',
            'password'   => Hash::make('password'),
            'role'       => 'asset_owner',
            'department' => 'Infrastructure',
            'is_active'  => true,
        ]);

        // ── Business Units ────────────────────────────────────────────────
        $buEng = BusinessUnit::create(['tenant_id' => $tenant->id, 'name' => 'Engineering', 'code' => 'ENG']);
        $buSec = BusinessUnit::create(['tenant_id' => $tenant->id, 'name' => 'Security & Compliance', 'code' => 'SEC']);

        // ── Assets ───────────────────────────────────────────────────────
        $dbProd = Asset::create([
            'tenant_id'   => $tenant->id,
            'type'        => 'database',
            'name'        => 'PostgreSQL Production DB',
            'description' => 'Primary production database. Contains customer PII and financial records.',
            'owner_id'    => $assetOwner->id,
            'criticality' => 'critical',
            'environment' => 'prod',
            'external_id' => 'DB-PROD-001',
            'attributes'  => ['data_classification' => 'pii', 'engine' => 'postgresql', 'host' => 'db-prod-01'],
        ]);

        $appProd = Asset::create([
            'tenant_id'   => $tenant->id,
            'type'        => 'application',
            'name'        => 'Customer Portal API',
            'description' => 'REST API serving the customer-facing portal.',
            'owner_id'    => $assetOwner->id,
            'criticality' => 'high',
            'environment' => 'prod',
            'attributes'  => ['data_classification' => 'confidential', 'stack' => 'laravel'],
        ]);

        // ── Vendors ───────────────────────────────────────────────────────
        $vendor = Vendor::create([
            'tenant_id'     => $tenant->id,
            'name'          => 'TechSupport SL',
            'contact_email' => 'contact@techsupport.es',
            'nda_status'    => 'signed',
            'nda_expiry_date' => Carbon::now()->addYear(),
            'is_active'     => true,
        ]);

        // ── Approval Rules ────────────────────────────────────────────────
        // Rule 1: Low risk, non-prod → Manager only
        ApprovalRule::create([
            'tenant_id'   => $tenant->id,
            'name'        => 'Low Risk Non-Production',
            'priority'    => 10,
            'is_active'   => true,
            'conditions'  => ['risk_level' => 'low', 'environment' => ['dev', 'qa', 'pre']],
            'steps_config'=> [
                ['approver_type' => 'role', 'role' => 'manager', 'timeout_hours' => 24],
            ],
            'created_by'  => $admin->id,
        ]);

        // Rule 2: Medium risk → Manager + Security
        ApprovalRule::create([
            'tenant_id'   => $tenant->id,
            'name'        => 'Medium Risk Standard',
            'priority'    => 20,
            'is_active'   => true,
            'conditions'  => ['risk_level' => 'medium'],
            'steps_config'=> [
                ['approver_type' => 'role', 'role' => 'manager',           'timeout_hours' => 24],
                ['approver_type' => 'role', 'role' => 'security_reviewer', 'timeout_hours' => 48],
            ],
            'created_by'  => $admin->id,
        ]);

        // Rule 3: High risk → Manager + Security + Asset Owner
        ApprovalRule::create([
            'tenant_id'   => $tenant->id,
            'name'        => 'High Risk Multi-Step',
            'priority'    => 30,
            'is_active'   => true,
            'conditions'  => ['risk_level' => 'high'],
            'steps_config'=> [
                ['approver_type' => 'role',          'role' => 'manager',           'timeout_hours' => 24],
                ['approver_type' => 'dynamic_owner', 'timeout_hours' => 24],
                ['approver_type' => 'role',          'role' => 'security_reviewer', 'timeout_hours' => 48],
            ],
            'created_by'  => $admin->id,
        ]);

        // Rule 4: Critical → same as High + Quorum in security step
        ApprovalRule::create([
            'tenant_id'   => $tenant->id,
            'name'        => 'Critical Risk Full Board',
            'priority'    => 40,
            'is_active'   => true,
            'conditions'  => ['risk_level' => 'critical'],
            'steps_config'=> [
                ['approver_type' => 'role',          'role' => 'manager',           'timeout_hours' => 12],
                ['approver_type' => 'dynamic_owner', 'timeout_hours' => 12],
                ['approver_type' => 'role',          'role' => 'security_reviewer', 'timeout_hours' => 24, 'is_quorum' => true, 'quorum_required_count' => 2],
                ['approver_type' => 'role',          'role' => 'tenant_admin',      'timeout_hours' => 24],
            ],
            'created_by'  => $admin->id,
        ]);

        // ── Sample ExceptionRequest (active, approved) ─────────────────────
        app()->instance('current.tenant.id', $tenant->id);

        $exc1 = ExceptionRequest::create([
            'tenant_id'              => $tenant->id,
            'human_readable_id'      => 'AEC-2024-00001',
            'type'                   => 'access_elevation',
            'title'                  => 'Temporary DBA access on production DB for incident investigation',
            'business_justification' => 'Production DB experiencing intermittent query timeouts affecting checkout flow. DBA access required to analyse slow query logs and index fragmentation. Normal access path (JIRA ticket + DBA team scheduling) would take 72h; incident requires 4h resolution window.',
            'technical_justification'=> 'Need EXPLAIN ANALYZE rights and pg_stat_statements view access. No write access required.',
            'requester_id'           => $requester->id,
            'asset_target_id'        => $dbProd->id,
            'risk_score'             => 65,
            'criticality'            => 'high',
            'environment'            => 'prod',
            'date_start'             => Carbon::today(),
            'date_end'               => Carbon::today()->addDays(3),
            'duration_days'          => 3,
            'max_extensions'         => 2,
            'extensions_used'        => 0,
            'compensating_controls_required' => true,
            'compensating_controls_met'      => true,
            'state'                  => 'approved',
            'submitted_at'           => Carbon::now()->subHours(6),
            'approved_at'            => Carbon::now()->subHours(2),
            'origin'                 => 'manual',
        ]);

        RiskAssessment::create([
            'exception_request_id'   => $exc1->id,
            'privilege_type_score'   => 20,
            'environment_score'      => 25,
            'data_sensitivity_score' => 15,
            'duration_score'         => 0,
            'vendor_score'           => 0,
            'total_score'            => 60,
            'risk_level'             => 'high',
        ]);

        // Sample exception expiring soon
        ExceptionRequest::create([
            'tenant_id'              => $tenant->id,
            'human_readable_id'      => 'AEC-2024-00002',
            'type'                   => 'vendor_access',
            'title'                  => 'TechSupport SL access for firewall maintenance',
            'business_justification' => 'Quarterly firewall rule review and patching. Vendor requires VPN and SSH access to perimeter routers for scheduled maintenance window this weekend. Standard access cannot be provisioned without exception due to PAM policy restrictions on external accounts.',
            'requester_id'           => $manager->id,
            'asset_target_id'        => $appProd->id,
            'vendor_id'              => $vendor->id,
            'risk_score'             => 45,
            'criticality'            => 'medium',
            'environment'            => 'prod',
            'date_start'             => Carbon::today()->subDays(25),
            'date_end'               => Carbon::today()->addDays(5),
            'duration_days'          => 30,
            'max_extensions'         => 1,
            'extensions_used'        => 0,
            'compensating_controls_required' => false,
            'compensating_controls_met'      => false,
            'state'                  => 'expiring_soon',
            'submitted_at'           => Carbon::now()->subDays(25),
            'approved_at'            => Carbon::now()->subDays(24),
            'origin'                 => 'manual',
        ]);

        // Sample pending approval
        ExceptionRequest::create([
            'tenant_id'              => $tenant->id,
            'human_readable_id'      => 'AEC-2024-00003',
            'type'                   => 'mfa_exception',
            'title'                  => 'MFA bypass for CI/CD service account (pipeline-deploy)',
            'business_justification' => 'CI/CD service account pipeline-deploy requires temporary MFA exemption for automated deployment pipeline. MFA prompt is blocking unattended deployments in the release pipeline. Compensating control: account restricted to single IP range, all actions logged.',
            'requester_id'           => $requester->id,
            'risk_score'             => 35,
            'criticality'            => 'medium',
            'environment'            => 'prod',
            'date_start'             => Carbon::today(),
            'date_end'               => Carbon::today()->addDays(14),
            'duration_days'          => 14,
            'max_extensions'         => 2,
            'extensions_used'        => 0,
            'compensating_controls_required' => true,
            'compensating_controls_met'      => false,
            'state'                  => 'awaiting_approval',
            'submitted_at'           => Carbon::now()->subHours(3),
            'origin'                 => 'manual',
        ]);

        echo "\n✅ AEC Demo tenant seeded successfully.\n";
        echo "   Tenant: {$tenant->name}\n";
        echo "   Users:\n";
        echo "     admin@acme.local        (Tenant Admin)\n";
        echo "     manager@acme.local      (Manager)\n";
        echo "     security@acme.local     (Security Reviewer)\n";
        echo "     auditor@acme.local      (Auditor)\n";
        echo "     requester@acme.local    (Requester)\n";
        echo "     assetowner@acme.local   (Asset Owner)\n";
        echo "   Password for all: password\n";
    }
}

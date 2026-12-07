<?php

namespace Database\Seeders;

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
            'locale'                 => 'es',
            'timezone'               => 'Europe/Madrid',
            'periodic_review_days'   => 30,
            'is_active'              => true,
            'timezone'               => 'Europe/Madrid',
            'onboarded_at'           => now(),
        ]);

        // ── Users ─────────────────────────────────────────────────────────
        $admin = User::create([
            'tenant_id'  => $tenant->id,
            'name'       => 'Administrador',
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
            'department' => 'Ingeniería',
            'is_active'  => true,
        ]);

        $security = User::create([
            'tenant_id'  => $tenant->id,
            'name'       => 'Carlos Ruiz',
            'email'      => 'security@acme.local',
            'password'   => Hash::make('password'),
            'role'       => 'security_reviewer',
            'department' => 'Seguridad de la información',
            'is_active'  => true,
        ]);

        User::create([
            'tenant_id'  => $tenant->id,
            'name'       => 'Elena Torres',
            'email'      => 'security2@acme.local',
            'password'   => Hash::make('password'),
            'role'       => 'security_reviewer',
            'department' => 'Seguridad de la información',
            'is_active'  => true,
        ]);
        $auditor = User::create([
            'tenant_id'  => $tenant->id,
            'name'       => 'Laura Sánchez',
            'email'      => 'auditor@acme.local',
            'password'   => Hash::make('password'),
            'role'       => 'auditor',
            'department' => 'Cumplimiento',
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
            'department' => 'Infraestructura',
            'is_active'  => true,
        ]);

        // ── Business Units ────────────────────────────────────────────────
        $buEng = BusinessUnit::create(['tenant_id' => $tenant->id, 'name' => 'Ingeniería', 'code' => 'ENG']);
        $buSec = BusinessUnit::create(['tenant_id' => $tenant->id, 'name' => 'Seguridad y Cumplimiento', 'code' => 'SEC']);

        // ── Assets ───────────────────────────────────────────────────────
        $dbProd = Asset::create([
            'tenant_id'   => $tenant->id,
            'type'        => 'database',
            'name'        => 'Base de datos PostgreSQL de producción',
            'description' => 'Base de datos principal de producción. Contiene datos personales de clientes y registros financieros.',
            'owner_id'    => $assetOwner->id,
            'criticality' => 'critical',
            'environment' => 'prod',
            'external_id' => 'DB-PROD-001',
            'attributes'  => ['data_classification' => 'pii', 'engine' => 'postgresql', 'host' => 'db-prod-01'],
        ]);

        $appProd = Asset::create([
            'tenant_id'   => $tenant->id,
            'type'        => 'application',
            'name'        => 'API del portal de clientes',
            'description' => 'API REST que da servicio al portal de clientes.',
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
        app(\App\Services\TenantProvisioner::class)->createDefaultApprovalRules($tenant, $admin);

        // ── Sample ExceptionRequest (active, approved) ─────────────────────
        app()->instance('current.tenant.id', $tenant->id);

        $exc1 = ExceptionRequest::create([
            'tenant_id'              => $tenant->id,
            'human_readable_id'      => 'AEC-2024-00001',
            'type'                   => 'access_elevation',
            'title'                  => 'Acceso DBA temporal a la BD de producción para investigar una incidencia',
            'business_justification' => 'La BD de producción sufre timeouts intermitentes en consultas que afectan al proceso de pago. Se necesita acceso DBA para analizar el log de consultas lentas y la fragmentación de índices. El circuito normal (ticket de JIRA + agenda del equipo DBA) tardaría 72 h; la incidencia exige resolverla en 4 h.',
            'technical_justification'=> 'Se necesitan permisos de EXPLAIN ANALYZE y acceso a la vista pg_stat_statements. No hace falta acceso de escritura.',
            'requester_id'           => $requester->id,
            'asset_target_id'        => $dbProd->id,
            'risk_score'             => 60,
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

        $exc1->compensatingControls()->create([
            'type'        => 'monitoring',
            'description' => 'Sesión DBA grabada en la bóveda PAM y revisada por el responsable de la BD.',
            'owner_id'    => $requester->id,
            'status'      => 'verified',
            'verified_at' => Carbon::now()->subHours(3),
            'verified_by' => $security->id,
        ]);

        // Sample exception expiring soon
        $exc2 = ExceptionRequest::create([
            'tenant_id'              => $tenant->id,
            'human_readable_id'      => 'AEC-2024-00002',
            'type'                   => 'vendor_access',
            'title'                  => 'Acceso de TechSupport SL para mantenimiento del cortafuegos',
            'business_justification' => 'Revisión trimestral de reglas y parcheo del cortafuegos. El proveedor necesita acceso VPN y SSH a los routers perimetrales para la ventana de mantenimiento de este fin de semana. El acceso estándar no se puede conceder sin excepción por las restricciones de la política PAM sobre cuentas externas.',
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
        $exc3 = ExceptionRequest::create([
            'tenant_id'              => $tenant->id,
            'human_readable_id'      => 'AEC-2024-00003',
            'type'                   => 'mfa_exception',
            'title'                  => 'Exención de MFA para la cuenta de servicio de CI/CD (pipeline-deploy)',
            'business_justification' => 'La cuenta de servicio pipeline-deploy necesita una exención temporal de MFA para el pipeline de despliegue automático. La solicitud de MFA bloquea los despliegues desatendidos del pipeline de release. Control compensatorio: cuenta restringida a un único rango de IP y todas las acciones registradas.',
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

        $exc3->compensatingControls()->create([
            'type'        => 'access_restriction',
            'description' => 'Cuenta de servicio restringida al rango de IP de los runners de CI (10.20.0.0/24).',
            'owner_id'    => $requester->id,
            'status'      => 'planned',
        ]);
        $exc3->load('asset', 'requester');
        app(\App\Services\ApprovalEngine::class)->generateSteps($exc3);

        RiskAssessment::create([
            'exception_request_id'   => $exc2->id,
            'privilege_type_score'   => 15,
            'environment_score'      => 25,
            'data_sensitivity_score' => 0,
            'duration_score'         => 5,
            'vendor_score'           => 0,
            'total_score'            => 45,
            'risk_level'             => 'medium',
        ]);
        RiskAssessment::create([
            'exception_request_id'   => $exc3->id,
            'privilege_type_score'   => 15,
            'environment_score'      => 25,
            'data_sensitivity_score' => 0,
            'duration_score'         => 5,
            'vendor_score'           => 0,
            'total_score'            => 35,
            'risk_level'             => 'medium',
        ]);

        // Approved samples get a completed approval history
        $deciders = [
            'manager' => $manager, 'security_reviewer' => $security,
            'asset_owner' => $assetOwner, 'tenant_admin' => $admin,
        ];
        foreach ([$exc1, $exc2] as $exc) {
            $exc->load('asset', 'requester');
            app(\App\Services\ApprovalEngine::class)->generateSteps($exc);
            foreach ($exc->approvalSteps()->orderBy('step_order')->get() as $i => $step) {
                $decider = $deciders[$step->group_id] ?? $admin;
                if ($decider->id === $exc->requester_id) {
                    $decider = $admin;
                }
                $step->update([
                    'state'      => 'approved',
                    'decided_by' => $decider->id,
                    'decided_at' => $exc->submitted_at->copy()->addHours($i + 1),
                    'comment'    => 'Aprobado (datos de demostración).',
                ]);
            }
        }

        // Initial audit trail for the sample data (keeps the hash chain valid)
        foreach ([$exc1, $exc2, $exc3] as $exc) {
            \App\Models\AuditLog::record(
                tenantId:   $tenant->id,
                entityType: 'exception_request',
                entityId:   $exc->id,
                action:     'created',
                actorId:    $exc->requester_id,
                newValue:   ['state' => $exc->state, 'source' => 'seed'],
            );
        }

        echo "\n✅ AEC Demo tenant seeded successfully.\n";
        echo "   Tenant: {$tenant->name}\n";
        echo "   Users:\n";
        echo "     admin@acme.local        (Tenant Admin)\n";
        echo "     manager@acme.local      (Manager)\n";
        echo "     security@acme.local     (Security Reviewer)\n";
        echo "     security2@acme.local    (Security Reviewer, 2nd for quorum)\n";
        echo "     auditor@acme.local      (Auditor)\n";
        echo "     requester@acme.local    (Requester)\n";
        echo "     assetowner@acme.local   (Asset Owner)\n";
        echo "   Password for all: password\n";
    }
}

<?php

namespace Tests\Feature;

use App\Models\ApprovalRule;
use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdministrationTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create(['max_users' => 5, 'max_approval_rules' => 2]);
        $this->admin  = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
    }

    public function test_only_tenant_admins_can_access_administration(): void
    {
        $manager = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'manager']);

        foreach (['users', 'assets', 'vendors', 'business-units', 'rules'] as $section) {
            $this->actingAs($this->admin)->get("/admin/{$section}")->assertOk();
            $this->actingAs($manager)->get("/admin/{$section}")->assertForbidden();
        }
        $this->actingAs($manager)->post('/admin/users', [])->assertForbidden();
    }

    public function test_admin_creates_a_user_who_can_then_sign_in(): void
    {
        $this->actingAs($this->admin)->post('/admin/users', [
            'name'      => 'New Approver',
            'email'     => 'approver@org.test',
            'role'      => 'manager',
            'password'  => 'secret-pass',
            'is_active' => true,
        ])->assertSessionHas('success');

        $user = User::where('email', 'approver@org.test')->firstOrFail();
        $this->assertSame($this->tenant->id, $user->tenant_id);
        $this->assertSame('manager', $user->role);
        $this->assertNotSame('secret-pass', $user->password); // hashed

        $log = AuditLog::allTenants()->where('entity_type', 'user')->where('action', 'created')->firstOrFail();
        $this->assertArrayNotHasKey('password', $log->new_value);

        auth()->logout();
        $this->post('/login', ['email' => 'approver@org.test', 'password' => 'secret-pass']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_admin_cannot_lock_the_organization_out(): void
    {
        // Cannot deactivate or demote themselves
        $this->actingAs($this->admin)->put("/admin/users/{$this->admin->id}", [
            'name' => $this->admin->name, 'email' => $this->admin->email, 'role' => 'manager', 'is_active' => true,
        ])->assertSessionHas('error');
        $this->assertSame('tenant_admin', $this->admin->fresh()->role);

        // Another admin can be demoted while at least one active admin remains
        $other = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $this->actingAs($this->admin)->put("/admin/users/{$other->id}", [
            'name' => $other->name, 'email' => $other->email, 'role' => 'auditor', 'is_active' => true,
        ])->assertSessionHas('success'); // allowed: $this->admin remains
        $this->assertSame('auditor', $other->fresh()->role);
    }

    public function test_user_limit_of_the_plan_is_enforced(): void
    {
        User::factory()->count(4)->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->admin)->post('/admin/users', [
            'name' => 'One too many', 'email' => 'extra@org.test', 'role' => 'requester', 'password' => 'secret-pass',
        ])->assertSessionHas('error');

        $this->assertDatabaseMissing('users', ['email' => 'extra@org.test']);
    }

    public function test_admin_cannot_touch_another_organization(): void
    {
        $foreignTenant = Tenant::factory()->create();
        $foreignUser   = User::factory()->create(['tenant_id' => $foreignTenant->id, 'role' => 'manager']);

        $this->actingAs($this->admin)->put("/admin/users/{$foreignUser->id}", [
            'name' => 'Hacked', 'email' => $foreignUser->email, 'role' => 'tenant_admin', 'is_active' => true,
        ])->assertNotFound();
        $this->assertSame('manager', $foreignUser->fresh()->role);

        // Cannot pick a manager from another organization
        $this->actingAs($this->admin)->post('/admin/users', [
            'name' => 'X', 'email' => 'x@org.test', 'role' => 'requester', 'password' => 'secret-pass', 'manager_id' => $foreignUser->id,
        ])->assertSessionHasErrors('manager_id');
    }

    public function test_assets_and_vendors_can_be_managed_and_feed_the_wizard(): void
    {
        $this->actingAs($this->admin)->post('/admin/assets', [
            'name' => 'Payroll DB', 'type' => 'database', 'environment' => 'prod', 'criticality' => 'critical',
            'data_classification' => 'financial', 'owner_id' => $this->admin->id, 'is_active' => true,
        ])->assertSessionHas('success');
        $this->actingAs($this->admin)->post('/admin/vendors', [
            'name' => 'Contoso', 'contact_email' => 'ops@contoso.test', 'nda_status' => 'signed', 'is_active' => true,
        ])->assertSessionHas('success');

        $asset = Asset::firstOrFail();
        $this->assertSame('financial', $asset->getAttribute('attributes')['data_classification']);

        $this->actingAs($this->admin)->get('/exceptions/create')
             ->assertInertia(fn (Assert $page) => $page
                 ->has('assets', 1)
                 ->where('assets.0.data_classification', 'financial')
                 ->has('vendors', 1));

        // Deactivated vendors disappear from the wizard
        $vendor = Vendor::firstOrFail();
        $this->actingAs($this->admin)->put("/admin/vendors/{$vendor->id}", ['name' => 'Contoso', 'is_active' => false]);
        $this->actingAs($this->admin)->get('/exceptions/create')
             ->assertInertia(fn (Assert $page) => $page->has('vendors', 0));
    }

    public function test_approval_rules_can_be_created_edited_and_deleted(): void
    {
        $this->actingAs($this->admin)->post('/admin/rules', [
            'name'       => 'Prod vendors',
            'priority'   => 5,
            'is_active'  => true,
            'conditions' => ['environment' => ['prod'], 'has_vendor' => 'yes', 'risk_level' => [], 'type' => []],
            'steps'      => [
                ['approver_type' => 'role', 'role' => 'security_reviewer', 'timeout_hours' => 12, 'quorum_required_count' => 2],
                ['approver_type' => 'user', 'approver_id' => $this->admin->id, 'timeout_hours' => 24],
            ],
        ])->assertSessionHas('success');

        $rule = ApprovalRule::firstOrFail();
        $conditions = $rule->conditions;
        ksort($conditions); // key order is not preserved by MySQL's JSON type
        $this->assertSame(['environment' => ['prod'], 'has_vendor' => true], $conditions);
        $this->assertTrue($rule->steps_config[0]['is_quorum']);
        $this->assertSame(2, $rule->steps_config[0]['quorum_required_count']);
        $this->assertSame($this->admin->id, $rule->steps_config[1]['approver_id']);

        // A role step needs a role
        $this->actingAs($this->admin)->put("/admin/rules/{$rule->id}", [
            'name' => 'Broken', 'priority' => 5, 'steps' => [['approver_type' => 'role', 'timeout_hours' => 12]],
        ])->assertSessionHasErrors('steps.0.role');

        $this->actingAs($this->admin)->delete("/admin/rules/{$rule->id}")->assertSessionHas('success');
        $this->assertSoftDeleted($rule);
    }

    public function test_approval_rule_limit_of_the_plan_is_enforced(): void
    {
        $payload = fn ($n) => ['name' => "Rule {$n}", 'priority' => $n, 'is_active' => true,
            'steps' => [['approver_type' => 'role', 'role' => 'manager', 'timeout_hours' => 24]]];

        $this->actingAs($this->admin)->post('/admin/rules', $payload(1))->assertSessionHas('success');
        $this->actingAs($this->admin)->post('/admin/rules', $payload(2))->assertSessionHas('success');
        $this->actingAs($this->admin)->post('/admin/rules', $payload(3))->assertSessionHas('error');
        $this->assertSame(2, ApprovalRule::count());
    }
}

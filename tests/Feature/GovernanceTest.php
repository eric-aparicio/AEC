<?php

namespace Tests\Feature;

use App\Models\ApprovalStep;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\ExceptionEvent;
use App\Services\TenantProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Organization settings, account lifecycle, watchers, tags, archiving,
 * periodic re-certification, data retention, platform administration and
 * role-specific dashboards.
 */
class GovernanceTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $admin;
    protected User $manager;
    protected User $security;
    protected User $auditor;
    protected User $requester;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant    = Tenant::factory()->create(['periodic_review_days' => 90, 'data_retention_years' => 2]);
        $this->admin     = $this->makeUser('tenant_admin');
        $this->manager   = $this->makeUser('manager');
        $this->security  = $this->makeUser('security_reviewer');
        $this->auditor   = $this->makeUser('auditor');
        $this->requester = $this->makeUser('requester', ['manager_id' => $this->manager->id]);

        app(TenantProvisioner::class)->createDefaultApprovalRules($this->tenant, $this->admin);
    }

    protected function makeUser(string $role, array $attrs = [], ?Tenant $tenant = null): User
    {
        return User::factory()->create(array_merge([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            'role'      => $role,
            'is_active' => true,
        ], $attrs));
    }

    protected function createAs(User $user, array $overrides = []): ExceptionRequest
    {
        $this->actingAs($user)->post(route('exceptions.store'), array_merge([
            'type'                   => 'access_elevation',
            'title'                  => 'Temporary admin access to staging',
            'business_justification' => str_repeat('Needed to debug the release pipeline. ', 3),
            'date_start'             => today()->toDateString(),
            'date_end'               => today()->addDays(14)->toDateString(),
            'environment'            => 'dev',
        ], $overrides))->assertSessionHasNoErrors();

        return ExceptionRequest::allTenants()->latest('created_at')->latest('human_readable_id')->firstOrFail();
    }

    protected function approve(ExceptionRequest $exception): ExceptionRequest
    {
        foreach ([$this->manager, $this->security] as $approver) {
            $step = $exception->approvalSteps()->where('state', 'pending')->orderBy('step_order')->firstOrFail();
            $this->actingAs($approver)->post(route('approvals.decide', $step), ['decision' => 'approve', 'comment' => 'OK']);
        }
        $this->assertSame('approved', $exception->fresh()->state);

        return $exception->fresh();
    }

    // -----------------------------------------------------------------------
    // Organization settings & accounts
    // -----------------------------------------------------------------------

    public function test_admin_updates_organization_settings_and_change_is_audited(): void
    {
        $this->actingAs($this->manager)->get(route('admin.organization.edit'))->assertForbidden();

        $this->actingAs($this->admin)->get(route('admin.organization.edit'))
             ->assertOk()
             ->assertInertia(fn (Assert $page) => $page->component('Admin/Organization'));

        $this->actingAs($this->admin)->put(route('admin.organization.update'), [
            'name'                   => 'Renamed Org',
            'locale'                 => 'es',
            'timezone'               => 'Europe/Madrid',
            'max_extensions_default' => 3,
            'periodic_review_days'   => 30,
            'data_retention_years'   => 7,
        ])->assertSessionHas('success');

        $tenant = $this->tenant->fresh();
        $this->assertSame('Renamed Org', $tenant->name);
        $this->assertSame(30, (int) $tenant->periodic_review_days);
        $this->assertTrue(AuditLog::allTenants()->where('action', 'settings_updated')->exists());

        $this->actingAs($this->admin)->put(route('admin.organization.update'), [
            'name' => 'X', 'timezone' => 'Mars/Base', 'max_extensions_default' => 99,
            'periodic_review_days' => -1, 'data_retention_years' => 0,
        ])->assertSessionHasErrors(['timezone', 'max_extensions_default', 'periodic_review_days', 'data_retention_years']);
    }

    public function test_inactive_users_and_suspended_organizations_cannot_sign_in(): void
    {
        $user = $this->makeUser('manager', ['email' => 'jo@org.test', 'password' => 'secret-pass', 'is_active' => false]);
        $this->post('/login', ['email' => 'jo@org.test', 'password' => 'secret-pass'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $user->update(['is_active' => true]);
        $this->tenant->update(['is_active' => false]);
        $this->post('/login', ['email' => 'jo@org.test', 'password' => 'secret-pass'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->tenant->update(['is_active' => true]);
        $this->post('/login', ['email' => 'jo@org.test', 'password' => 'secret-pass']);
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_deactivated_session_is_logged_out_on_next_request(): void
    {
        $this->actingAs($this->manager)->get(route('dashboard'))->assertOk();

        $this->manager->update(['is_active' => false]);
        $this->actingAs($this->manager->fresh())->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // -----------------------------------------------------------------------
    // Tags & watchers
    // -----------------------------------------------------------------------

    public function test_tags_are_saved_and_filterable(): void
    {
        $tagged = $this->createAs($this->requester, ['tags' => ['pci', 'q3-audit'], 'title' => 'Tagged request']);
        $this->createAs($this->requester, ['title' => 'Untagged request']);

        $this->assertSame(['pci', 'q3-audit'], $tagged->tags);

        $this->actingAs($this->security)->get(route('exceptions.index', ['tag' => 'pci']))
             ->assertInertia(fn (Assert $page) => $page
                 ->has('exceptions.data', 1)
                 ->where('exceptions.data.0.id', $tagged->id)
                 ->where('filters.tag', 'pci'));
    }

    public function test_watchers_can_view_and_are_notified(): void
    {
        $colleague = $this->makeUser('requester');
        $exception = $this->createAs($this->requester);

        $this->actingAs($colleague)->get(route('exceptions.show', $exception))->assertForbidden();
        $this->actingAs($colleague)->put(route('exceptions.watchers.update', $exception), ['watchers' => [$colleague->id]])
             ->assertForbidden();

        $foreign = $this->makeUser('manager', [], Tenant::factory()->create());
        $this->actingAs($this->requester)->put(route('exceptions.watchers.update', $exception), ['watchers' => [$foreign->id]])
             ->assertSessionHasErrors('watchers.0');

        $this->actingAs($this->requester)->put(route('exceptions.watchers.update', $exception), [
            'watchers' => [$colleague->id, $this->requester->id],
        ])->assertSessionHas('success');
        $this->assertSame([$colleague->id], $exception->fresh()->watchers); // requester is never their own watcher

        $this->actingAs($colleague)->get(route('exceptions.show', $exception))
             ->assertOk()
             ->assertInertia(fn (Assert $page) => $page->has('watchers', 1)->where('can.manageWatchers', false));

        Notification::fake();
        $this->approve($exception);
        Notification::assertSentTo($colleague, ExceptionEvent::class, fn ($n) => $n->eventType === 'request_approved');
        Notification::assertSentTo($this->requester, ExceptionEvent::class, fn ($n) => $n->eventType === 'request_approved');
    }

    // -----------------------------------------------------------------------
    // Archive
    // -----------------------------------------------------------------------

    public function test_only_closed_exceptions_can_be_archived_and_are_hidden_by_default(): void
    {
        $exception = $this->approve($this->createAs($this->requester));

        $this->actingAs($this->security)->post(route('exceptions.archive', $exception))->assertForbidden();

        $exception->update(['state' => 'closed']);
        $this->actingAs($this->requester)->post(route('exceptions.archive', $exception))->assertForbidden();
        $this->actingAs($this->security)->post(route('exceptions.archive', $exception))->assertSessionHas('success');
        $this->assertSame('archived', $exception->fresh()->state);
        $this->assertTrue(AuditLog::allTenants()->where('entity_id', $exception->id)->where('action', 'archived')->exists());

        $this->actingAs($this->security)->get(route('exceptions.index'))
             ->assertInertia(fn (Assert $page) => $page->has('exceptions.data', 0));
        $this->actingAs($this->security)->get(route('exceptions.index', ['state' => 'archived']))
             ->assertInertia(fn (Assert $page) => $page->has('exceptions.data', 1));
    }

    // -----------------------------------------------------------------------
    // Periodic re-certification
    // -----------------------------------------------------------------------

    public function test_periodic_review_is_flagged_once_and_can_be_confirmed(): void
    {
        $exception = $this->approve($this->createAs($this->requester, ['date_end' => today()->addDays(200)->toDateString()]));
        $this->assertFalse($exception->isPeriodicReviewDue(90));

        $this->travel(91)->days();
        $this->assertTrue($exception->fresh()->isPeriodicReviewDue(90));

        Notification::fake();
        Auth::logout();
        $this->artisan('aec:watchdog')->assertSuccessful();
        $this->artisan('aec:watchdog')->assertSuccessful();
        $this->assertSame(1, AuditLog::allTenants()->where('entity_id', $exception->id)->where('action', 'periodic_review_due')->count());
        Notification::assertSentTo($this->security, ExceptionEvent::class, fn ($n) => $n->eventType === 'periodic_review_due');

        $this->actingAs($this->security)->get(route('exceptions.show', $exception))
             ->assertInertia(fn (Assert $page) => $page->where('periodicReviewDue', true)->where('can.periodicReview', true));

        $this->actingAs($this->requester)->post(route('exceptions.periodic-review', $exception), ['notes' => 'Still needed, all good'])
             ->assertForbidden();
        $this->actingAs($this->security)->post(route('exceptions.periodic-review', $exception), ['notes' => 'short'])
             ->assertSessionHasErrors('notes');
        $this->actingAs($this->security)->post(route('exceptions.periodic-review', $exception), ['notes' => 'Still needed, controls checked'])
             ->assertSessionHas('success');

        $fresh = $exception->fresh();
        $this->assertSame($this->security->id, $fresh->last_periodic_reviewer_id);
        $this->assertFalse($fresh->isPeriodicReviewDue(90));
        $this->assertFalse($fresh->isPeriodicReviewDue(0)); // 0 disables reviews
        $this->assertTrue(AuditLog::verifyChain($this->tenant->id)['intact']);
    }

    // -----------------------------------------------------------------------
    // Data retention (GDPR)
    // -----------------------------------------------------------------------

    public function test_retention_anonymizes_old_finished_exceptions_and_pseudonymizes_deleted_users(): void
    {
        Storage::fake('local');

        $old = $this->createAs($this->requester, ['title' => 'Old request']);
        $this->actingAs($this->requester)->post(route('exceptions.attachments.store', $old), [
            'file' => UploadedFile::fake()->create('evidence.pdf', 10, 'application/pdf'), 'purpose' => 'evidence',
        ])->assertSessionHasNoErrors();
        $attachment = Attachment::where('exception_request_id', $old->id)->firstOrFail();
        Storage::disk('local')->assertExists($attachment->disk_path);

        $recent = $this->createAs($this->requester, ['title' => 'Recent request']);
        $active = $this->createAs($this->requester, ['title' => 'Old but still a draft']);

        ExceptionRequest::whereIn('id', [$old->id, $recent->id])->update(['state' => 'closed']);
        ExceptionRequest::whereIn('id', [$old->id, $active->id])->update(['updated_at' => now()->subYears(3)]);

        $gone = $this->makeUser('manager', ['name' => 'Former Employee', 'email' => 'former@org.test']);
        $gone->delete();
        User::withTrashed()->whereKey($gone->id)->update(['deleted_at' => now()->subDays(40)]);

        Auth::logout();
        $this->artisan('aec:retention', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($old->fresh()->anonymized_at);

        $this->artisan('aec:retention')->assertSuccessful();

        $old = $old->fresh();
        $this->assertNotNull($old->anonymized_at);
        $this->assertSame('[anonymized]', $old->business_justification);
        $this->assertSame('Old request', $old->title); // identifiers and metadata are kept
        Storage::disk('local')->assertMissing($attachment->disk_path);

        $this->assertNull($recent->fresh()->anonymized_at);
        $this->assertNull($active->fresh()->anonymized_at);

        $gone = User::withTrashed()->withoutGlobalScopes()->find($gone->id);
        $this->assertSame('Deleted user', $gone->name);
        $this->assertStringEndsWith('@deleted.invalid', $gone->email);

        $this->assertTrue(AuditLog::verifyChain($this->tenant->id)['intact']);

        // Idempotent
        $this->artisan('aec:retention')->assertSuccessful();
        $this->assertSame(1, AuditLog::allTenants()->where('action', 'anonymized')->count());
    }

    // -----------------------------------------------------------------------
    // Platform administration
    // -----------------------------------------------------------------------

    public function test_platform_admin_is_created_from_cli_and_manages_organizations(): void
    {
        $this->artisan('aec:platform-admin', ['email' => 'root@aec.test', '--password' => 'platform-pass'])
             ->assertSuccessful();
        $root = User::withoutGlobalScopes()->where('email', 'root@aec.test')->firstOrFail();
        $this->assertSame('platform_admin', $root->role);

        $this->actingAs($this->admin)->get(route('platform.tenants.index'))->assertForbidden();

        $other = Tenant::factory()->create(['name' => 'Other Org']);
        $this->actingAs($root)->get(route('platform.tenants.index'))
             ->assertOk()
             ->assertInertia(fn (Assert $page) => $page
                 ->component('Admin/Resource')
                 ->where('canCreate', false)
                 ->has('rows', Tenant::count()));

        $this->actingAs($root)->put(route('platform.tenants.update', $other->id), [
            'name' => 'Other Org', 'plan' => 'business', 'max_users' => 50,
            'max_active_exceptions' => 500, 'max_approval_rules' => 20, 'is_active' => false,
        ])->assertSessionHas('success');

        $other = $other->fresh();
        $this->assertSame('business', $other->plan);
        $this->assertFalse($other->is_active);
        $this->assertTrue(AuditLog::allTenants()->where('tenant_id', $other->id)->where('action', 'platform_updated')->exists());

        // Cannot suspend its own organization
        $this->actingAs($root)->put(route('platform.tenants.update', $root->tenant_id), [
            'name' => 'AEC Platform', 'plan' => 'enterprise', 'max_users' => 5,
            'max_active_exceptions' => 5, 'max_approval_rules' => 5, 'is_active' => false,
        ])->assertSessionHas('error');

        // Promoting an existing user
        $this->artisan('aec:platform-admin', ['email' => $this->auditor->email])->assertSuccessful();
        $this->assertSame('platform_admin', $this->auditor->fresh()->role);
    }

    // -----------------------------------------------------------------------
    // Role dashboards
    // -----------------------------------------------------------------------

    public function test_dashboard_shows_a_role_specific_focus(): void
    {
        $exception = $this->createAs($this->requester, [
            'type' => 'break_glass', 'environment' => 'prod',
            'business_justification' => str_repeat('Production outage, database unreachable. ', 3),
        ]);
        $this->actingAs($this->requester)->post(route('exceptions.submit', $exception));

        $this->actingAs($this->requester)->get(route('dashboard'))
             ->assertInertia(fn (Assert $page) => $page->where('focus.kind', 'requester')->has('focus.counts'));

        $this->actingAs($this->security)->get(route('dashboard'))
             ->assertInertia(fn (Assert $page) => $page
                 ->where('focus.kind', 'reviewer')
                 ->where('focus.items.0.id', $exception->id)
                 ->where('focus.items.0.reason', 'Break-glass post-hoc review'));

        $this->actingAs($this->admin)->get(route('dashboard'))
             ->assertInertia(fn (Assert $page) => $page->where('focus.kind', 'admin')->has('focus.usage', 3));

        $this->actingAs($this->auditor)->get(route('dashboard'))
             ->assertInertia(fn (Assert $page) => $page->where('focus.kind', 'auditor')->where('focus.chain.intact', true));

        $this->actingAs($this->manager)->get(route('dashboard'))
             ->assertInertia(fn (Assert $page) => $page->where('focus.kind', 'reviewer')->has('focus.items', 0));
    }
}

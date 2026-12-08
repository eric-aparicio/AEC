<?php

namespace Tests\Feature;

use App\Models\ApprovalStep;
use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\ExceptionRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vendor;
use App\Services\TenantProvisioner;
use App\Models\NotificationLog;
use App\Notifications\ExceptionEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ExceptionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $admin;
    protected User $manager;
    protected User $security;
    protected User $auditor;
    protected User $owner;
    protected User $requester;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant    = Tenant::factory()->create(['max_extensions_default' => 1]);
        $this->admin     = $this->makeUser('tenant_admin');
        $this->manager   = $this->makeUser('manager');
        $this->security  = $this->makeUser('security_reviewer');
        $this->auditor   = $this->makeUser('auditor');
        $this->owner     = $this->makeUser('asset_owner');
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

    /**
     * access_elevation(20) + dev(0) + unknown asset(10) + 14 days(5) = 35 → medium
     */
    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'type'                   => 'access_elevation',
            'title'                  => 'Temporary admin access to staging',
            'business_justification' => str_repeat('Needed to debug the release pipeline. ', 3),
            'date_start'             => today()->toDateString(),
            'date_end'               => today()->addDays(14)->toDateString(),
            'environment'            => 'dev',
        ], $overrides);
    }

    protected function createAs(User $user, array $overrides = []): ExceptionRequest
    {
        $this->actingAs($user)->post(route('exceptions.store'), $this->payload($overrides))
             ->assertSessionHasNoErrors();

        return ExceptionRequest::allTenants()->latest('created_at')->latest('human_readable_id')->firstOrFail();
    }

    protected function currentStep(ExceptionRequest $exception): ApprovalStep
    {
        return $exception->approvalSteps()->where('state', 'pending')->orderBy('step_order')->firstOrFail();
    }

    protected function decide(User $user, ApprovalStep $step, string $decision, ?string $comment = 'Reviewed and OK')
    {
        return $this->actingAs($user)->post(route('approvals.decide', $step), [
            'decision' => $decision,
            'comment'  => $comment,
        ]);
    }

    // -----------------------------------------------------------------------
    // Happy path
    // -----------------------------------------------------------------------

    public function test_medium_risk_request_is_submitted_and_approved_step_by_step(): void
    {
        $exception = $this->createAs($this->requester);

        $this->assertSame('awaiting_approval', $exception->state);
        $this->assertSame(35, $exception->risk_score);
        $this->assertSame('medium', $exception->criticality);
        $this->assertSame(
            [$this->manager->id, $this->security->id],
            $exception->approvalSteps()->pluck('approver_id')->all()
        );

        // Step 2 cannot be decided before step 1
        $step2 = $exception->approvalSteps()->where('step_order', 2)->first();
        $this->decide($this->security, $step2, 'approve')->assertForbidden();

        $this->decide($this->manager, $this->currentStep($exception), 'approve')->assertRedirect();
        $this->assertSame('awaiting_approval', $exception->fresh()->state);

        $this->decide($this->security, $this->currentStep($exception), 'approve')->assertRedirect();
        $exception->refresh();
        $this->assertSame('approved', $exception->state);
        $this->assertNotNull($exception->approved_at);

        $this->assertTrue(AuditLog::verifyChain($this->tenant->id)['intact']);
    }

    public function test_rejection_ends_the_flow_and_remaining_steps_cannot_approve_it(): void
    {
        $exception = $this->createAs($this->requester);
        $step2     = $exception->approvalSteps()->where('step_order', 2)->first();

        $this->decide($this->manager, $this->currentStep($exception), 'reject', 'Not justified')->assertRedirect();

        $this->assertSame('rejected', $exception->fresh()->state);
        $this->assertSame('skipped', $step2->fresh()->state);

        // Regression: approving the leftover step used to flip the request to "approved"
        $this->decide($this->security, $step2->fresh(), 'approve')->assertSessionHas('error');
        $this->assertSame('rejected', $exception->fresh()->state);
    }

    public function test_rejection_requires_a_comment(): void
    {
        $exception = $this->createAs($this->requester);

        $this->decide($this->manager, $this->currentStep($exception), 'reject', null)
             ->assertSessionHasErrors('comment');
        $this->assertSame('awaiting_approval', $exception->fresh()->state);
    }

    public function test_requester_can_never_approve_their_own_request(): void
    {
        // The manager is also the only manager: the manager step must not be routed to them
        $exception = $this->createAs($this->manager);

        $this->assertNotContains($this->manager->id, $exception->approvalSteps()->pluck('approver_id')->all());

        $step = $this->currentStep($exception);
        $this->decide($this->manager, $step, 'approve')->assertForbidden();
        $this->assertSame('pending', $step->fresh()->state);
    }

    public function test_approvals_inbox_only_lists_steps_whose_turn_it_is(): void
    {
        $this->createAs($this->requester);

        $this->actingAs($this->manager)->get(route('approvals.index'))
             ->assertInertia(fn (Assert $page) => $page->component('Approvals/Index')->has('pendingSteps', 1));

        $this->actingAs($this->security)->get(route('approvals.index'))
             ->assertInertia(fn (Assert $page) => $page->has('pendingSteps', 0));
    }

    public function test_step_can_be_delegated_to_another_approver(): void
    {
        $exception = $this->createAs($this->requester);
        $step      = $this->currentStep($exception);

        $this->actingAs($this->manager)->post(route('approvals.delegate', $step), [
            'delegate_to_email' => $this->admin->email,
            'comment'           => 'On holidays',
        ])->assertSessionHas('success');

        $this->assertSame('delegated', $step->fresh()->state);
        $newStep = $this->currentStep($exception);
        $this->assertSame($this->admin->id, $newStep->approver_id);
        $this->assertSame(1, $newStep->step_order);

        // Cannot delegate to the requester
        $this->actingAs($this->admin)->post(route('approvals.delegate', $newStep), [
            'delegate_to' => $this->requester->id,
        ])->assertSessionHas('error');
    }

    // -----------------------------------------------------------------------
    // Compensating controls (High / Critical)
    // -----------------------------------------------------------------------

    public function test_high_risk_request_without_controls_stays_in_draft(): void
    {
        $this->actingAs($this->requester)
             ->post(route('exceptions.store'), $this->payload(['environment' => 'prod']))
             ->assertSessionHas('error');

        $exception = ExceptionRequest::firstOrFail();
        $this->assertSame('high', $exception->criticality); // 20 + 25 + 10 + 5 = 60
        $this->assertSame('draft', $exception->state);
        $this->assertTrue($exception->compensating_controls_required);
    }

    public function test_high_risk_request_needs_verified_controls_before_final_approval(): void
    {
        $exception = $this->createAs($this->requester, [
            'environment'           => 'prod',
            'compensating_controls' => [
                ['type' => 'monitoring', 'description' => 'Session recording for every admin session'],
            ],
        ]);

        $this->assertSame('awaiting_approval', $exception->state);
        // dynamic_owner step dropped (no asset): manager + security
        $this->assertSame(2, $exception->approvalSteps()->count());

        $this->decide($this->manager, $this->currentStep($exception), 'approve');
        $last = $this->currentStep($exception);

        // Final approval blocked and nothing half-applied
        $this->decide($this->security, $last, 'approve')->assertSessionHas('error');
        $this->assertSame('pending', $last->fresh()->state);

        // The requester cannot verify their own control
        $control = $exception->compensatingControls()->first();
        $this->actingAs($this->requester)
             ->post(route('exceptions.controls.verify', [$exception, $control]))
             ->assertForbidden();

        $this->actingAs($this->security)
             ->post(route('exceptions.controls.verify', [$exception, $control]))
             ->assertSessionHas('success');
        $this->assertTrue($exception->fresh()->compensating_controls_met);

        $this->decide($this->security, $last->fresh(), 'approve');
        $this->assertSame('approved', $exception->fresh()->state);
    }

    public function test_adding_a_control_later_resets_the_met_flag(): void
    {
        $exception = $this->createAs($this->requester, [
            'environment'           => 'prod',
            'compensating_controls' => [['type' => 'monitoring', 'description' => 'Session recording enabled']],
        ]);
        $control = $exception->compensatingControls()->first();
        $this->actingAs($this->security)->post(route('exceptions.controls.verify', [$exception, $control]));
        $this->assertTrue($exception->fresh()->compensating_controls_met);

        $this->actingAs($this->requester)->post(route('exceptions.controls.store', $exception), [
            'type' => 'audit_logging', 'description' => 'Forward all queries to the SIEM',
        ])->assertSessionHas('success');

        $this->assertFalse($exception->fresh()->compensating_controls_met);
    }

    // -----------------------------------------------------------------------
    // Break-glass
    // -----------------------------------------------------------------------

    public function test_break_glass_is_auto_approved_and_requires_post_hoc_review(): void
    {
        $exception = $this->createAs($this->requester, ['type' => 'break_glass', 'environment' => 'prod']);

        $this->assertTrue($exception->is_break_glass);
        $this->assertSame('approved', $exception->state);
        $this->assertSame(100, $exception->risk_score);
        $this->assertSame(0, $exception->approvalSteps()->count());

        $this->actingAs($this->requester)->post(route('exceptions.break-glass-review', $exception), [
            'incident' => false, 'notes' => 'I reviewed myself, all good',
        ])->assertForbidden();

        $this->actingAs($this->security)->post(route('exceptions.break-glass-review', $exception), [
            'incident' => true, 'notes' => 'Access exceeded the incident scope',
        ])->assertSessionHas('success');

        $exception->refresh();
        $this->assertNotNull($exception->break_glass_reviewed_at);
        $this->assertTrue($exception->break_glass_incident_flag);
        $this->assertSame($this->security->id, $exception->break_glass_reviewer_id);
    }

    // -----------------------------------------------------------------------
    // Revoke / close / extensions
    // -----------------------------------------------------------------------

    protected function approvedException(array $overrides = []): ExceptionRequest
    {
        $exception = $this->createAs($this->requester, $overrides);
        $this->decide($this->manager, $this->currentStep($exception), 'approve');
        $this->decide($this->security, $this->currentStep($exception), 'approve');
        $this->assertSame('approved', $exception->fresh()->state);

        return $exception->fresh();
    }

    public function test_only_security_can_revoke_and_only_active_or_pending_requests(): void
    {
        $exception = $this->approvedException();
        $reason    = 'Access no longer needed after the incident';

        $this->actingAs($this->requester)->post(route('exceptions.revoke', $exception), ['reason' => $reason])
             ->assertForbidden();

        $this->actingAs($this->security)->post(route('exceptions.revoke', $exception), ['reason' => $reason])
             ->assertSessionHas('success');
        $this->assertSame('revoked', $exception->fresh()->state);

        // Revoking twice is not allowed
        $this->actingAs($this->security)->post(route('exceptions.revoke', $exception), ['reason' => $reason])
             ->assertForbidden();
    }

    public function test_revoking_a_pending_request_skips_its_open_steps(): void
    {
        $exception = $this->createAs($this->requester);

        $this->actingAs($this->security)->post(route('exceptions.revoke', $exception), [
            'reason' => 'Duplicate of an existing exception',
        ]);

        $this->assertSame('revoked', $exception->fresh()->state);
        $this->assertSame(0, $exception->approvalSteps()->where('state', 'pending')->count());
    }

    public function test_extension_can_be_requested_and_approved(): void
    {
        $exception = $this->approvedException();
        $newEnd    = today()->addDays(30)->toDateString();

        $this->actingAs($this->requester)->post(route('exceptions.extensions.store', $exception), [
            'new_date_end' => $newEnd,
            'reason'       => 'The migration window was moved by two weeks',
        ])->assertSessionHas('success');

        $exception->refresh();
        $this->assertSame('extension_requested', $exception->state);
        $extension = $exception->extensionRequests()->first();

        // The requester cannot approve their own extension
        $this->actingAs($this->requester)->post(route('exceptions.extensions.decide', [$exception, $extension]), [
            'decision' => 'approve',
        ])->assertForbidden();

        $this->actingAs($this->manager)->post(route('exceptions.extensions.decide', [$exception, $extension]), [
            'decision' => 'approve',
        ])->assertSessionHas('success');

        $exception->refresh();
        $this->assertSame('approved', $exception->state);
        $this->assertSame($newEnd, $exception->date_end->toDateString());
        $this->assertSame(1, $exception->extensions_used);
    }

    public function test_rejected_extension_returns_exception_to_its_previous_state(): void
    {
        $exception = $this->approvedException();
        $this->actingAs($this->requester)->post(route('exceptions.extensions.store', $exception), [
            'new_date_end' => today()->addDays(30)->toDateString(),
            'reason'       => 'Need more time to finish the migration',
        ]);
        $extension = $exception->extensionRequests()->first();

        $this->actingAs($this->manager)->post(route('exceptions.extensions.decide', [$exception, $extension]), [
            'decision' => 'reject',
            'comment'  => 'Plan the migration properly',
        ])->assertSessionHas('success');

        $exception->refresh();
        $this->assertSame('approved', $exception->state);
        $this->assertSame(today()->addDays(14)->toDateString(), $exception->date_end->toDateString());
    }

    public function test_pending_closure_requires_evidence_for_high_risk(): void
    {
        $exception = $this->createAs($this->requester, [
            'environment'           => 'prod',
            'compensating_controls' => [['type' => 'monitoring', 'description' => 'Session recording enabled']],
        ]);
        $exception->update(['state' => 'pending_closure']);

        $this->actingAs($this->requester)->post(route('exceptions.close', $exception), [])
             ->assertSessionHas('error');
        $this->assertSame('pending_closure', $exception->fresh()->state);

        $this->actingAs($this->requester)->post(route('exceptions.close', $exception), [
            'closure_evidence' => 'Privileges removed in IAM, ticket OPS-1234',
        ])->assertSessionHas('success');
        $this->assertSame('closed', $exception->fresh()->state);
    }

    // -----------------------------------------------------------------------
    // Validation & multi-tenancy
    // -----------------------------------------------------------------------

    public function test_vendor_access_requires_a_vendor_and_shadow_it_is_capped_at_90_days(): void
    {
        $this->actingAs($this->requester)
             ->post(route('exceptions.store'), $this->payload(['type' => 'vendor_access']))
             ->assertSessionHasErrors('vendor_id');

        $this->actingAs($this->requester)
             ->post(route('exceptions.store'), $this->payload([
                 'type'     => 'shadow_it',
                 'date_end' => today()->addDays(91)->toDateString(),
             ]))
             ->assertSessionHasErrors('date_end');

        $this->assertSame(0, ExceptionRequest::count());
    }

    public function test_other_tenants_cannot_see_decide_or_reference_foreign_data(): void
    {
        $exception = $this->createAs($this->requester);
        $step      = $this->currentStep($exception);

        $foreignTenant = Tenant::factory()->create();
        $intruder      = $this->makeUser('tenant_admin', [], $foreignTenant);

        $this->actingAs($intruder)->get(route('exceptions.show', $exception))->assertNotFound();
        $this->actingAs($intruder)->post(route('approvals.decide', $step), ['decision' => 'approve'])->assertNotFound();
        $this->assertSame('pending', $step->fresh()->state);

        // Referencing another tenant's asset or vendor is a validation error
        $asset  = Asset::allTenants()->create(['tenant_id' => $this->tenant->id, 'type' => 'database', 'name' => 'Secret DB', 'criticality' => 'high', 'environment' => 'prod']);
        $vendor = Vendor::allTenants()->create(['tenant_id' => $this->tenant->id, 'name' => 'ACME vendor', 'is_active' => true]);

        $this->actingAs($intruder)->post(route('exceptions.store'), $this->payload([
            'asset_target_id' => $asset->id,
            'vendor_id'       => $vendor->id,
        ]))->assertSessionHasErrors(['asset_target_id', 'vendor_id']);
    }

    public function test_requesters_only_see_their_own_exceptions(): void
    {
        $exception = $this->createAs($this->requester);
        $other     = $this->makeUser('requester');

        $this->actingAs($other)->get(route('exceptions.show', $exception))->assertForbidden();
        $this->actingAs($other)->get(route('exceptions.index'))
             ->assertInertia(fn (Assert $page) => $page->has('exceptions.data', 0));
    }

    public function test_every_page_renders_for_every_role(): void
    {
        $exception = $this->createAs($this->requester, [
            'environment'           => 'prod',
            'compensating_controls' => [['type' => 'monitoring', 'description' => 'Session recording enabled']],
        ]);

        foreach ([$this->admin, $this->manager, $this->security, $this->auditor, $this->owner, $this->requester] as $user) {
            Auth::forgetGuards();
            $this->actingAs($user);
            $this->get(route('dashboard'))->assertOk();
            $this->get(route('exceptions.index'))->assertOk();
            $this->get(route('exceptions.create'))->assertStatus($user->isAuditor() ? 403 : 200);
            $this->get(route('exceptions.show', $exception))
                 ->assertOk()
                 ->assertInertia(fn (Assert $page) => $page->component('Exceptions/Show')->has('can'));
            $this->get(route('approvals.index'))->assertOk();
        }

        $this->actingAs($this->auditor)->get(route('audit.index'))
             ->assertOk()
             ->assertInertia(fn (Assert $page) => $page->where('chain.intact', true));
        $this->actingAs($this->auditor)->get(route('audit.export'))->assertOk();
        $this->actingAs($this->requester)->get(route('audit.index'))->assertForbidden();

        // Auditors are read-only
        $this->actingAs($this->auditor)->post(route('exceptions.store'), $this->payload())->assertForbidden();
    }

    // -----------------------------------------------------------------------
    // Audit log
    // -----------------------------------------------------------------------

    public function test_audit_log_is_immutable_and_tampering_is_detected(): void
    {
        $this->createAs($this->requester);
        $log = AuditLog::allTenants()->firstOrFail();

        $this->assertTrue(AuditLog::verifyChain($this->tenant->id)['intact']);

        try {
            $log->update(['action' => 'tampered']);
            $this->fail('AuditLog::update should throw');
        } catch (\RuntimeException) {
        }

        try {
            $log->delete();
            $this->fail('AuditLog::delete should throw');
        } catch (\RuntimeException) {
        }

        // Tampering directly in the database breaks the chain
        DB::table('audit_logs')->where('id', $log->id)->update(['action' => 'tampered']);
        $result = AuditLog::verifyChain($this->tenant->id);
        $this->assertFalse($result['intact']);
        $this->assertContains($log->id, $result['corrupted']);
    }

    // -----------------------------------------------------------------------
    // Watchdog
    // -----------------------------------------------------------------------

    public function test_watchdog_expires_and_closes_exceptions(): void
    {
        $low  = $this->approvedException();
        $high = $this->createAs($this->requester, [
            'environment'           => 'prod',
            'compensating_controls' => [['type' => 'monitoring', 'description' => 'Session recording enabled']],
        ]);
        $high->update(['state' => 'approved']);
        $soon = $this->approvedException();

        ExceptionRequest::whereIn('id', [$low->id, $high->id])->update(['date_end' => today()->subDay()]);
        ExceptionRequest::whereKey($soon->id)->update(['date_end' => today()->addDays(3)]);

        Auth::logout();
        $this->artisan('aec:watchdog')->assertSuccessful();

        $this->assertSame('closed', $low->fresh()->state);
        $this->assertSame('pending_closure', $high->fresh()->state);
        $this->assertSame('expiring_soon', $soon->fresh()->state);
        $this->assertTrue(AuditLog::verifyChain($this->tenant->id)['intact']);
    }

    public function test_watchdog_escalates_a_stalled_step_once_then_rejects(): void
    {
        $exception = $this->createAs($this->requester);
        $step      = $this->currentStep($exception);
        Auth::logout();

        $this->travel(25)->hours();
        $this->artisan('aec:watchdog')->assertSuccessful();

        $this->assertSame('expired', $step->fresh()->state);
        $escalation = $this->currentStep($exception);
        $this->assertSame($this->admin->id, $escalation->approver_id);
        $this->assertSame('awaiting_approval', $exception->fresh()->state);

        $this->travel(25)->hours();
        $this->artisan('aec:watchdog')->assertSuccessful();

        $this->assertSame('rejected', $exception->fresh()->state);
        $this->assertSame(0, $exception->approvalSteps()->where('state', 'pending')->count());
    }

    // -----------------------------------------------------------------------
    // Quorum
    // -----------------------------------------------------------------------

    /**
     * access_elevation(20) + prod(25) + pii asset(20) + 14d(5) + vendor(10) = 80 → critical
     */
    protected function criticalPayload(): array
    {
        $asset  = Asset::allTenants()->create(['tenant_id' => $this->tenant->id, 'type' => 'database', 'name' => 'CRM DB',
            'criticality' => 'critical', 'environment' => 'prod', 'owner_id' => $this->owner->id,
            'attributes' => ['data_classification' => 'pii'], 'is_active' => true]);
        $vendor = Vendor::allTenants()->create(['tenant_id' => $this->tenant->id, 'name' => 'Contoso', 'is_active' => true]);

        return [
            'environment'           => 'prod',
            'asset_target_id'       => $asset->id,
            'vendor_id'             => $vendor->id,
            'compensating_controls' => [['type' => 'monitoring', 'description' => 'Session recording enabled']],
        ];
    }

    public function test_critical_request_requires_a_quorum_of_two_distinct_approvers(): void
    {
        $exception = $this->createAs($this->requester, $this->criticalPayload());
        $this->assertSame('critical', $exception->criticality);

        // manager → asset owner → quorum (security + admin top-up) → admin
        $orders = $exception->approvalSteps()->orderBy('step_order')->get()->groupBy('step_order');
        $this->assertCount(4, $orders);
        $quorum = $orders[3];
        $this->assertCount(2, $quorum);
        $this->assertEqualsCanonicalizing([$this->security->id, $this->admin->id], $quorum->pluck('approver_id')->all());

        $this->decide($this->manager, $this->currentStep($exception), 'approve');
        $this->decide($this->owner, $this->currentStep($exception), 'approve');

        // Both quorum members can act in parallel
        foreach ([$this->security, $this->admin] as $u) {
            $this->actingAs($u)->get(route('approvals.index'))
                 ->assertInertia(fn (Assert $p) => $p->has('pendingSteps', 1));
        }

        $control = $exception->compensatingControls()->first();
        $this->actingAs($this->security)->post(route('exceptions.controls.verify', [$exception, $control]));

        $securitySeat = $quorum->firstWhere('approver_id', $this->security->id);
        $this->decide($this->security, $securitySeat, 'approve');
        // One vote is not enough: the admin step has not started
        $this->assertSame('awaiting_approval', $exception->fresh()->state);
        $this->assertSame(3, $this->currentStep($exception)->step_order);

        $adminSeat = $quorum->firstWhere('approver_id', $this->admin->id);
        $this->decide($this->admin, $adminSeat, 'approve');
        $this->assertSame(4, $this->currentStep($exception)->step_order);
    }

    public function test_quorum_that_cannot_be_staffed_blocks_submission_with_a_clear_message(): void
    {
        // Only the admin left besides the requester-manager: not enough for 2 seats
        $this->security->update(['is_active' => false]);
        $other = $this->makeUser('tenant_admin');
        $other->update(['is_active' => false]);

        $this->actingAs($this->requester)
             ->post(route('exceptions.store'), $this->payload($this->criticalPayload()))
             ->assertSessionHas('error', fn ($m) => str_contains($m, 'quorum of 2'));
    }

    // -----------------------------------------------------------------------
    // Notifications
    // -----------------------------------------------------------------------

    public function test_approvers_and_requester_are_notified_along_the_flow(): void
    {
        Notification::fake();

        $exception = $this->createAs($this->requester);
        Notification::assertSentTo($this->manager, ExceptionEvent::class, fn ($n) => $n->eventType === 'approval_pending');
        Notification::assertNotSentTo($this->security, ExceptionEvent::class);

        $this->decide($this->manager, $this->currentStep($exception), 'approve');
        Notification::assertSentTo($this->security, ExceptionEvent::class, fn ($n) => $n->eventType === 'approval_pending');

        $this->decide($this->security, $this->currentStep($exception), 'approve');
        Notification::assertSentTo($this->requester, ExceptionEvent::class, fn ($n) => $n->eventType === 'request_approved');

        // Faked: queued but never delivered
        $this->assertSame(3, NotificationLog::allTenants()->where('status', 'queued')->count());
    }

    public function test_queued_notifications_are_marked_sent_or_failed(): void
    {
        // Real delivery through the (sync) queue and the array mailer
        $exception = $this->createAs($this->requester);
        $log = NotificationLog::allTenants()->where('recipient_id', $this->manager->id)->firstOrFail();
        $this->assertSame('sent', $log->status);
        $this->assertNotNull($log->sent_at);

        $notification = new ExceptionEvent($exception, 'approval_pending', 'Subject', ['Line']);
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldQueue::class, $notification);
        $notification->logId = $log->id;
        $notification->failed(new \RuntimeException('SMTP down'));
        $this->assertSame('failed', $log->fresh()->status);
        $this->assertSame('SMTP down', $log->fresh()->error_message);
    }

    public function test_queued_mail_is_delivered_by_the_worker_in_the_recipient_language(): void
    {
        config(['queue.default' => 'database']);
        $this->requester->update(['locale' => 'es']);
        $exception = $this->createAs($this->requester);
        Auth::logout();

        $this->actingAs($this->security)->post(route('exceptions.revoke', $exception), ['reason' => 'Access no longer justified by the project'])
             ->assertSessionHasNoErrors();
        Auth::logout();

        $log = NotificationLog::allTenants()->where('recipient_id', $this->requester->id)->where('event_type', 'revoked')->firstOrFail();
        $this->assertSame('queued', $log->status);

        // A worker has no signed-in user: models are restored and rendered there
        $this->app->setLocale('en');
        $this->artisan('queue:work', ['--stop-when-empty' => true])->assertExitCode(0);

        $this->assertSame('sent', $log->fresh()->status);
        $sent = collect(app('mailer')->getSymfonyTransport()->messages())
            ->first(fn ($m) => $m->getEnvelope()->getRecipients()[0]->getAddress() === $this->requester->email
                && str_contains($m->getOriginalMessage()->getSubject(), 'revocada'));
        $this->assertNotNull($sent, 'Spanish revocation e-mail not delivered');
        $body = quoted_printable_decode($sent->getOriginalMessage()->getHtmlBody());
        $this->assertStringContainsString('Motivo: Access no longer justified', $body);
        $this->assertStringContainsString('copia y pega la siguiente URL', $body);
        $this->assertStringNotContainsString('trouble clicking', $body);
    }

    public function test_notification_mail_renders_with_a_link_to_the_exception(): void
    {
        $exception = $this->createAs($this->requester);
        $mail = (new ExceptionEvent($exception, 'approval_pending', 'Your approval is required', ['Line']))->toMail($this->manager);

        $this->assertStringContainsString($exception->human_readable_id, $mail->subject);
        $this->assertSame(route('exceptions.show', $exception->id), $mail->actionUrl);
    }

    public function test_failed_action_sends_no_notification(): void
    {
        Notification::fake();
        // High risk without controls: the submission is rolled back
        $this->actingAs($this->requester)->post(route('exceptions.store'), $this->payload(['environment' => 'prod']));

        Notification::assertNothingSent();
    }

    // -----------------------------------------------------------------------
    // Break-glass SLA
    // -----------------------------------------------------------------------

    public function test_unreviewed_break_glass_is_flagged_once_after_24_hours(): void
    {
        Notification::fake();
        $exception = $this->createAs($this->requester, ['type' => 'break_glass', 'environment' => 'prod']);
        Notification::assertSentTo($this->security, ExceptionEvent::class, fn ($n) => $n->eventType === 'break_glass_activated');
        Auth::logout();

        $this->travel(23)->hours();
        $this->artisan('aec:watchdog');
        $this->assertSame(0, AuditLog::allTenants()->where('action', 'break_glass_review_overdue')->count());

        $this->travel(2)->hours();
        $this->artisan('aec:watchdog');
        $this->artisan('aec:watchdog'); // second run must not flag it again

        $this->assertSame(1, AuditLog::allTenants()->where('action', 'break_glass_review_overdue')->where('entity_id', $exception->id)->count());
        Notification::assertSentTo($this->admin, ExceptionEvent::class, fn ($n) => $n->eventType === 'break_glass_overdue');
        $this->assertSame('approved', $exception->fresh()->state); // access is not cut automatically
    }

    // -----------------------------------------------------------------------
    // Drafts
    // -----------------------------------------------------------------------

    public function test_drafts_can_be_edited_resubmitted_and_deleted(): void
    {
        $this->actingAs($this->requester)->post(route('exceptions.store'), $this->payload(['submit' => false]));
        $draft = ExceptionRequest::firstOrFail();
        $this->assertSame('draft', $draft->state);

        $this->actingAs($this->requester)->get(route('exceptions.edit', $draft))
             ->assertInertia(fn (Assert $p) => $p->component('Exceptions/Create')->where('exception.title', $draft->title));

        // Edit to a production request: risk goes up and controls become required
        $this->actingAs($this->requester)->put(route('exceptions.update', $draft), $this->payload([
            'title' => 'Edited title', 'environment' => 'prod', 'submit' => false,
        ]))->assertSessionHas('success');
        $draft->refresh();
        $this->assertSame('Edited title', $draft->title);
        $this->assertSame('high', $draft->criticality);
        $this->assertTrue($draft->compensating_controls_required);

        // Other users cannot edit it
        $this->actingAs($this->manager)->put(route('exceptions.update', $draft), $this->payload())->assertForbidden();

        // Delete: soft-deleted and audited
        $this->actingAs($this->requester)->delete(route('exceptions.destroy', $draft))->assertRedirect(route('exceptions.index'));
        $this->assertSoftDeleted($draft);
        $this->assertTrue(AuditLog::allTenants()->where('entity_id', $draft->id)->where('action', 'deleted')->exists());
    }

    public function test_submitted_requests_cannot_be_edited_or_deleted(): void
    {
        $exception = $this->createAs($this->requester);

        $this->actingAs($this->requester)->get(route('exceptions.edit', $exception))->assertForbidden();
        $this->actingAs($this->requester)->delete(route('exceptions.destroy', $exception))->assertForbidden();
    }

    // -----------------------------------------------------------------------
    // Manual risk override
    // -----------------------------------------------------------------------

    public function test_security_can_override_the_risk_and_the_flow_is_re_evaluated(): void
    {
        $exception = $this->createAs($this->requester); // medium: manager + security
        $this->decide($this->manager, $this->currentStep($exception), 'approve');

        $this->actingAs($this->requester)->post(route('exceptions.risk-override', $exception), [
            'score' => 10, 'justification' => 'I think this is really low risk',
        ])->assertForbidden();

        $this->actingAs($this->security)->post(route('exceptions.risk-override', $exception), [
            'score' => 70, 'justification' => 'Touches production secrets indirectly',
        ])->assertSessionHas('success');

        $exception->refresh();
        $this->assertSame(70, $exception->effectiveRiskScore());
        $this->assertSame('high', $exception->criticality);
        $this->assertTrue($exception->compensating_controls_required);
        $this->assertTrue($exception->riskAssessment->manual_override);

        // History kept: decided step stays approved, old pending step superseded, new high-risk flow appended
        $steps = $exception->approvalSteps()->orderBy('step_order')->get();
        $this->assertSame('approved', $steps[0]->state);
        $this->assertSame('skipped', $steps[1]->state);
        $this->assertGreaterThan(2, $this->currentStep($exception)->step_order);
        $this->assertTrue(AuditLog::verifyChain($this->tenant->id)['intact']);
    }

    // -----------------------------------------------------------------------
    // Attachments
    // -----------------------------------------------------------------------

    public function test_evidence_can_be_uploaded_and_downloaded_with_privacy(): void
    {
        Storage::fake('local');
        $exception = $this->createAs($this->requester);

        $this->actingAs($this->requester)->post(route('exceptions.attachments.store', $exception), [
            'file'    => UploadedFile::fake()->create('runbook.pdf', 120, 'application/pdf'),
            'purpose' => 'evidence',
        ])->assertSessionHas('success');

        $this->actingAs($this->security)->post(route('exceptions.attachments.store', $exception), [
            'file'       => UploadedFile::fake()->create('pentest.pdf', 50, 'application/pdf'),
            'purpose'    => 'evidence',
            'is_private' => true,
        ])->assertSessionHas('success');

        $public  = $exception->attachments()->where('filename', 'runbook.pdf')->firstOrFail();
        $private = $exception->attachments()->where('filename', 'pentest.pdf')->firstOrFail();
        Storage::disk('local')->assertExists($public->disk_path);

        $this->actingAs($this->requester)->get(route('exceptions.attachments.show', [$exception, $public]))->assertOk();
        $this->actingAs($this->requester)->get(route('exceptions.attachments.show', [$exception, $private]))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('exceptions.attachments.show', [$exception, $private]))->assertOk();

        // The requester does not even see the private file listed
        $this->actingAs($this->requester)->get(route('exceptions.show', $exception))
             ->assertInertia(fn (Assert $p) => $p->has('exception.attachments', 1));

        // Auditors are read-only; dangerous file types are refused
        $this->actingAs($this->auditor)->post(route('exceptions.attachments.store', $exception), [
            'file' => UploadedFile::fake()->create('x.pdf', 1), 'purpose' => 'evidence',
        ])->assertForbidden();
        $this->actingAs($this->requester)->post(route('exceptions.attachments.store', $exception), [
            'file' => UploadedFile::fake()->create('evil.php', 1, 'application/x-php'), 'purpose' => 'evidence',
        ])->assertSessionHasErrors('file');

        $this->assertTrue(AuditLog::allTenants()->where('action', 'attachment_added')->exists());
    }
}

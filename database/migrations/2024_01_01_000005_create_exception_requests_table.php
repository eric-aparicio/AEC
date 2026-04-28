<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exception_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('human_readable_id')->unique(); // AEC-2024-00001
            $table->string('type'); // access_elevation, mfa_exception, vendor_access, break_glass, sod_exception, shadow_it, legacy_system
            $table->string('title');
            $table->text('business_justification');
            $table->text('technical_justification')->nullable();
            $table->uuid('requester_id');
            $table->uuid('asset_target_id')->nullable();
            $table->string('asset_target_type')->nullable(); // asset, policy, system
            $table->integer('risk_score')->default(0); // calculated 0-100
            $table->integer('risk_score_manual_override')->nullable();
            $table->text('risk_override_reason')->nullable();
            $table->string('criticality')->default('medium'); // low, medium, high, critical
            $table->string('environment')->default('prod'); // prod, pre, qa, dev
            $table->date('date_start');
            $table->date('date_end');
            $table->integer('duration_days')->default(0); // calculated
            $table->integer('max_extensions')->default(2);
            $table->integer('extensions_used')->default(0);
            $table->boolean('compensating_controls_required')->default(false);
            $table->boolean('compensating_controls_met')->default(false);
            // State machine
            $table->string('state')->default('draft');
            // draft, submitted, under_review, awaiting_approval, approved, expiring_soon
            // extension_requested, extension_approved, extension_rejected
            // expired, pending_closure, closed, rejected, revoked, archived
            $table->string('previous_state')->nullable();
            // Timestamps for each state
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            // Closure
            $table->uuid('closed_by')->nullable();
            $table->uuid('revoked_by')->nullable();
            $table->text('revoked_reason')->nullable();
            $table->text('closure_evidence')->nullable();
            // Break-glass specific
            $table->boolean('is_break_glass')->default(false);
            $table->timestamp('break_glass_reviewed_at')->nullable();
            $table->uuid('break_glass_reviewer_id')->nullable();
            $table->boolean('break_glass_incident_flag')->default(false);
            // Metadata
            $table->json('tags')->nullable();
            $table->uuid('business_unit_id')->nullable();
            $table->uuid('vendor_id')->nullable();
            $table->json('watchers')->nullable(); // array of user IDs
            $table->string('origin')->default('manual'); // manual, api, integration, incident
            // GDPR
            $table->timestamp('anonymized_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Critical indexes for operational queries
            $table->index(['tenant_id', 'state', 'date_end']);
            $table->index(['tenant_id', 'type']);
            $table->index(['tenant_id', 'criticality']);
            $table->index(['tenant_id', 'requester_id']);
            $table->index(['tenant_id', 'state']);
            $table->index('date_end'); // for expiration watchdog

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('restrict');
            $table->foreign('requester_id')->references('id')->on('users')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exception_requests');
    }
};

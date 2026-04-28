<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Immutable audit log - append-only enforced at application layer
        // MySQL does not support triggers as elegantly as PostgreSQL,
        // but we enforce immutability through application architecture:
        // - Model has no update() / delete() methods
        // - Controller/Repository never calls update/delete
        // - AuditLog uses a dedicated append-only repository
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->bigIncrements('id'); // BIGSERIAL for deterministic ordering
            $table->uuid('tenant_id');
            $table->string('entity_type', 50); // exception_request, approval_step, user, asset, tenant, etc.
            $table->uuid('entity_id');
            $table->string('action');
            // Actions: field_changed, state_transition, approval_decision,
            // attachment_added, export_generated, user_login, rule_changed,
            // break_glass_activated, break_glass_reviewed, extension_requested,
            // extension_approved, extension_rejected, revoked, closed, escalated
            $table->uuid('actor_id')->nullable(); // null = system action
            $table->string('actor_ip', 45)->nullable();
            $table->text('actor_user_agent')->nullable();
            $table->json('old_value')->nullable();
            $table->json('new_value')->nullable();
            $table->string('hash', 64); // SHA-256 chain hash
            // Immutable: created_at only, no updated_at
            $table->timestamp('created_at')->useCurrent();

            // Indexes for audit portal queries
            $table->index(['tenant_id', 'entity_type', 'entity_id']);
            $table->index(['tenant_id', 'actor_id']);
            $table->index(['tenant_id', 'action']);
            $table->index('created_at');
            // No foreign key to tenants to allow audit log to survive tenant deletion
        });

        // Approval Rules (configurable per tenant, replaces hardcoded rules in V1 for admin)
        Schema::create('approval_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->integer('priority')->default(100); // lower = evaluated first
            $table->boolean('is_active')->default(true);
            // Conditions (JSON for flexibility)
            $table->json('conditions'); // e.g. {"risk_level": "high", "environment": "prod"}
            // Steps configuration (JSON array of step definitions)
            $table->json('steps_config');
            $table->uuid('created_by');
            $table->uuid('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'priority', 'is_active']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('restrict');
        });

        // Notification log
        Schema::create('notification_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('exception_request_id')->nullable();
            $table->uuid('recipient_id');
            $table->string('channel')->default('email'); // email, in_app, slack
            $table->string('event_type'); // state_transition, approval_pending, expiring, escalated, etc.
            $table->string('subject')->nullable();
            $table->string('status')->default('sent'); // sent, failed, bounced
            $table->timestamp('sent_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'exception_request_id']);
            $table->index(['tenant_id', 'recipient_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_logs');
        Schema::dropIfExists('approval_rules');
        Schema::dropIfExists('audit_logs');
    }
};

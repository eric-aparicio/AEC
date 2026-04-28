<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_units', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->uuid('head_user_id')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('restrict');
        });

        Schema::create('vendors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name');
            $table->string('contact_email')->nullable();
            $table->string('nda_status')->nullable(); // signed, pending, expired
            $table->date('nda_expiry_date')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('restrict');
        });

        Schema::create('assets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('type'); // system, application, server, database, policy, control, service_account, codebase
            $table->string('name');
            $table->text('description')->nullable();
            $table->uuid('owner_id')->nullable();
            $table->string('criticality')->default('medium'); // low, medium, high, critical
            $table->string('environment')->default('prod'); // prod, pre, qa, dev
            $table->string('external_id')->nullable(); // CMDB integration
            $table->json('attributes')->nullable(); // polymorphic extra fields
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'type']);
            $table->index(['tenant_id', 'criticality']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assets');
        Schema::dropIfExists('vendors');
        Schema::dropIfExists('business_units');
    }
};

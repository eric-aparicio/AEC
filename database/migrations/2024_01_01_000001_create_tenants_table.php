<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('domain')->nullable()->unique();
            $table->string('plan')->default('starter'); // starter, business, enterprise
            $table->integer('max_active_exceptions')->default(50);
            $table->integer('max_users')->default(25);
            $table->integer('max_approval_rules')->default(5);
            $table->integer('max_extensions_default')->default(2);
            $table->integer('data_retention_years')->default(5);
            $table->integer('periodic_review_days')->default(30);
            $table->boolean('is_active')->default(true);
            $table->json('settings')->nullable(); // SSO config, notification prefs, etc.
            $table->string('timezone')->default('UTC');
            $table->string('locale')->default('en');
            $table->timestamp('onboarded_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};

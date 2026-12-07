<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exception_requests', function (Blueprint $table) {
            // Last time security confirmed an active exception is still needed
            $table->timestamp('last_periodic_review_at')->nullable()->after('break_glass_incident_flag');
            $table->uuid('last_periodic_reviewer_id')->nullable()->after('last_periodic_review_at');
        });
    }

    public function down(): void
    {
        Schema::table('exception_requests', function (Blueprint $table) {
            $table->dropColumn(['last_periodic_review_at', 'last_periodic_reviewer_id']);
        });
    }
};

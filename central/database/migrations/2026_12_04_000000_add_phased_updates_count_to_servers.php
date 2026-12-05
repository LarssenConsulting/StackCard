<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            // Upgrades held back by Ubuntu's phased rollout (apt_updates.phased, agent 0.9): not pending,
            // shown apart. Null = unknown (agent < 0.9 or no valid section yet).
            $table->unsignedInteger('phased_updates_count')->nullable()->after('security_updates_count');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('phased_updates_count');
        });
    }
};

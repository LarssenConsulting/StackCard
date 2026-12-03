<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            // OpenSSH summary from the `ssh` section (App\Support\SshStatus); null = unknown.
            $table->string('ssh_version', 16)->nullable()->after('firewall_engines');
            $table->boolean('ssh_pq_kex')->nullable()->after('ssh_version');
            $table->boolean('ssh_rsa')->nullable()->after('ssh_pq_kex');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['ssh_version', 'ssh_pq_kex', 'ssh_rsa']);
        });
    }
};

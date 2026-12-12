<?php

use App\Models\Server;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            // IPv6 the kernel would use to go out (agent 0.10); NULL for an older agent or a server without IPv6.
            $table->string('primary_ipv6', 45)->nullable()->after('primary_ip');
            // agent_version as a number (major·10⁶ + minor·10³ + patch) so 0.10.0 sorts after 0.9.1.
            $table->unsignedBigInteger('agent_version_rank')->nullable()->after('agent_version');
        });

        foreach (DB::table('servers')->whereNotNull('agent_version')->get(['id', 'agent_version']) as $row) {
            DB::table('servers')->where('id', $row->id)->update(['agent_version_rank' => Server::versionRank($row->agent_version)]);
        }
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['primary_ipv6', 'agent_version_rank']);
        });
    }
};

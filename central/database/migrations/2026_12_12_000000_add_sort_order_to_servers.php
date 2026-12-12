<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Order of the server list, set by hand by admins and the same for everyone. Starts as the alphabetical
        // order the list had until now; a new server goes to the end (Server `creating` hook).
        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedInteger('sort_order')->default(0)->index()->after('ansible_excluded');
        });

        $position = 0;
        foreach (DB::table('servers')->orderBy('name')->orderBy('id')->pluck('id') as $id) {
            DB::table('servers')->where('id', $id)->update(['sort_order' => ++$position]);
        }
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropIndex(['sort_order']);
            $table->dropColumn('sort_order');
        });
    }
};

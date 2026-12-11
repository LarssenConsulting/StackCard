<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Debian version of the installed apache2 package (2.4.58-1ubuntu8.5), from the packages section:
        // `apache2 -v` alone does not tell whether Ubuntu's patches are applied. NULL = unknown or not installed.
        Schema::table('servers', function (Blueprint $table) {
            $table->string('apache_package_version', 255)->nullable()->after('apache_version');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('apache_package_version');
        });
    }
};

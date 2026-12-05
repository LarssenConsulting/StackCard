<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One installed PHP branch of a server (App\Support\PhpVersions), rebuilt at each inventory from the
        // packages, php and apt_sources sections; never edited by hand.
        Schema::create('server_php_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('branch', 16)->index();
            $table->string('php_version', 64)->nullable();
            $table->string('package_version', 255)->nullable();
            $table->json('sapis');
            $table->string('origin', 16);
            $table->string('origin_detail', 255)->nullable();
            $table->string('support_basis', 16);
            $table->date('supported_until')->nullable()->index();
            $table->timestamps();

            $table->unique(['server_id', 'branch']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_php_versions');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What changed in dpkg between two packages sections (App\Support\PackageHistory). Kept without limit:
        // the section states it is derived from are pruned after 30 days.
        Schema::create('package_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_section_id')->nullable()->constrained()->nullOnDelete();
            $table->string('package', 255);
            $table->string('arch', 32);
            $table->string('change', 16);
            $table->string('from_version', 255)->nullable();
            $table->string('to_version', 255)->nullable();
            $table->boolean('security')->nullable();
            $table->timestamp('installed_at')->nullable();
            $table->timestamp('detected_at');
            $table->index(['server_id', 'detected_at']);
            $table->index('detected_at');
            $table->index('package');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_changes');
    }
};

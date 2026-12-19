<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When the image a container runs was built (docker section, agent ≥ 0.5).
        Schema::table('docker_containers', function (Blueprint $table) {
            $table->timestamp('image_created_at')->nullable()->after('image_pulled_digest');
        });

        // Version label and build date of the newer image on the registry, read once per new digest
        // (details_digest), and only for a tag a container is behind on.
        Schema::table('docker_image_checks', function (Blueprint $table) {
            $table->string('remote_version', 128)->nullable()->after('remote_digest');
            $table->timestamp('remote_created_at')->nullable()->after('remote_version');
            $table->string('details_digest', 71)->nullable()->after('remote_created_at');
        });
    }

    public function down(): void
    {
        Schema::table('docker_image_checks', function (Blueprint $table) {
            $table->dropColumn(['remote_version', 'remote_created_at', 'details_digest']);
        });
        Schema::table('docker_containers', function (Blueprint $table) {
            $table->dropColumn('image_created_at');
        });
    }
};

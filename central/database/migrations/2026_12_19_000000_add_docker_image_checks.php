<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the container runs (registry digest of its image), the digest of the image now tagged with the
        // same name on the server, and its normalised reference (docker.io/library/nginx:1.27).
        Schema::table('docker_containers', function (Blueprint $table) {
            $table->string('image_reference', 512)->nullable()->after('image');
            $table->string('image_digest', 71)->nullable()->after('image_reference');
            $table->string('image_pulled_digest', 71)->nullable()->after('image_digest');
            $table->index('image_reference');
        });

        // Digest the registry gives for each referenced tag (App\Console\Commands\CheckDockerImages).
        Schema::create('docker_image_checks', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 512)->unique();
            $table->string('remote_digest', 71)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('docker_image_checks');
        Schema::table('docker_containers', function (Blueprint $table) {
            $table->dropIndex(['image_reference']);
            $table->dropColumn(['image_reference', 'image_digest', 'image_pulled_digest']);
        });
    }
};

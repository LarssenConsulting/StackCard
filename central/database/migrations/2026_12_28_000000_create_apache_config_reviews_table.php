<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One AI review of a server's Apache configuration (App\Jobs\RunApacheConfigReview).
        Schema::create('apache_config_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 16);
            $table->string('driver', 8);
            $table->string('model', 64);
            $table->string('input_sha256', 64)->nullable();
            $table->text('summary')->nullable();
            $table->json('findings')->nullable();
            $table->json('proposed_files')->nullable();
            $table->json('usage')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['server_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apache_config_reviews');
    }
};

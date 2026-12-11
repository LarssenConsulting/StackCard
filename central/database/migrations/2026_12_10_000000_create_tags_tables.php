<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tags typed by admins and put on servers by hand; each one is the Ansible group `tag_<slug>`.
        // The slug never changes after creation (App\Models\Tag), so playbooks keep matching.
        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();
            $table->string('slug', 48)->unique();
            $table->string('color', 16)->nullable();
            $table->timestamps();
        });

        Schema::create('server_tag', function (Blueprint $table) {
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->primary(['server_id', 'tag_id']);
            $table->index('tag_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_tag');
        Schema::dropIfExists('tags');
    }
};

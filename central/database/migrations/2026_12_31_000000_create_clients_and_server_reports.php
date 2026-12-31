<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The customer a server belongs to, shown on its reports (logo) and used to filter the list.
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('logo_path')->nullable();
            $table->string('rssi_name', 120)->nullable();
            $table->string('rssi_email', 190)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::table('servers', function (Blueprint $table) {
            $table->foreignId('client_id')->nullable()->after('notes')->constrained()->nullOnDelete();
        });

        // A PDF report generated for a server (App\Actions\GenerateServerReports), file on the private disk.
        Schema::create('server_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('audience', 8);
            $table->date('period_from');
            $table->date('period_to');
            $table->string('path');
            $table->unsignedInteger('size');
            $table->timestamps();
            $table->index(['server_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_reports');
        Schema::table('servers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('client_id');
        });
        Schema::dropIfExists('clients');
    }
};

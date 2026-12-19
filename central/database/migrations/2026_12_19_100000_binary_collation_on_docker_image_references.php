<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Binary collation (MySQL): Docker tags are case-sensitive (`V2` is not `v2`), so two references that differ
    // only by case must not share one registry check, nor collide on its unique key.
    public function up(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        DB::statement('alter table `docker_containers` modify `image_reference` varchar(512) character set utf8mb4 collate utf8mb4_bin null');
        DB::statement('alter table `docker_image_checks` modify `reference` varchar(512) character set utf8mb4 collate utf8mb4_bin not null');
    }

    public function down(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        DB::statement('alter table `docker_containers` modify `image_reference` varchar(512) character set utf8mb4 collate utf8mb4_unicode_ci null');
        DB::statement('alter table `docker_image_checks` modify `reference` varchar(512) character set utf8mb4 collate utf8mb4_unicode_ci not null');
    }
};

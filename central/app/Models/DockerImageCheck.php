<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The digest a public registry gives for one tag (docker.io/library/nginx:1.27), refreshed by discover:check-docker-images. */
class DockerImageCheck extends Model
{
    protected $fillable = ['reference', 'remote_digest', 'remote_version', 'remote_created_at', 'details_digest', 'checked_at', 'error'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime', 'remote_created_at' => 'datetime'];
    }
}

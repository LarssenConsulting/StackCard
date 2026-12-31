<?php

namespace App\Policies;

use App\Models\Server;
use App\Models\User;

/**
 * Every account sees, creates and edits servers (admin-only fields are guarded in the form); deleting one takes its
 * whole history with it (inventories, sections, package history, reviews, admin-only reports): admins only.
 */
class ServerPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Server $server): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Server $server): bool
    {
        return true;
    }

    public function delete(User $user, Server $server): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}

<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\User;

/** Admins only. */
class ClientPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, Client $record): bool
    {
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, Client $record): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, Client $record): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}

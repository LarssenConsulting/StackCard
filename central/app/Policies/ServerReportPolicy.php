<?php

namespace App\Policies;

use App\Models\ServerReport;
use App\Models\User;

/** Admins only. */
class ServerReportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, ServerReport $record): bool
    {
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, ServerReport $record): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, ServerReport $record): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}

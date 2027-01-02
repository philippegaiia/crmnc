<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Read by staff only; rows are written by CompanyStatusService and never changed.
 */
class CommercialStatusHistoryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->role !== UserRole::Adherent;
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user): bool
    {
        return false;
    }

    public function delete(User $user): bool
    {
        return false;
    }
}

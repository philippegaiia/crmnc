<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Activity;
use App\Models\User;

/**
 * The association's own notes: staff read them, managers write them, members never see them.
 */
class ActivityPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->role !== UserRole::Adherent;
    }

    public function view(User $user, Activity $activity): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->is_active && $user->role->isAssociationManager();
    }

    public function update(User $user, Activity $activity): bool
    {
        return $this->create($user);
    }

    public function delete(User $user, Activity $activity): bool
    {
        return $user->is_active && $user->role === UserRole::Admin;
    }
}

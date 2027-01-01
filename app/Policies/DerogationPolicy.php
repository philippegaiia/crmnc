<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Derogation;
use App\Models\User;

class DerogationPolicy
{
    /**
     * Association staff see every derogation; members see theirs from their ingredient.
     */
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->role !== UserRole::Adherent;
    }

    public function view(User $user, Derogation $derogation): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Only administrators and scientific evaluators grant and lift derogations (BUILD_SPEC §3).
     */
    public function grant(User $user): bool
    {
        return $user->is_active && in_array($user->role, [UserRole::Admin, UserRole::Evaluateur], true);
    }

    public function lift(User $user, Derogation $derogation): bool
    {
        return $this->grant($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Derogation $derogation): bool
    {
        return false;
    }

    public function delete(User $user, Derogation $derogation): bool
    {
        return false;
    }

    public function restore(User $user, Derogation $derogation): bool
    {
        return false;
    }

    public function forceDelete(User $user, Derogation $derogation): bool
    {
        return false;
    }
}

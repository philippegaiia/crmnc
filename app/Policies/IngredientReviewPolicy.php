<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\IngredientReview;
use App\Models\User;

class IngredientReviewPolicy
{
    /**
     * Association staff can see the review queue; adherents follow their reviews from their ingredient.
     */
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->role !== UserRole::Adherent;
    }

    public function view(User $user, IngredientReview $ingredientReview): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Only administrators and scientific evaluators take review decisions (BUILD_SPEC §3).
     */
    public function decide(User $user, IngredientReview $ingredientReview): bool
    {
        return $user->is_active && in_array($user->role, [UserRole::Admin, UserRole::Evaluateur], true);
    }

    /**
     * Reviews are created only by the submission service.
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Reviews change only through the decision service.
     */
    public function update(User $user, IngredientReview $ingredientReview): bool
    {
        return false;
    }

    public function delete(User $user, IngredientReview $ingredientReview): bool
    {
        return false;
    }

    public function restore(User $user, IngredientReview $ingredientReview): bool
    {
        return false;
    }

    public function forceDelete(User $user, IngredientReview $ingredientReview): bool
    {
        return false;
    }
}

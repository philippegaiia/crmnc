<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\FormulaEvaluation;
use App\Models\User;

class FormulaEvaluationPolicy
{
    /**
     * Association staff see the queue; members follow their evaluation from their formula version.
     */
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->role !== UserRole::Adherent;
    }

    public function view(User $user, FormulaEvaluation $formulaEvaluation): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Only administrators and scientific evaluators evaluate formulas (BUILD_SPEC §3).
     */
    public function evaluate(User $user, FormulaEvaluation $formulaEvaluation): bool
    {
        return $user->is_active && in_array($user->role, [UserRole::Admin, UserRole::Evaluateur], true);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, FormulaEvaluation $formulaEvaluation): bool
    {
        return false;
    }

    public function delete(User $user, FormulaEvaluation $formulaEvaluation): bool
    {
        return false;
    }

    public function restore(User $user, FormulaEvaluation $formulaEvaluation): bool
    {
        return false;
    }

    public function forceDelete(User $user, FormulaEvaluation $formulaEvaluation): bool
    {
        return false;
    }
}

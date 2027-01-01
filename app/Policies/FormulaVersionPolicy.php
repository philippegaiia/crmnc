<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Derogation;
use App\Models\FormulaVersion;
use App\Models\User;
use App\Services\CompanyAccessService;

class FormulaVersionPolicy
{
    public function __construct(private CompanyAccessService $companyAccess) {}

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->is_active;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, FormulaVersion $formulaVersion): bool
    {
        return $this->companyAccess->canAccessCompanyId($user, $formulaVersion->formula->company_id);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->is_active && $user->role !== UserRole::Evaluateur;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, FormulaVersion $formulaVersion): bool
    {
        return $formulaVersion->submitted_at === null && $this->canWrite($user, $formulaVersion);
    }

    /**
     * Submit the version for scientific evaluation (BUILD_SPEC §3: the member's company, admins and gestionnaires).
     */
    public function submit(User $user, FormulaVersion $formulaVersion): bool
    {
        return $formulaVersion->submitted_at === null && $this->canWrite($user, $formulaVersion);
    }

    /**
     * Start a new draft version copied from this one.
     */
    public function createVersion(User $user, FormulaVersion $formulaVersion): bool
    {
        return $this->canWrite($user, $formulaVersion);
    }

    private function canWrite(User $user, FormulaVersion $formulaVersion): bool
    {
        return $this->view($user, $formulaVersion) && $user->role !== UserRole::Evaluateur;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, FormulaVersion $formulaVersion): bool
    {
        return $this->update($user, $formulaVersion)
            && ! Derogation::existsFor('formula_version_id', $formulaVersion->getKey())
            && ! Derogation::query()->whereIn('formula_line_id', $formulaVersion->lines()->select('id'))->exists();
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, FormulaVersion $formulaVersion): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, FormulaVersion $formulaVersion): bool
    {
        return false;
    }
}

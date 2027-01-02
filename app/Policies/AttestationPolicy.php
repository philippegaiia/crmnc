<?php

namespace App\Policies;

use App\Enums\AttestationStatus;
use App\Enums\UserRole;
use App\Models\Attestation;
use App\Models\User;
use App\Services\CompanyAccessService;

class AttestationPolicy
{
    public function __construct(private CompanyAccessService $companyAccess) {}

    public function viewAny(User $user): bool
    {
        return $user->is_active;
    }

    public function view(User $user, Attestation $attestation): bool
    {
        return $this->companyAccess->canAccessCompanyId($user, $attestation->company_id);
    }

    /**
     * Members can't download an attestation that is no longer in force.
     */
    public function download(User $user, Attestation $attestation): bool
    {
        return $this->view($user, $attestation)
            && ($user->role !== UserRole::Adherent || $attestation->status === AttestationStatus::Issued);
    }

    public function issue(User $user): bool
    {
        return $user->is_active && $user->role->isAssociationManager();
    }

    public function replace(User $user, Attestation $attestation): bool
    {
        return $this->issue($user);
    }

    public function revoke(User $user, Attestation $attestation): bool
    {
        return $this->issue($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Attestation $attestation): bool
    {
        return false;
    }

    public function delete(User $user, Attestation $attestation): bool
    {
        return false;
    }

    public function restore(User $user, Attestation $attestation): bool
    {
        return false;
    }

    public function forceDelete(User $user, Attestation $attestation): bool
    {
        return false;
    }
}

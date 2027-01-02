<?php

namespace App\Policies;

use App\Enums\MembershipStatus;
use App\Models\Membership;
use App\Models\User;
use App\Services\CompanyAccessService;

class MembershipPolicy
{
    public function __construct(private CompanyAccessService $companyAccess) {}

    public function viewAny(User $user): bool
    {
        return $user->is_active;
    }

    public function view(User $user, Membership $membership): bool
    {
        return $this->companyAccess->canAccessCompanyId($user, $membership->company_id);
    }

    public function create(User $user): bool
    {
        return $user->is_active && $user->role->isAssociationManager();
    }

    /**
     * Who may act on a membership; the services decide what its status allows.
     */
    public function update(User $user, Membership $membership): bool
    {
        return $this->create($user);
    }

    public function delete(User $user, Membership $membership): bool
    {
        return $this->create($user) && $membership->status === MembershipStatus::Pending && ! $membership->payments()->exists();
    }

    public function restore(User $user, Membership $membership): bool
    {
        return false;
    }

    public function forceDelete(User $user, Membership $membership): bool
    {
        return false;
    }
}

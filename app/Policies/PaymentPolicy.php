<?php

namespace App\Policies;

use App\Models\Payment;
use App\Models\User;
use App\Services\CompanyAccessService;

class PaymentPolicy
{
    public function __construct(private CompanyAccessService $companyAccess) {}

    public function viewAny(User $user): bool
    {
        return $user->is_active;
    }

    public function view(User $user, Payment $payment): bool
    {
        return $payment->membership !== null && $this->companyAccess->canAccessCompanyId($user, $payment->membership->company_id);
    }

    public function create(User $user): bool
    {
        return $user->is_active && $user->role->isAssociationManager();
    }

    public function cancel(User $user, Payment $payment): bool
    {
        return $this->create($user);
    }

    public function update(User $user, Payment $payment): bool
    {
        return false;
    }

    public function delete(User $user, Payment $payment): bool
    {
        return false;
    }

    public function restore(User $user, Payment $payment): bool
    {
        return false;
    }

    public function forceDelete(User $user, Payment $payment): bool
    {
        return false;
    }
}

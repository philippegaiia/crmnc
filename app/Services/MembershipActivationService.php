<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The only way a membership becomes active or ends early. Payments play no part in it.
 */
class MembershipActivationService
{
    public function __construct(
        private readonly MembershipService $memberships,
        private readonly CompanyStatusService $companyStatus,
        private readonly FollowUpNotifier $notifier,
    ) {}

    public function activate(Membership $membership, User $actor): Membership
    {
        Gate::forUser($actor)->authorize('update', $membership);

        return DB::transaction(function () use ($membership, $actor): Membership {
            $this->memberships->lockCompany($membership->company_id);
            $fresh = Membership::query()->whereKey($membership->getKey())->firstOrFail();
            $this->memberships->ensureNoOverlap($fresh);

            $activated = $this->transition($fresh, MembershipStatus::Pending, [
                'status' => MembershipStatus::Active,
                'activated_at' => now(),
                'activated_by' => $actor->getKey(),
            ]);
            $this->companyStatus->convert(Company::query()->withTrashed()->whereKey($fresh->company_id)->firstOrFail(), $actor, 'Adhésion activée');

            $this->notifier->membershipActivated($activated, $actor);

            return $activated;
        });
    }

    public function terminate(Membership $membership, User $actor, mixed $terminatedOn, string $reason): Membership
    {
        Gate::forUser($actor)->authorize('update', $membership);

        return DB::transaction(function () use ($membership, $actor, $terminatedOn, $reason): Membership {
            $fresh = Membership::query()->whereKey($membership->getKey())->firstOrFail();
            $today = ParisCalendar::today();
            $earliest = $fresh->starts_on->greaterThan($today) ? $today : $fresh->starts_on;
            $latest = $fresh->ends_on->lessThan($today) ? $fresh->ends_on : $today;

            $validated = Validator::make(['terminated_on' => $terminatedOn, 'termination_reason' => trim($reason)], [
                'terminated_on' => ['required', 'date', 'after_or_equal:'.$earliest->toDateString(), 'before_or_equal:'.$latest->toDateString()],
                'termination_reason' => ['required', 'string', 'max:5000'],
            ], [
                'terminated_on.after_or_equal' => 'La date de résiliation ne peut pas précéder le '.$earliest->format('d/m/Y').'.',
                'terminated_on.before_or_equal' => 'La date de résiliation ne peut pas dépasser le '.$latest->format('d/m/Y').'.',
            ])->validate();

            return $this->transition($fresh, MembershipStatus::Active, [
                'status' => MembershipStatus::Terminated,
                'terminated_by' => $actor->getKey(),
                ...$validated,
            ]);
        });
    }

    /**
     * Conditional update, so a decision made meanwhile by someone else is never overwritten.
     *
     * @param  array<string, mixed>  $changes
     */
    private function transition(Membership $membership, MembershipStatus $from, array $changes): Membership
    {
        $updatedRows = Membership::query()
            ->whereKey($membership->getKey())
            ->where('status', $from)
            ->update([...$changes, 'updated_at' => now()]);

        if ($updatedRows === 0) {
            throw ValidationException::withMessages([
                'membership' => "Cette action n'est pas possible au statut « {$membership->status->getLabel()} ».",
            ]);
        }

        return $membership->refresh();
    }
}

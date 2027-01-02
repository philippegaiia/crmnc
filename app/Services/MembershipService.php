<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Services\Concerns\NormalizesAmounts;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Prepares memberships: their period, amount due and the rule that periods of a company never overlap.
 */
class MembershipService
{
    use NormalizesAmounts;

    public function __construct(private readonly SettingsService $settings) {}

    public function defaultFee(): ?string
    {
        return $this->settings->membershipFee();
    }

    /**
     * The day after the company's latest period, so that renewing early loses no day; otherwise today.
     * A membership terminated before it began covered no day, so it doesn't count.
     */
    public function proposedStart(Company $company): CarbonImmutable
    {
        $today = ParisCalendar::today();
        $latestEnd = Membership::query()
            ->where('company_id', $company->getKey())
            ->get()
            ->filter(fn (Membership $membership): bool => $this->lastCoveredDay($membership) >= $membership->starts_on->toDateString())
            ->map(fn (Membership $membership): string => $this->lastCoveredDay($membership))
            ->max();

        return $latestEnd === null || $latestEnd < $today->toDateString()
            ? $today
            : CarbonImmutable::parse($latestEnd)->addDay();
    }

    public function endFor(CarbonInterface $start, ?int $months = null): CarbonImmutable
    {
        $anniversary = $start->toImmutable()->addMonthsNoOverflow($months ?? $this->settings->membershipMonths());

        return $anniversary->day === $start->day ? $anniversary->subDay() : $anniversary;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Company $company, User $actor, array $data): Membership
    {
        Gate::forUser($actor)->authorize('create', Membership::class);

        $values = $this->validate($data, withStart: true);

        return DB::transaction(function () use ($company, $values): Membership {
            $this->lockCompany($company->getKey());
            $membership = new Membership(['company_id' => $company->getKey(), ...$values]);
            $this->ensureNoOverlap($membership);
            $membership->save();

            return $membership;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Membership $membership, User $actor, array $data): Membership
    {
        Gate::forUser($actor)->authorize('update', $membership);

        return DB::transaction(function () use ($membership, $data): Membership {
            $this->lockCompany($membership->company_id);
            $fresh = Membership::query()->whereKey($membership->getKey())->lockForUpdate()->firstOrFail();
            $fresh->fill($this->validate($data, withStart: array_key_exists('starts_on', $data), months: $this->durationOf($fresh)));
            $this->ensureNoOverlap($fresh);
            $fresh->save();

            return $fresh;
        });
    }

    public function delete(Membership $membership, User $actor): void
    {
        Gate::forUser($actor)->authorize('update', $membership);

        DB::transaction(fn (): ?bool => Membership::query()->whereKey($membership->getKey())->lockForUpdate()->firstOrFail()->delete());
    }

    public function ensureNoOverlap(Membership $membership): void
    {
        $start = $membership->starts_on->toDateString();
        $end = $this->lastCoveredDay($membership);

        $conflict = Membership::query()
            ->where('company_id', $membership->company_id)
            ->when($membership->exists, fn ($query) => $query->whereKeyNot($membership->getKey()))
            ->get()
            ->first(fn (Membership $other): bool => $this->lastCoveredDay($other) >= $other->starts_on->toDateString()
                && $other->starts_on->toDateString() <= $end
                && $this->lastCoveredDay($other) >= $start);

        if ($conflict !== null) {
            throw ValidationException::withMessages([
                'starts_on' => "Cette période chevauche l'adhésion {$conflict->periodLabel()} de la même société.",
            ]);
        }
    }

    /**
     * Writes about one company's memberships wait for each other, so two periods can't be accepted at once.
     */
    public function lockCompany(int $companyId): void
    {
        Company::query()->withTrashed()->whereKey($companyId)->lockForUpdate()->first();
    }

    /**
     * A terminated membership counts up to its termination date; before its start date, it covers nothing.
     */
    private function lastCoveredDay(Membership $membership): string
    {
        return ($membership->status === MembershipStatus::Terminated && $membership->terminated_on !== null
            ? $membership->terminated_on
            : $membership->ends_on)->toDateString();
    }

    /**
     * The duration agreed when the membership was created; a later change of the setting never applies to it.
     */
    private function durationOf(Membership $membership): ?int
    {
        foreach (range(1, SettingsService::MAX_MEMBERSHIP_MONTHS) as $months) {
            if ($this->endFor($membership->starts_on, $months)->isSameDay($membership->ends_on)) {
                return $months;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validate(array $data, bool $withStart, ?int $months = null): array
    {
        $data['amount_due'] = self::normalizeAmount($data['amount_due'] ?? null);
        $validated = Validator::make($data, [
            'amount_due' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
            ...($withStart ? ['starts_on' => ['required', 'date', 'after:2000-01-01', 'before:2100-01-01']] : []),
        ])->validate();

        if ($withStart) {
            $start = CarbonImmutable::parse($validated['starts_on'])->startOfDay();
            $validated['starts_on'] = $start;
            $validated['ends_on'] = $this->endFor($start, $months);
        }

        return $validated;
    }
}

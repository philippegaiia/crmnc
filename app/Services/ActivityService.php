<?php

namespace App\Services;

use App\Enums\ActivityNature;
use App\Enums\ActivityStatus;
use App\Enums\ActivityType;
use App\Enums\UserRole;
use App\Models\Activity;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Records what was done with a company and the tasks still to do.
 */
class ActivityService
{
    public function __construct(
        private readonly FollowUpNotifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function record(Company $company, User $actor, array $data): Activity
    {
        return $this->store($company, $actor, [
            ...$this->validate($company->id, $data, $this->doneRules()),
            'nature' => ActivityNature::Event,
            'status' => ActivityStatus::Done,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function plan(Company $company, User $actor, array $data): Activity
    {
        $task = $this->store($company, $actor, [
            ...$this->validate($company->id, $data, $this->taskRules()),
            'nature' => ActivityNature::Task,
            'status' => ActivityStatus::ToDo,
        ]);
        $this->notifier->taskAssigned($task, $actor);

        return $task;
    }

    /**
     * Correct an entry. Finishing or cancelling a task has its own action.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Activity $activity, User $actor, array $data): Activity
    {
        Gate::forUser($actor)->authorize('update', $activity);

        return DB::transaction(function () use ($activity, $actor, $data): Activity {
            $fresh = Activity::query()->whereKey($activity->getKey())->firstOrFail();

            if ($fresh->status === ActivityStatus::Cancelled) {
                throw ValidationException::withMessages(['activity' => 'Une tâche annulée ne peut plus être modifiée.']);
            }

            $fresh->fill($this->validate($fresh->company_id, $data, $fresh->isOpen()
                ? [...$this->taskRules($fresh->owner_id), 'status' => ['required', Rule::enum(ActivityStatus::class)->only(ActivityStatus::open())]]
                : $this->doneRules()));
            $changes = $fresh->getDirty();
            $seenStatus = $fresh->getRawOriginal('status');

            if ($changes !== [] && Activity::query()->whereKey($fresh->getKey())->where('status', $seenStatus)->update([...$changes, 'updated_at' => now()]) === 0) {
                throw ValidationException::withMessages(['activity' => "Quelqu'un vient de terminer ou d'annuler cette tâche."]);
            }

            $fresh->refresh();

            if ($fresh->isOpen() && array_key_exists('owner_id', $changes)) {
                $this->notifier->taskAssigned($fresh, $actor);
            }

            return $fresh;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $next  The task to plan in the same step; it keeps the contact, product and campaign.
     */
    public function complete(Activity $task, User $actor, array $data, ?array $next = null): Activity
    {
        Gate::forUser($actor)->authorize('update', $task);

        $validated = Validator::make($data, Arr::only($this->doneRules(), ['done_on']) + ['comment' => ['nullable', 'string', 'max:5000']], $this->messages())->validate();

        return DB::transaction(function () use ($task, $actor, $validated, $next): Activity {
            $this->close($task, ['status' => ActivityStatus::Done, ...$validated]);
            $task->refresh();

            if ($next !== null) {
                $this->plan($task->company()->withTrashed()->firstOrFail(), $actor, [...$task->only(['contact_id', 'product_id', 'campaign']), ...$next]);
            }

            return $task;
        });
    }

    public function cancel(Activity $task, User $actor): Activity
    {
        Gate::forUser($actor)->authorize('update', $task);

        $this->close($task, ['status' => ActivityStatus::Cancelled]);

        return $task->refresh();
    }

    /**
     * People who can be given a task.
     *
     * @return Builder<User>
     */
    public static function possibleOwners(?int $currentOwnerId = null): Builder
    {
        return User::query()->where(fn (Builder $query): Builder => $query
            ->where(fn (Builder $active): Builder => $active->where('is_active', true)->whereIn('role', [UserRole::Admin, UserRole::Gestionnaire]))
            ->when($currentOwnerId !== null, fn (Builder $active): Builder => $active->orWhere('id', $currentOwnerId)));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function store(Company $company, User $actor, array $values): Activity
    {
        Gate::forUser($actor)->authorize('create', Activity::class);

        return Activity::query()->create([...$values, 'company_id' => $company->getKey(), 'created_by' => $actor->getKey()]);
    }

    /**
     * Conditional update, so that a task is finished or cancelled only once.
     *
     * @param  array<string, mixed>  $changes
     */
    private function close(Activity $task, array $changes): void
    {
        $updatedRows = Activity::query()->whereKey($task->getKey())->open()->update([...$changes, 'updated_at' => now()]);

        if ($updatedRows === 0) {
            throw ValidationException::withMessages(['activity' => 'Cette tâche est déjà terminée ou annulée.']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validate(int $companyId, array $data, array $rules): array
    {
        $data['campaign'] = trim((string) ($data['campaign'] ?? '')) ?: null;
        $ofCompany = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $companyId);

        return Validator::make($data, [
            'type' => ['required', Rule::enum(ActivityType::class)],
            'contact_id' => ['nullable', 'integer', $ofCompany('contacts')],
            'product_id' => ['nullable', 'integer', $ofCompany('products')],
            'campaign' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'max:5000'],
            ...$rules,
        ], $this->messages())->validate();
    }

    /**
     * @return array<string, mixed>
     */
    private function doneRules(): array
    {
        return ['done_on' => ['required', 'date', 'after:2000-01-01', 'before_or_equal:'.ParisCalendar::today()->toDateString()]];
    }

    /**
     * @return array<string, mixed>
     */
    private function taskRules(?int $currentOwnerId = null): array
    {
        return [
            'planned_on' => ['required', 'date', 'after:2000-01-01', 'before:2100-01-01'],
            'owner_id' => ['required', 'integer', Rule::in(self::possibleOwners($currentOwnerId)->pluck('id'))],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'done_on.before_or_equal' => 'La date ne peut pas être dans le futur.',
            'contact_id.exists' => 'Ce contact appartient à une autre société.',
            'product_id.exists' => 'Ce produit appartient à une autre société.',
            'owner_id.in' => 'Choisissez un administrateur ou un gestionnaire actif.',
        ];
    }
}

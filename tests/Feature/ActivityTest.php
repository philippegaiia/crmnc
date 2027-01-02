<?php

use App\Enums\ActivityNature;
use App\Enums\ActivityStatus;
use App\Enums\ActivityType;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Product;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo('2027-03-15 12:00:00');
    $this->manager = User::factory()->gestionnaire()->create();
    $this->company = Company::factory()->create();
    $this->activities = app(ActivityService::class);
    $this->plan = fn (array $data = []): Activity => $this->activities->plan($this->company, $this->manager, [
        'type' => ActivityType::FollowUp, 'planned_on' => '2027-03-20', 'owner_id' => $this->manager->getKey(), ...$data,
    ]);
});

it('records something done', function () {
    $contact = Contact::factory()->for($this->company)->create();
    $product = Product::factory()->for($this->company)->create();

    $activity = $this->activities->record($this->company, $this->manager, [
        'type' => 'appel', 'done_on' => '2027-03-14', 'contact_id' => $contact->getKey(), 'product_id' => $product->getKey(),
        'campaign' => ' Développement Espagne ', 'comment' => 'Intéressée',
    ]);

    expect($activity->refresh())
        ->nature->toBe(ActivityNature::Event)
        ->status->toBe(ActivityStatus::Done)
        ->type->toBe(ActivityType::Call)
        ->campaign->toBe('Développement Espagne')
        ->contact_id->toBe($contact->getKey())
        ->created_by->toBe($this->manager->getKey());
});

it('refuses an activity done tomorrow in Paris, and accepts today after midnight', function () {
    $this->travelTo('2027-03-14 23:30:00');

    expect($this->activities->record($this->company, $this->manager, ['type' => 'appel', 'done_on' => '2027-03-15'])->exists)->toBeTrue()
        ->and(fn () => $this->activities->record($this->company, $this->manager, ['type' => 'appel', 'done_on' => '2027-03-16']))->toThrow(ValidationException::class);
});

it('requires a due date and an active manager for a task', function (array $data) {
    if (($data['owner_id'] ?? null) === 'evaluateur') {
        $data['owner_id'] = User::factory()->evaluateur()->create()->getKey();
    } elseif (($data['owner_id'] ?? null) === 'inactive') {
        $data['owner_id'] = User::factory()->admin()->create(['is_active' => false])->getKey();
    }

    expect(fn () => ($this->plan)($data))->toThrow(ValidationException::class)->and(Activity::query()->count())->toBe(0);
})->with([
    'no date' => [['planned_on' => null]],
    'no owner' => [['owner_id' => null]],
    'evaluator' => [['owner_id' => 'evaluateur']],
    'inactive owner' => [['owner_id' => 'inactive']],
    'unknown type' => [['type' => 'pigeon']],
]);

it('refuses a contact or product of another company', function (string $field) {
    $foreign = $field === 'contact_id' ? Contact::factory()->create() : Product::factory()->create();

    expect(fn () => ($this->plan)([$field => $foreign->getKey()]))->toThrow(ValidationException::class);
})->with(['contact_id', 'product_id']);

it('completes a task once and can plan the next one', function () {
    $task = ($this->plan)(['comment' => 'Avant', 'campaign' => 'Salon']);

    $this->activities->complete($task, $this->manager, ['done_on' => '2027-03-15', 'comment' => 'Accord de principe'], [
        'type' => 'appel', 'planned_on' => '2027-04-01', 'owner_id' => $this->manager->getKey(),
    ]);

    expect($task->refresh())->status->toBe(ActivityStatus::Done)->comment->toBe('Accord de principe')
        ->and($task->done_on->toDateString())->toBe('2027-03-15')
        ->and(Activity::query()->whereKeyNot($task->getKey())->sole())
        ->status->toBe(ActivityStatus::ToDo)->type->toBe(ActivityType::Call)->campaign->toBe('Salon')
        ->and(fn () => $this->activities->complete($task, $this->manager, ['done_on' => '2027-03-15']))->toThrow(ValidationException::class);
});

it('saves nothing when the next task is invalid', function () {
    $task = ($this->plan)();

    expect(fn () => $this->activities->complete($task, $this->manager, ['done_on' => '2027-03-15'], ['type' => 'appel']))->toThrow(ValidationException::class)
        ->and($task->refresh()->status)->toBe(ActivityStatus::ToDo);
});

it('cancels an open task only', function () {
    $task = ($this->plan)();
    $this->activities->cancel($task, $this->manager);

    expect($task->refresh()->status)->toBe(ActivityStatus::Cancelled)
        ->and(fn () => $this->activities->cancel($task, $this->manager))->toThrow(ValidationException::class)
        ->and(fn () => $this->activities->complete($task, $this->manager, ['done_on' => '2027-03-15']))->toThrow(ValidationException::class);
});

it('corrects an entry without changing what it is', function () {
    $task = ($this->plan)();
    $this->activities->update($task, $this->manager, [
        'type' => 'email', 'planned_on' => '2027-03-22', 'owner_id' => $this->manager->getKey(), 'status' => 'en_cours', 'nature' => 'evenement', 'company_id' => Company::factory()->create()->getKey(),
    ]);
    expect($task->refresh())->type->toBe(ActivityType::Email)->status->toBe(ActivityStatus::InProgress)->nature->toBe(ActivityNature::Task)->company_id->toBe($this->company->getKey())
        ->and(fn () => $this->activities->update($task, $this->manager, ['type' => 'email', 'planned_on' => '2027-03-22', 'owner_id' => $this->manager->getKey(), 'status' => 'terminee']))->toThrow(ValidationException::class);

    $this->activities->complete($task, $this->manager, ['done_on' => '2027-03-15']);
    $this->activities->update($task, $this->manager, ['type' => 'reunion', 'done_on' => '2027-03-14', 'comment' => 'Date corrigée']);
    expect($task->refresh())->type->toBe(ActivityType::Meeting)->status->toBe(ActivityStatus::Done)->and($task->done_on->toDateString())->toBe('2027-03-14');
});

it('keeps the owner of an old task when correcting it, even if they left', function () {
    $task = ($this->plan)();
    $this->manager->update(['is_active' => false]);

    $this->activities->update($task, User::factory()->admin()->create(), ['type' => 'email', 'planned_on' => '2027-03-22', 'owner_id' => $this->manager->getKey(), 'status' => 'a_faire']);

    expect($task->refresh()->type)->toBe(ActivityType::Email);
});

it('is late from the day after the due date, in Paris', function () {
    $task = ($this->plan)(['planned_on' => '2027-03-15']);
    $this->travelTo('2027-03-15 22:30:00');
    expect($task->isLate())->toBeFalse()->and(Activity::query()->late()->count())->toBe(0);

    $this->travelTo('2027-03-15 23:30:00');
    expect($task->isLate())->toBeTrue()->and(Activity::query()->late()->count())->toBe(1);

    $this->activities->cancel($task, $this->manager);
    expect($task->refresh()->isLate())->toBeFalse()->and(Activity::query()->late()->count())->toBe(0);
});

it('keeps writing for managers, deleting for admins, and hides everything from members', function () {
    $task = ($this->plan)();
    $evaluator = User::factory()->evaluateur()->create();
    $member = User::factory()->adherent($this->company)->create();
    $admin = User::factory()->admin()->create();

    foreach ([$evaluator, $member] as $user) {
        expect(fn () => $this->activities->record($this->company, $user, ['type' => 'appel', 'done_on' => '2027-03-15']))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->activities->cancel($task, $user))->toThrow(AuthorizationException::class)
            ->and($user->can('delete', $task))->toBeFalse();
    }

    expect($evaluator->can('view', $task))->toBeTrue()
        ->and($member->can('view', $task))->toBeFalse()
        ->and($member->can('viewAny', Activity::class))->toBeFalse()
        ->and($this->manager->can('delete', $task))->toBeFalse()
        ->and($admin->can('delete', $task))->toBeTrue();
});

it('keeps the account of a person named in an activity', function () {
    $owner = User::factory()->gestionnaire()->create();
    ($this->plan)(['owner_id' => $owner->getKey()]);

    expect($owner->hasRecordedActions())->toBeTrue()->and($this->manager->hasRecordedActions())->toBeTrue();
});

it('does not reopen a task that someone else finishes during a correction', function () {
    $task = ($this->plan)();
    $finished = false;
    Activity::retrieved(function (Activity $read) use (&$finished): void {
        if (! $finished) {
            $finished = true;
            DB::table('activities')->where('id', $read->id)->update(['status' => 'terminee', 'done_on' => '2027-03-15']);
        }
    });

    expect(fn () => $this->activities->update($task, $this->manager, [
        'type' => ActivityType::Call, 'planned_on' => '2027-03-22', 'owner_id' => $this->manager->getKey(), 'status' => 'en_cours',
    ]))->toThrow(ValidationException::class);

    // The simulated change shares this transaction, so it is undone too; what matters is that the correction was not saved.
    expect(DB::table('activities')->where('id', $task->id)->value('status'))->not->toBe('en_cours');
});

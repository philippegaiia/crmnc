<?php

use App\Enums\ActivityStatus;
use App\Enums\ActivityType;
use App\Enums\CompanyCommercialStatus;
use App\Filament\Resources\Activities\ActivityResource;
use App\Filament\Resources\Activities\Pages\ListActivities;
use App\Filament\Resources\Companies\Pages\CreateCompany;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Companies\RelationManagers\ActivitiesRelationManager;
use App\Filament\Resources\Companies\RelationManagers\StatusHistoryRelationManager;
use App\Filament\Widgets\EvaluatorAttention;
use App\Filament\Widgets\ManagerAttention;
use App\Filament\Widgets\MyNextTasks;
use App\Filament\Widgets\ProspectsOverview;
use App\Filament\Widgets\RecentActivities;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Country;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->travelTo('2027-03-15 12:00:00');
    $this->manager = User::factory()->gestionnaire()->create();
    $this->company = Company::factory()->create();
    $this->actAs = function (User $user, string $panel = 'admin'): void {
        $this->actingAs($user);
        Filament::setCurrentPanel($panel);
    };
    $this->tab = fn () => livewire(ActivitiesRelationManager::class, ['ownerRecord' => $this->company, 'pageClass' => ViewCompany::class]);
});

it('changes the status from the company page and asks why when closing', function () {
    ($this->actAs)($this->manager);

    livewire(ViewCompany::class, ['record' => $this->company->getKey()])
        ->callAction('changeStatus', ['status' => 'sans_suite'])
        ->assertHasFormErrors(['reason'])
        ->fillForm(['status' => 'sans_suite', 'reason' => 'Projet abandonné'])
        ->callMountedAction()
        ->assertNotified('Statut modifié')
        ->assertDispatched(ViewCompany::STATUS_CHANGED)
        ->assertSee('Sans suite');

    expect($this->company->refresh()->commercial_status)->toBe(CompanyCommercialStatus::SansSuite);
    livewire(StatusHistoryRelationManager::class, ['ownerRecord' => $this->company, 'pageClass' => ViewCompany::class])
        ->assertSee('Projet abandonné')
        ->assertSee($this->manager->name);
});

it('asks for the status only when creating a company', function () {
    ($this->actAs)($this->manager);
    $country = Country::factory()->create();

    livewire(CreateCompany::class)
        ->fillForm(['legal_name' => 'Nouvelle', 'commercial_status' => 'prospect', 'preferred_language' => 'fr', 'country_code' => $country->code])
        ->call('create')
        ->assertHasNoFormErrors();
    $created = Company::query()->where('legal_name', 'Nouvelle')->sole();
    expect($created->commercial_status)->toBe(CompanyCommercialStatus::Prospect)
        ->and($created->statusHistory()->sole()->changed_by)->toBe($this->manager->getKey());

    livewire(EditCompany::class, ['record' => $created->getKey()])
        ->assertSchemaComponentHidden('commercial_status', 'form')
        ->set('data.commercial_status', 'converti')
        ->fillForm(['city' => 'Lyon'])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($created->refresh())->city->toBe('Lyon')->commercial_status->toBe(CompanyCommercialStatus::Prospect);
});

it('records an activity and a task from the company page', function () {
    ($this->actAs)($this->manager);
    $contact = Contact::factory()->for($this->company)->create();
    Contact::factory()->create();

    ($this->tab)()
        ->mountAction(TestAction::make('recordActivity')->table())
        ->assertFormFieldExists('contact_id', fn (Select $field): bool => array_keys($field->getOptions()) === [$contact->getKey()])
        ->fillForm(['type' => 'kit_marketing_envoye', 'done_on' => '2027-03-10', 'contact_id' => $contact->getKey()])
        ->callMountedAction()
        ->assertNotified('Activité enregistrée')
        ->assertDispatched(ActivitiesRelationManager::ACTIVITIES_CHANGED)
        ->callAction(TestAction::make('planTask')->table(), ['type' => 'appel', 'planned_on' => '2027-03-14', 'comment' => 'Rappeler'])
        ->assertNotified('Tâche ajoutée')
        ->assertSee('En retard');

    expect(Activity::query()->open()->sole()->owner_id)->toBe($this->manager->getKey());
    livewire(ViewCompany::class, ['record' => $this->company->getKey()])->assertSee('10/03/2027')->assertSee('Jamais');
});

it('finishes a task and plans the next one', function () {
    ($this->actAs)($this->manager);
    $task = Activity::factory()->for($this->company)->task('2027-03-14')->create(['comment' => 'Avant']);

    ($this->tab)()
        ->callAction(TestAction::make('completeTask')->table($task), ['comment' => 'Dossier demandé', 'plan_next' => true, 'type' => 'relance', 'planned_on' => '2027-04-01'])
        ->assertHasNoFormErrors()
        ->assertNotified('Tâche terminée');

    expect($task->refresh())->status->toBe(ActivityStatus::Done)->comment->toBe('Dossier demandé')
        ->and(Activity::query()->open()->sole())->type->toBe(ActivityType::FollowUp)->owner_id->toBe($this->manager->getKey());
});

it('edits, cancels and, for an admin, deletes', function () {
    $task = Activity::factory()->for($this->company)->task()->create();
    ($this->actAs)($this->manager);
    ($this->tab)()
        ->callAction(TestAction::make('editActivity')->table($task), ['status' => 'en_cours', 'campaign' => 'Salon'])
        ->assertNotified('Modification enregistrée')
        ->assertActionHidden(TestAction::make('delete')->table($task))
        ->callAction(TestAction::make('cancelTask')->table($task))
        ->assertNotified('Tâche annulée')
        ->assertActionHidden(TestAction::make('completeTask')->table($task))
        ->assertActionHidden(TestAction::make('editActivity')->table($task));
    expect($task->refresh())->status->toBe(ActivityStatus::Cancelled)->campaign->toBe('Salon');

    ($this->actAs)(User::factory()->admin()->create());
    ($this->tab)()->callAction(TestAction::make('delete')->table($task));
    expect($task->fresh())->toBeNull();
});

it('sorts tasks into tabs and creates from the general list', function () {
    $mine = Activity::factory()->for($this->company)->task('2027-03-20')->create(['owner_id' => $this->manager->getKey()]);
    $late = Activity::factory()->for($this->company)->task('2027-03-14')->create();
    $done = Activity::factory()->for($this->company)->create();
    $deletedCompany = Activity::factory()->task('2027-03-01')->create();
    $deletedCompany->company->delete();
    ($this->actAs)($this->manager);

    livewire(ListActivities::class)->assertSet('activeTab', 'mine')->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$late, $done]);
    livewire(ListActivities::class)->set('activeTab', 'late')->assertCanSeeTableRecords([$late])->assertCanNotSeeTableRecords([$mine, $done, $deletedCompany]);
    livewire(ListActivities::class)->set('activeTab', 'open')->assertCanSeeTableRecords([$late, $mine], inOrder: true)->assertCanNotSeeTableRecords([$done]);
    livewire(ListActivities::class)->set('activeTab', 'done')->assertCanSeeTableRecords([$done])->assertCanNotSeeTableRecords([$mine, $late])
        ->callAction('planTask', ['company_id' => $this->company->getKey(), 'type' => 'appel', 'planned_on' => '2027-03-30'])
        ->assertNotified('Tâche ajoutée');

    expect(Activity::query()->where('planned_on', '2027-03-30 00:00:00')->exists())->toBeTrue();
});

it('lets evaluators read without any action', function () {
    $task = Activity::factory()->for($this->company)->task()->create();
    ($this->actAs)(User::factory()->evaluateur()->create());

    livewire(ViewCompany::class, ['record' => $this->company->getKey()])->assertActionHidden('changeStatus');
    livewire(ListActivities::class)->assertSet('activeTab', 'late')->assertActionHidden('planTask')->assertActionHidden('recordActivity');
    $tab = ($this->tab)()->assertCanSeeTableRecords([$task]);
    foreach (['completeTask', 'editActivity', 'cancelTask', 'delete'] as $action) {
        $tab->assertActionHidden(TestAction::make($action)->table($task));
    }
});

it('hides the whole follow-up from members', function () {
    Activity::factory()->for($this->company)->create(['comment' => 'Note très interne']);
    $member = User::factory()->adherent($this->company)->create();
    ($this->actAs)($member, 'portal');

    $this->get("/portal/companies/{$this->company->getKey()}")->assertOk()
        ->assertDontSee('Note très interne')->assertDontSee('Suivi')->assertDontSee('Statuts')->assertDontSee('Derniers faits marquants')->assertDontSee('Changer le statut');

    expect(ActivitiesRelationManager::canViewForRecord($this->company, ViewCompany::class))->toBeFalse()
        ->and(StatusHistoryRelationManager::canViewForRecord($this->company, ViewCompany::class))->toBeFalse()
        ->and(ActivityResource::canAccess())->toBeFalse()
        ->and(Filament::getPanel('portal')->getResources())->not->toContain(ActivityResource::class);
    $this->get('/admin/activities')->assertForbidden();
    livewire(ViewCompany::class, ['record' => $this->company->getKey()])->assertActionHidden('changeStatus');
});

it('refuses a company created as closed or converted', function (string $status) {
    ($this->actAs)(User::factory()->gestionnaire()->create());

    livewire(CreateCompany::class)
        ->fillForm(['legal_name' => 'Nouvelle', 'commercial_status' => $status, 'preferred_language' => 'fr', 'country_code' => Country::factory()->create()->code])
        ->call('create')
        ->assertHasFormErrors(['commercial_status']);
})->with(['sans_suite', 'converti']);

it('refuses forged requests from a member', function () {
    $member = User::factory()->adherent($this->company)->create();
    $task = Activity::factory()->for($this->company)->create();

    foreach (['portal', 'admin'] as $panel) {
        ($this->actAs)($member, $panel);

        livewire(ListActivities::class)->assertForbidden();
        livewire(ActivitiesRelationManager::class, ['ownerRecord' => $this->company, 'pageClass' => ViewCompany::class])->assertForbidden();
        livewire(StatusHistoryRelationManager::class, ['ownerRecord' => $this->company, 'pageClass' => ViewCompany::class])->assertForbidden();

        foreach ([ManagerAttention::class, EvaluatorAttention::class, ProspectsOverview::class, MyNextTasks::class, RecentActivities::class] as $widget) {
            livewire($widget)->assertForbidden();
        }
    }

    ($this->actAs)($member, 'portal');
    livewire(ViewCompany::class, ['record' => $this->company->getKey()])
        ->call('mountAction', 'changeStatus')
        ->set('mountedActions.0.data.to_status', 'sans_suite')
        ->call('callMountedAction');

    expect($this->company->fresh()->commercial_status)->toBe($this->company->commercial_status)
        ->and($task->fresh()->status)->toBe($task->status);
});

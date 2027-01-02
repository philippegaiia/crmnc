<?php

use App\Enums\CompanyCommercialStatus;
use App\Enums\CompanyOrigin;
use App\Enums\MembershipStatus;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Companies\RelationManagers\MembershipsRelationManager;
use App\Filament\Resources\Memberships\Pages\ListMemberships;
use App\Filament\Resources\Memberships\Pages\ViewMembership;
use App\Filament\Resources\Memberships\RelationManagers\PaymentsRelationManager;
use App\Models\Company;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use App\Services\SettingsService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->travelTo('2027-03-15 12:00:00');
    $this->manager = User::factory()->gestionnaire()->create();
    $this->company = Company::factory()->create(['notes_internal' => 'Note confidentielle']);
    $this->actAs = function (User $user, string $panel = 'admin'): void {
        $this->actingAs($user);
        Filament::setCurrentPanel($panel);
    };
});

it('creates a membership from the company page and keeps the form open when refused', function () {
    ($this->actAs)($this->manager);
    $manager = fn () => livewire(MembershipsRelationManager::class, ['ownerRecord' => $this->company, 'pageClass' => ViewCompany::class]);

    $manager()
        ->callAction(TestAction::make('createMembership')->table(), ['amount_due' => '1 150,50'])
        ->assertNotified('Adhésion créée');

    $membership = $this->company->memberships()->sole();
    expect($membership->starts_on->toDateString())->toBe('2027-03-15')->and($membership->amount_due)->toBe('1150.50');

    $manager()
        ->callAction(TestAction::make('createMembership')->table(), ['starts_on' => '2027-06-01', 'amount_due' => '10'])
        ->assertActionMounted(TestAction::make('createMembership')->table());
    expect($this->company->memberships()->count())->toBe(1);
});

it('creates a membership from the list', function () {
    ($this->actAs)($this->manager);

    livewire(ListMemberships::class)
        ->callAction('createMembership', ['company_id' => $this->company->getKey(), 'starts_on' => '2027-04-01', 'amount_due' => '100'])
        ->assertNotified('Adhésion créée')
        ->assertCanSeeTableRecords($this->company->memberships);
});

it('activates, corrects and terminates from the membership page', function () {
    $membership = Membership::factory()->for($this->company)->create();
    ($this->actAs)($this->manager);

    livewire(ViewMembership::class, ['record' => $membership->getKey()])
        ->assertSee('Non payé')
        ->callAction('activate')
        ->assertNotified('Adhésion activée')
        ->callAction('editMembership', ['amount_due' => '99,90'])
        ->assertNotified('Adhésion modifiée')
        ->callAction('terminate', ['terminated_on' => '2027-03-15', 'termination_reason' => 'Départ'])
        ->assertNotified('Adhésion résiliée')
        ->assertActionHidden('activate')
        ->assertActionHidden('editMembership')
        ->assertActionHidden('terminate');

    expect($membership->refresh()->status)->toBe(MembershipStatus::Terminated)->and($membership->amount_due)->toBe('99.90');
});

it('deletes a pending membership', function () {
    $membership = Membership::factory()->for($this->company)->create();
    ($this->actAs)($this->manager);

    livewire(ViewMembership::class, ['record' => $membership->getKey()])->callAction('deleteMembership')->assertRedirect();

    expect(Membership::query()->count())->toBe(0);
});

it('records and cancels payments, and the page follows', function () {
    $membership = Membership::factory()->for($this->company)->create();
    ($this->actAs)($this->manager);
    $payments = livewire(PaymentsRelationManager::class, ['ownerRecord' => $membership, 'pageClass' => ViewMembership::class])
        ->callAction(TestAction::make('recordPayment')->table(), ['amount' => '150,00', 'method' => 'virement'])
        ->assertNotified('Paiement enregistré')
        ->assertDispatched(ViewMembership::PAYMENTS_CHANGED);

    $page = livewire(ViewMembership::class, ['record' => $membership->getKey()])->assertSee('Payé')->assertDontSee('Non payé');

    $payments->callAction(TestAction::make('cancelPayment')->table(Payment::query()->sole()), ['cancel_reason' => 'Erreur de saisie'])
        ->assertNotified('Paiement annulé')
        ->assertSee('Erreur de saisie');

    $page->dispatch(ViewMembership::PAYMENTS_CHANGED)->assertSee('Non payé');
});

it('lets evaluators and members read without any action', function (string $role, string $panel) {
    $membership = Membership::factory()->active()->for($this->company)->create();
    $payment = Payment::factory()->for($membership)->create();
    $user = $role === 'adherent' ? User::factory()->adherent($this->company)->create() : User::factory()->evaluateur()->create();
    ($this->actAs)($user, $panel);

    livewire(ViewMembership::class, ['record' => $membership->getKey()])
        ->assertOk()
        ->assertActionHidden('editMembership')
        ->assertActionHidden('terminate');
    livewire(ListMemberships::class)->assertCanSeeTableRecords([$membership])->assertActionHidden('createMembership');
    livewire(PaymentsRelationManager::class, ['ownerRecord' => $membership, 'pageClass' => ViewMembership::class])
        ->assertCanSeeTableRecords([$payment])
        ->assertActionHidden(TestAction::make('recordPayment')->table())
        ->assertActionHidden(TestAction::make('cancelPayment')->table($payment));
})->with([['evaluateur', 'admin'], ['adherent', 'portal']]);

it('hides other companies and internal notes from members', function () {
    $own = Membership::factory()->for($this->company)->create();
    $other = Membership::factory()->create();
    $member = User::factory()->adherent($this->company)->create();
    ($this->actAs)($member, 'portal');

    livewire(ListMemberships::class)->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$other]);
    $this->get("/portal/memberships/{$own->getKey()}")->assertOk()->assertSee('Mon adhésion');
    $this->get("/portal/memberships/{$other->getKey()}")->assertNotFound();
    $this->get("/portal/companies/{$this->company->getKey()}")->assertOk()->assertDontSee('Note confidentielle');
});

it('saves the membership and attestation settings', function () {
    ($this->actAs)(User::factory()->admin()->create());
    $undo = Repeater::fake();

    livewire(ManageSettings::class)
        ->assertSchemaStateSet(['membership_months' => 12, 'association_name' => 'Nouvelle Cosmétique'])
        ->fillForm(['membership_fee' => '1 180,50', 'membership_months' => 6, 'association_address' => '1 rue des Fleurs', 'signatory_name' => 'Michel', 'signatory_role' => 'Président'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();
    $undo();

    $settings = app(SettingsService::class);
    expect($settings->membershipFee())->toBe('1180.50')
        ->and($settings->membershipMonths())->toBe(6)
        ->and($settings->association()['signatory_name'])->toBe('Michel');
});

it('keeps internal company information from members on every company screen', function () {
    $this->company = Company::factory()->create(['notes_internal' => 'Note confidentielle', 'commercial_status' => 'sans_suite', 'origin' => 'linkedin']);
    ($this->actAs)(User::factory()->adherent($this->company)->create(), 'portal');

    $this->get("/portal/companies/{$this->company->getKey()}/edit")->assertOk()->assertDontSee('Note confidentielle')->assertDontSee('sans_suite');
    livewire(ListCompanies::class)->assertTableColumnHidden('commercial_status');
    livewire(EditCompany::class, ['record' => $this->company->getKey()])
        ->set('data.notes_internal', 'Modifié')
        ->set('data.origin', 'salon')
        ->fillForm(['city' => 'Arles', 'phone' => '0490000000'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->company->refresh()->notes_internal)->toBe('Note confidentielle')
        ->and($this->company->commercial_status)->toBe(CompanyCommercialStatus::SansSuite)
        ->and($this->company->origin)->toBe(CompanyOrigin::LinkedIn)
        ->and($this->company->city)->toBe('Arles');

    ($this->actAs)($this->manager);
    livewire(EditCompany::class, ['record' => $this->company->getKey()])->assertSchemaStateSet(['notes_internal' => 'Note confidentielle']);
});

it('keeps the correction and termination dialogs open when refused', function () {
    $membership = Membership::factory()->active()->for($this->company)->create();
    ($this->actAs)($this->manager);

    livewire(ViewMembership::class, ['record' => $membership->getKey()])
        ->callAction('editMembership', ['amount_due' => '1.150,50'])
        ->assertActionMounted('editMembership');
    livewire(ViewMembership::class, ['record' => $membership->getKey()])
        ->callAction('terminate', ['terminated_on' => '2027-04-15', 'termination_reason' => 'Long motif'])
        ->assertActionMounted('terminate')
        ->assertSchemaStateSet(['termination_reason' => 'Long motif']);
});

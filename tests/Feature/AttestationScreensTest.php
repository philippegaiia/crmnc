<?php

use App\Enums\AttestationStatus;
use App\Enums\FormulaVersionStatus;
use App\Enums\ProductCommercialStatus;
use App\Filament\Resources\Attestations\Pages\ListAttestations;
use App\Filament\Resources\Attestations\Pages\ViewAttestation;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Companies\RelationManagers\AttestationsRelationManager;
use App\Filament\Resources\Memberships\Pages\ViewMembership;
use App\Models\Attestation;
use App\Models\Company;
use App\Models\Derogation;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\Membership;
use App\Models\Product;
use App\Models\User;
use App\Services\AttestationIssuanceService;
use App\Services\SettingsService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->travelTo('2027-03-15 12:00:00');
    $this->manager = User::factory()->gestionnaire()->create();
    $this->company = Company::factory()->create();
    $this->membership = Membership::factory()->active()->for($this->company)->create();
    $settings = app(SettingsService::class);
    $settings->update([
        'sla_days' => 15, 'total_tolerance' => 0.01, 'criteria' => $settings->criteria(),
        'association_address' => '1 rue des Fleurs', 'signatory_name' => 'Michel Martin', 'signatory_role' => 'Président',
    ], User::factory()->admin()->create());

    $ingredient = LabIngredient::factory()->for($this->company)->create(['commercial_name' => 'Karité brut']);
    Derogation::factory()->for($ingredient)->create(['is_permanent' => true, 'expires_at' => null]);
    $version = FormulaVersion::factory()->for(Formula::factory()->for($this->company))->create();
    FormulaLine::factory()->for($version, 'version')->create(['ingredient_ref_id' => $ingredient->ingredient_ref_id, 'lab_ingredient_id' => $ingredient->getKey(), 'percentage' => 100]);
    FormulaVersion::query()->whereKey($version->getKey())->update(['submitted_at' => now(), 'workflow_status' => FormulaVersionStatus::Accepte]);
    $this->product = Product::factory()->for($this->company)->create(['name' => 'Savon doux', 'current_formula_version_id' => $version->getKey()]);
    $this->issued = fn (): Attestation => app(AttestationIssuanceService::class)->issue($this->membership, $this->manager, [$this->product->getKey()]);

    $this->actAs = function (User $user, string $panel = 'admin'): void {
        $this->actingAs($user);
        Filament::setCurrentPanel($panel);
    };
});

it('issues from the membership page, with the eligible products ticked and a payment warning', function () {
    ($this->actAs)($this->manager);

    livewire(ViewMembership::class, ['record' => $this->membership->getKey()])
        ->mountAction('issueAttestation')
        ->assertSchemaStateSet(['product_ids' => [$this->product->getKey()]])
        ->assertMountedActionModalSee('pas entièrement réglée')
        ->callMountedAction()
        ->assertNotified('Attestation émise')
        ->assertRedirect();

    expect(Attestation::query()->sole()->number)->toBe('NC-2027-0001');

    livewire(ViewMembership::class, ['record' => $this->membership->getKey()])->assertActionHidden('issueAttestation');
});

it('previews the PDF from the dialog and keeps it open', function () {
    ($this->actAs)($this->manager);

    livewire(ViewMembership::class, ['record' => $this->membership->getKey()])
        ->callAction(['issueAttestation', 'previewAttestation'])
        ->assertFileDownloaded('apercu-attestation.pdf');

    expect(Attestation::query()->count())->toBe(0);
});

it('issues from the company page and keeps the dialog open when refused', function () {
    ($this->actAs)($this->manager);
    $settings = app(SettingsService::class);
    $manager = fn () => livewire(AttestationsRelationManager::class, ['ownerRecord' => $this->company, 'pageClass' => ViewCompany::class]);

    $settings->update(['sla_days' => 15, 'total_tolerance' => 0.01, 'criteria' => $settings->criteria(), 'signatory_name' => null], User::factory()->admin()->create());
    $manager()->callAction(TestAction::make('issueAttestation')->table())
        ->assertNotified("Complétez d'abord l'adresse de l'association et le signataire dans Paramètres.")
        ->assertActionMounted(TestAction::make('issueAttestation')->table());
    expect(Attestation::query()->count())->toBe(0);

    $settings->update(['sla_days' => 15, 'total_tolerance' => 0.01, 'criteria' => $settings->criteria(), 'signatory_name' => 'Michel'], User::factory()->admin()->create());
    $manager()->callAction(TestAction::make('issueAttestation')->table())->assertNotified('Attestation émise');
    $manager()->assertCanSeeTableRecords(Attestation::query()->get())->assertActionHidden(TestAction::make('issueAttestation')->table());
});

it('says what is missing as soon as the dialog opens, instead of after the last click', function (string $role, bool $canOpenSettings) {
    $attestation = ($this->issued)();
    $other = Membership::factory()->active()->create();
    $settings = app(SettingsService::class);
    $settings->update(['sla_days' => 15, 'total_tolerance' => 0.01, 'criteria' => $settings->criteria(), 'signatory_name' => null], User::factory()->admin()->create());
    ($this->actAs)(User::factory()->{$role}()->create());

    foreach ([[ViewMembership::class, $other, 'issueAttestation', "Émettre l'attestation"], [ViewAttestation::class, $attestation, 'replaceAttestation', "Remplacer l'attestation"]] as [$page, $record, $action, $button]) {
        $dialog = livewire($page, ['record' => $record->getKey()])
            ->mountAction($action)
            ->assertMountedActionModalSee("l'adresse de l'association et le signataire")
            ->assertMountedActionModalDontSee($button)
            ->assertMountedActionModalDontSee('Aperçu PDF')
            ->assertMountedActionModalDontSee('Produits éligibles');

        $canOpenSettings
            ? $dialog->assertMountedActionModalSee('Ouvrir Paramètres')
            : $dialog->assertMountedActionModalSee('Demandez à un administrateur')->assertMountedActionModalDontSee('Ouvrir Paramètres');
    }
})->with(['manager' => ['gestionnaire', false], 'admin' => ['admin', true]]);

it('names the accepted products an attestation does not list yet when replacing it', function () {
    $attestation = ($this->issued)();
    ($this->actAs)($this->manager);
    livewire(ViewAttestation::class, ['record' => $attestation->getKey()])
        ->mountAction('replaceAttestation')
        ->assertMountedActionModalDontSee("n'y figurent pas encore");

    $this->product->replicate()->fill(['name' => 'Savon nouveau'])->save();
    livewire(ViewAttestation::class, ['record' => $attestation->getKey()])
        ->mountAction('replaceAttestation')
        ->assertMountedActionModalSee("Produits acceptés qui n'y figurent pas encore, à cocher pour les ajouter : Savon nouveau.")
        ->assertSchemaStateSet(['product_ids' => [$this->product->getKey()]]);
});

it('replaces, then revokes', function () {
    $first = ($this->issued)();
    $this->product->update(['name' => 'Savon très doux']);
    ($this->actAs)($this->manager);

    livewire(ViewAttestation::class, ['record' => $first->getKey()])
        ->assertSee('Savon doux')
        ->assertSee('Karité brut')
        ->assertDontSee('Savon très doux')
        ->callAction('replaceAttestation', ['replacement_reason' => 'Nom corrigé'])
        ->assertNotified('Attestation remplacée')
        ->assertRedirect();

    $second = Attestation::query()->where('number', 'NC-2027-0002')->sole();

    livewire(ViewAttestation::class, ['record' => $second->getKey()])
        ->assertSee('Savon très doux')
        ->callAction('revokeAttestation', ['revocation_reason' => 'Erreur de société'])
        ->assertNotified('Attestation révoquée')
        ->assertSee('Erreur de société')
        ->assertActionHidden('revokeAttestation')
        ->assertActionHidden('replaceAttestation');

    expect($second->refresh()->status)->toBe(AttestationStatus::Revoked);
    livewire(ViewAttestation::class, ['record' => $first->getKey()])->assertSee('NC-2027-0002');
});

it('shows members their own attestations, downloadable only while in force', function () {
    $attestation = ($this->issued)();
    $member = User::factory()->adherent($this->company)->create();
    ($this->actAs)($member, 'portal');

    livewire(ListAttestations::class)
        ->assertCanSeeTableRecords([$attestation])
        ->assertActionVisible(TestAction::make('download')->table($attestation));
    livewire(ViewAttestation::class, ['record' => $attestation->getKey()])
        ->assertActionVisible('download')
        ->assertActionHidden('revokeAttestation')
        ->assertActionHidden('replaceAttestation');
    livewire(ViewMembership::class, ['record' => $this->membership->getKey()])->assertActionHidden('issueAttestation');

    app(AttestationIssuanceService::class)->revoke($attestation, $this->manager, 'Erreur');
    livewire(ListAttestations::class)
        ->assertCanSeeTableRecords([$attestation])
        ->assertActionHidden(TestAction::make('download')->table($attestation));
    $this->get("/portal/attestations/{$attestation->getKey()}")->assertOk()->assertSee('Mes attestations');

    ($this->actAs)(User::factory()->adherent()->create(), 'portal');
    livewire(ListAttestations::class)->assertCanNotSeeTableRecords([$attestation]);
    $this->get("/portal/attestations/{$attestation->getKey()}")->assertNotFound();
});

it('warns about unpaid memberships and dropped products when replacing', function () {
    $first = ($this->issued)();
    $this->product->update(['commercial_status' => ProductCommercialStatus::Suspendu]);
    ($this->actAs)($this->manager);

    livewire(ViewAttestation::class, ['record' => $first->getKey()])
        ->mountAction('replaceAttestation')
        ->assertMountedActionModalSee('pas entièrement réglée')
        ->assertMountedActionModalSee('Savon doux');
});

<?php

use App\Enums\CompanyCommercialStatus;
use App\Enums\DerogationScope;
use App\Enums\DocumentType;
use App\Enums\EvaluationStatus;
use App\Enums\FormulaVersionStatus;
use App\Enums\IngredientReviewDecision;
use App\Enums\IngredientReviewStatus;
use App\Enums\PaymentType;
use App\Enums\ProductCommercialStatus;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\Activities\Pages\ListActivities;
use App\Filament\Resources\Attestations\Pages\ListAttestations;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Derogations\Pages\ListDerogations;
use App\Filament\Resources\FormulaEvaluations\Pages\ListFormulaEvaluations;
use App\Filament\Resources\FormulaVersions\Pages\ListFormulaVersions;
use App\Filament\Resources\LabIngredients\Pages\ListLabIngredients;
use App\Filament\Resources\Memberships\Pages\ListMemberships;
use App\Models\Attestation;
use App\Models\Company;
use App\Models\Country;
use App\Models\Derogation;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaEvaluation;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use App\Services\AttestationIssuanceService;
use App\Services\FollowUpService;
use App\Services\SettingsService;
use Database\Seeders\DemoSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->travelTo('2027-03-15 12:00:00');
    $this->followUp = app(FollowUpService::class);
    $this->membership = fn (string $start, string $end, array $data = []): Membership => Membership::factory()->active()->create(['starts_on' => $start, 'ends_on' => $end, ...$data]);
    $this->names = fn (string $list, string $model): array => $this->followUp->{$list}($model::query())->pluck('id')->sort()->values()->all();
    $this->ids = fn (Model ...$models): array => collect($models)->map->getKey()->sort()->values()->all();
});

it('lists the memberships to renew up to the last day of the alert period', function () {
    $today = ($this->membership)('2026-03-16', '2027-03-15');
    $limit = ($this->membership)('2026-05-15', '2027-05-14');
    $beyond = ($this->membership)('2026-05-16', '2027-05-15');
    $recentlyEnded = ($this->membership)('2026-01-15', '2027-01-14');
    $longEnded = ($this->membership)('2026-01-14', '2027-01-13');
    $terminated = Membership::factory()->terminated()->create(['starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']);
    $pending = Membership::factory()->create(['starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']);
    $renewed = ($this->membership)('2026-04-01', '2027-03-31');
    Membership::factory()->for($renewed->company)->create(['starts_on' => '2027-04-01', 'ends_on' => '2028-03-31']);
    $deleted = ($this->membership)('2026-04-01', '2027-03-31');
    $deleted->company->delete();

    expect(($this->names)('renewals', Membership::class))->toBe(($this->ids)($today, $limit, $recentlyEnded));
});

it('still lists a membership whose renewal was terminated before it began', function () {
    $membership = ($this->membership)('2026-04-01', '2027-03-31');
    Membership::factory()->terminated()->for($membership->company)->create(['starts_on' => '2027-04-01', 'ends_on' => '2028-03-31', 'terminated_on' => '2027-03-10']);

    expect(($this->names)('renewals', Membership::class))->toBe([$membership->getKey()]);
});

it('lists the balances to collect, to the cent', function () {
    $nothing = Membership::factory()->create(['amount_due' => 100]);
    $partial = ($this->membership)('2027-01-01', '2027-12-31', ['amount_due' => '100.10']);
    Payment::factory()->for($partial)->create(['amount' => '100.09']);
    $paid = ($this->membership)('2027-01-01', '2027-12-31', ['amount_due' => '100.10']);
    Payment::factory()->for($paid)->create(['amount' => '70.05']);
    Payment::factory()->for($paid)->create(['amount' => '30.05']);
    $refunded = ($this->membership)('2027-01-01', '2027-12-31', ['amount_due' => 100]);
    Payment::factory()->for($refunded)->create(['amount' => 100]);
    Payment::factory()->for($refunded)->create(['amount' => 40, 'type' => PaymentType::Refund]);
    $cancelled = ($this->membership)('2027-01-01', '2027-12-31', ['amount_due' => 100]);
    Payment::factory()->for($cancelled)->create(['amount' => 100, 'cancelled_at' => now(), 'cancel_reason' => 'Erreur']);
    $free = Membership::factory()->create(['amount_due' => 0]);
    Membership::factory()->terminated()->create(['amount_due' => 100]);

    expect(($this->names)('unpaidMemberships', Membership::class))->toBe(($this->ids)($nothing, $partial, $refunded, $cancelled))
        ->and(($this->names)('pendingMemberships', Membership::class))->toBe(($this->ids)($nothing, $free));
});

it('lists the attestations to prepare only when something can be attested', function () {
    config()->set('demo.password', 'mot-de-passe');
    $this->seed(DemoSeeder::class);
    $ready = Company::query()->where('legal_name', 'Huilerie de la Drôme')->sole()->memberships()->sole();

    expect(($this->names)('attestationsToPrepare', Membership::class))->toBe([$ready->getKey()]);

    Attestation::factory()->create(['membership_id' => $ready->getKey(), 'company_id' => $ready->company_id]);
    expect(($this->names)('attestationsToPrepare', Membership::class))->toBe([]);
});

it('lists the attestations that miss an accepted product', function () {
    config()->set('demo.password', 'mot-de-passe');
    $this->seed(DemoSeeder::class);
    $company = Company::query()->where('legal_name', 'Savonnerie des Alpilles')->sole();
    $attestation = $company->memberships()->coveringToday()->sole()->attestations()->sole();
    $listed = fn (): array => ($this->names)('attestationsToComplete', Attestation::class);
    expect($listed())->toBe([]);

    $product = $company->products()->where('name', 'Savon au miel')->sole()->replicate()->fill(['name' => 'Savon nouveau']);
    $product->save();
    expect($listed())->toBe([$attestation->getKey()]);

    // Withdrawn from sale: nothing to add any more.
    $product->update(['commercial_status' => ProductCommercialStatus::Retire]);
    expect($listed())->toBe([]);

    $product->update(['commercial_status' => ProductCommercialStatus::Commercialise]);
    $manager = User::query()->where('email', 'ines@crmnc.test')->sole();
    config(['membership.association_address' => '1 rue de la Paix', 'membership.signatory_name' => 'Signataire', 'membership.signatory_role' => 'Présidence']);
    app(AttestationIssuanceService::class)->replace($attestation, $manager, $company->products()->pluck('id')->all(), 'Ajout');
    expect($listed())->toBe([]);

    // An attestation of a past membership is never listed, nor one of a deleted company.
    $product->replicate()->fill(['name' => 'Savon encore'])->save();
    expect($listed())->toHaveCount(1)->not->toContain($attestation->getKey());
    $company->delete();
    expect($listed())->toBe([]);
});

it('sorts companies into prospects, members, former members and Spain', function () {
    $spain = Country::query()->where('code', 'ES')->first() ?? Country::factory()->create(['code' => 'ES']);
    $prospects = collect([CompanyCommercialStatus::DemandeInfo, CompanyCommercialStatus::Prospect, CompanyCommercialStatus::DossierEnvoye, CompanyCommercialStatus::Relance])
        ->map(fn (CompanyCommercialStatus $status): Company => Company::factory()->create(['commercial_status' => $status]));
    Company::factory()->create(['commercial_status' => CompanyCommercialStatus::SansSuite]);
    $converted = ['commercial_status' => CompanyCommercialStatus::Converti];
    $member = ($this->membership)('2026-04-01', '2027-03-31', ['company_id' => Company::factory()->create([...$converted, 'country_code' => 'ES'])])->company;
    $former = ($this->membership)('2026-03-15', '2027-03-14', ['company_id' => Company::factory()->create($converted)])->company;
    $left = Membership::factory()->terminated()->for(Company::factory()->create([...$converted, 'preferred_language' => 'es']))->create(['starts_on' => '2026-06-01', 'ends_on' => '2027-05-31', 'activated_at' => now()])->company;
    Membership::factory()->for(Company::factory()->create($converted))->create();

    expect(($this->names)('prospects', Company::class))->toBe(($this->ids)(...$prospects))
        ->and(($this->names)('activeMembers', Company::class))->toBe([$member->getKey()])
        ->and(($this->names)('formerMembers', Company::class))->toBe(($this->ids)($former, $left))
        ->and(($this->names)('spanish', Company::class))->toBe(($this->ids)($member, $left));
});

it('separates evaluations and finds the late ones', function () {
    $make = fn (EvaluationStatus $status, ?string $due = null): FormulaEvaluation => FormulaEvaluation::factory()->create(['workflow_status' => $status, 'due_at' => $due]);
    $toCheck = $make(EvaluationStatus::ToCheck);
    $incomplete = $make(EvaluationStatus::Incomplete);
    $onTime = $make(EvaluationStatus::UnderStudy, '2027-03-15 12:00:01');
    $late = $make(EvaluationStatus::UnderStudy, '2027-03-15 11:59:59');
    $make(EvaluationStatus::Waiting, '2027-03-01');

    expect(($this->names)('evaluationsToCheck', FormulaEvaluation::class))->toBe([$toCheck->getKey()])
        ->and(($this->names)('incompleteEvaluations', FormulaEvaluation::class))->toBe([$incomplete->getKey()])
        ->and(($this->names)('evaluationsUnderStudy', FormulaEvaluation::class))->toBe(($this->ids)($onTime, $late))
        ->and(($this->names)('lateEvaluations', FormulaEvaluation::class))->toBe([$late->getKey()]);
});

it('lists the draft formulas with an ingredient still to link', function () {
    $missing = FormulaLine::factory()->create(['lab_ingredient_id' => null])->version;
    $submitted = FormulaLine::factory()->create(['lab_ingredient_id' => null])->version;
    FormulaVersion::query()->whereKey($submitted->getKey())->update(['submitted_at' => now(), 'workflow_status' => FormulaVersionStatus::Soumis]);
    FormulaVersion::factory()->create();
    $archived = FormulaLine::factory()->create(['lab_ingredient_id' => null])->version;
    Formula::query()->whereKey($archived->formula_id)->update(['is_active' => false]);

    expect(($this->names)('versionsToComplete', FormulaVersion::class))->toBe([$missing->getKey()]);
});

it('lists the ingredients whose approval or document ends soon', function () {
    $approved = fn (?string $validUntil): LabIngredient => IngredientReview::factory()->create([
        'status' => IngredientReviewStatus::Decided, 'decision' => IngredientReviewDecision::Approved, 'decided_at' => now(), 'valid_until' => $validUntil,
    ])->labIngredient;
    $document = fn (LabIngredient $ingredient, ?string $until, DocumentType $type = DocumentType::Certificate): Document => Document::factory()->create([
        'documentable_id' => $ingredient->getKey(), 'type' => $type, 'valid_until' => $until,
    ]);
    $atLimit = $approved('2027-05-14');
    $approved('2027-05-15');
    $approved(null);
    $expired = $approved('2027-01-14');
    $approved('2027-01-13');
    $resubmitted = $approved('2027-04-01');
    IngredientReview::factory()->create(['lab_ingredient_id' => $resubmitted->getKey()]);
    $certificate = LabIngredient::factory()->create();
    $document($certificate, '2027-04-01');
    $renewed = LabIngredient::factory()->create();
    $document($renewed, '2027-04-01');
    $document($renewed, '2028-04-01');
    $otherType = LabIngredient::factory()->create();
    $document($otherType, '2027-04-01');
    $document($otherType, '2028-04-01', DocumentType::TechnicalSheet);

    expect(($this->names)('expiringIngredients', LabIngredient::class))->toBe(($this->ids)($atLimit, $expired, $certificate, $otherType))
        ->and($certificate->nextDeadline()->toDateString())->toBe('2027-04-01')
        ->and($renewed->nextDeadline()->toDateString())->toBe('2028-04-01')
        ->and($resubmitted->nextDeadline())->toBeNull();
});

it('lists the derogations that end soon and were not prolonged', function () {
    $make = fn (array $data): Derogation => Derogation::factory()->create(['effective_from' => '2027-01-01', ...$data]);
    $atLimit = $make(['expires_at' => '2027-05-14']);
    $make(['expires_at' => '2027-05-15']);
    $make(['is_permanent' => true, 'expires_at' => null]);
    $make(['expires_at' => '2027-04-01', 'lifted_at' => now()]);
    $recent = $make(['expires_at' => '2027-03-01']);
    $prolonged = $make(['expires_at' => '2027-04-01']);
    $make(['expires_at' => '2028-04-01', 'lab_ingredient_id' => $prolonged->lab_ingredient_id]);

    expect(($this->names)('expiringDerogations', Derogation::class))->toBe(($this->ids)($atLimit, $recent));
});

it('keeps listing a derogation that a later one does not really prolong', function (array $later, bool $isProlonged) {
    $ingredient = LabIngredient::factory()->create();
    $version = FormulaVersion::factory()->create();
    $ending = Derogation::factory()->create([
        'lab_ingredient_id' => $ingredient->getKey(), 'scope' => DerogationScope::Version, 'formula_version_id' => $version->getKey(), 'max_percentage' => 5,
        'effective_from' => '2027-01-01', 'expires_at' => '2027-04-01',
    ]);
    Derogation::factory()->create([
        'lab_ingredient_id' => $ingredient->getKey(), 'scope' => DerogationScope::Version, 'formula_version_id' => $version->getKey(), 'max_percentage' => 5,
        'effective_from' => '2027-03-15', 'expires_at' => '2028-04-01', ...$later,
    ]);

    expect(($this->names)('expiringDerogations', Derogation::class))->toBe($isProlonged ? [] : [$ending->getKey()]);
})->with([
    'the next day' => [['effective_from' => '2027-04-02'], true],
    'for every use' => [['scope' => DerogationScope::AllUses, 'formula_version_id' => null, 'max_percentage' => null], true],
    'with a higher limit' => [['max_percentage' => 6], true],
    'after a gap' => [['effective_from' => '2027-04-03'], false],
    'with a lower limit' => [['max_percentage' => 4], false],
    'for another composition' => [['ingredient_fingerprint' => 'autre'], false],
    'lifted' => [['lifted_at' => '2027-03-15 10:00:00'], false],
]);

it('does not call a company a former member when its membership never began', function () {
    $company = Company::factory()->create();
    Membership::factory()->terminated()->for($company)->create(['starts_on' => '2027-03-01', 'ends_on' => '2028-02-29', 'terminated_on' => '2027-02-20', 'activated_at' => '2027-02-01']);

    expect(($this->names)('formerMembers', Company::class))->toBe([]);
});

it('leaves deleted companies out of every list', function () {
    config()->set('demo.password', 'mot-de-passe');
    $this->seed(DemoSeeder::class);
    FormulaLine::query()->whereRelation('version', 'submitted_at', null)->first()->update(['lab_ingredient_id' => null]);
    $evaluation = FormulaEvaluation::query()->where('workflow_status', EvaluationStatus::UnderStudy)->sole();
    FormulaEvaluation::factory()->for($evaluation->formulaVersion->formula->versions()->create(['version_number' => 9, 'workflow_status' => FormulaVersionStatus::Soumis, 'created_by' => User::query()->value('id')]), 'formulaVersion')->create();
    $lists = [
        'reviewsToStart' => IngredientReview::class, 'latestReviews' => IngredientReview::class, 'evaluationsUnderStudy' => FormulaEvaluation::class, 'evaluationsToCheck' => FormulaEvaluation::class,
        'versionsToComplete' => FormulaVersion::class, 'expiringIngredients' => LabIngredient::class, 'expiringDerogations' => Derogation::class,
    ];
    foreach ($lists as $list => $model) {
        expect(($this->names)($list, $model))->not->toBe([], $list);
    }

    Company::query()->get()->each->delete();
    foreach ($lists as $list => $model) {
        expect(($this->names)($list, $model))->toBe([], $list);
    }
});

it('changes day at midnight in Paris, not in London', function () {
    $last = ($this->membership)('2026-01-15', '2027-01-14');
    $next = ($this->membership)('2026-05-16', '2027-05-15');
    $derogation = Derogation::factory()->create(['effective_from' => '2027-01-01', 'expires_at' => '2027-05-15']);

    $this->travelTo('2027-03-15 22:59:00');
    expect(($this->names)('renewals', Membership::class))->toBe([$last->getKey()])
        ->and(($this->names)('expiringDerogations', Derogation::class))->toBe([]);

    $this->travelTo('2027-03-15 23:01:00');
    expect(($this->names)('renewals', Membership::class))->toBe([$next->getKey()])
        ->and(($this->names)('expiringDerogations', Derogation::class))->toBe([$derogation->getKey()]);
});

it('follows the alert period chosen in the settings', function () {
    $membership = ($this->membership)('2026-06-01', '2027-05-31');
    expect(($this->names)('renewals', Membership::class))->toBe([]);

    $this->actingAs(User::factory()->admin()->create());
    Filament::setCurrentPanel('admin');
    livewire(ManageSettings::class)->assertSchemaStateSet(['alert_days' => 60])
        ->fillForm(['alert_days' => 0])->call('save')->assertHasFormErrors(['alert_days'])
        ->fillForm(['alert_days' => 90])->call('save')->assertHasNoFormErrors();

    expect(app(SettingsService::class)->alertDays())->toBe(90)
        ->and(($this->names)('renewals', Membership::class))->toBe([$membership->getKey()]);
});

it('shows the same number on a tab as in its list', function (string $page, array $tabs) {
    config()->set('demo.password', 'mot-de-passe');
    $this->seed();
    // The demo has neither a pending membership nor a former member.
    Membership::factory()->create();
    ($this->membership)('2025-01-01', '2025-12-31');
    $this->actingAs(User::query()->where('email', 'ines@crmnc.test')->sole());
    Filament::setCurrentPanel('admin');

    foreach ($tabs as $tab) {
        $list = livewire($page)->set('activeTab', $tab)->set('tableRecordsPerPage', 'all');
        $cached = $list->instance()->getCachedTabs();
        expect($cached)->toHaveKey($tab);
        $list->assertCountTableRecords((int) $cached[$tab]->getBadge());
        expect((int) $cached[$tab]->getBadge())->toBeGreaterThanOrEqual(in_array($tab, ['to_check', 'incomplete', 'waiting', 'to_complete'], true) ? 0 : 1, $tab);
    }
})->with([
    [ListCompanies::class, ['prospects', 'members', 'former', 'spain']],
    [ListActivities::class, ['mine', 'late', 'open']],
    [ListMemberships::class, ['pending', 'renewals', 'unpaid', 'to_attest']],
    [ListAttestations::class, ['to_complete']],
    [ListFormulaEvaluations::class, ['to_check', 'incomplete', 'under_study', 'waiting', 'decided']],
    [ListFormulaVersions::class, ['to_complete']],
    [ListLabIngredients::class, ['expiring']],
    [ListDerogations::class, ['expiring']],
]);

it('keeps the lists of members simple', function (string $page) {
    $this->actingAs(User::factory()->adherent()->create());
    Filament::setCurrentPanel('portal');

    expect(livewire($page)->instance()->getCachedTabs())->toBe([]);
})->with([ListCompanies::class, ListMemberships::class, ListAttestations::class, ListFormulaVersions::class, ListLabIngredients::class]);

<?php

use App\Enums\ActivityType;
use App\Enums\FormulaVersionStatus;
use App\Enums\UserRole;
use App\Filament\Portal\Widgets\MemberOverview;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Widgets\EvaluatorAttention;
use App\Filament\Widgets\ManagerAttention;
use App\Filament\Widgets\MyNextTasks;
use App\Filament\Widgets\ProspectsOverview;
use App\Filament\Widgets\RecentActivities;
use App\Models\Activity;
use App\Models\Attestation;
use App\Models\Company;
use App\Models\Formula;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\Membership;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\FollowUpService;
use App\Services\FormulaVersionCreationService;
use App\Services\MemberDashboardService;
use App\Services\ParisCalendar;
use Database\Seeders\DemoSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    $this->account = fn (string $email): User => User::query()->where('email', $email)->sole();
    $this->company = fn (string $name): Company => Company::query()->where('legal_name', $name)->sole();
    $this->home = fn (Company $company): array => app(MemberDashboardService::class)->for($company);
    $this->todo = fn (Company $company): array => array_column(($this->home)($company)['todo'], 'label');
    $this->products = fn (Company $company): array => array_column(($this->home)($company)['products'], 'status', 'name');
    Filament::setCurrentPanel('admin');
});

it('shows each staff role its own work', function (UserRole $role, array $visible, array $hidden) {
    $this->actingAs(User::factory()->create(['role' => $role, 'company_id' => null]));

    foreach ($visible as $widget) {
        expect($widget::canView())->toBeTrue();
        livewire($widget)->assertOk();
    }
    foreach ($hidden as $widget) {
        expect($widget::canView())->toBeFalse();
    }

    get('/admin')->assertOk()->assertDontSee('filamentphp.com');
})->with([
    'admin' => [UserRole::Admin, [ManagerAttention::class, EvaluatorAttention::class, ProspectsOverview::class, MyNextTasks::class, RecentActivities::class], []],
    'gestionnaire' => [UserRole::Gestionnaire, [ManagerAttention::class, ProspectsOverview::class, MyNextTasks::class, RecentActivities::class], [EvaluatorAttention::class]],
    'evaluateur' => [UserRole::Evaluateur, [EvaluatorAttention::class, RecentActivities::class], [ManagerAttention::class, ProspectsOverview::class, MyNextTasks::class]],
]);

it('counts what the association has to do and links to the matching lists', function () {
    $this->actingAs(($this->account)('ines@crmnc.test'));

    livewire(ManagerAttention::class)
        ->assertSeeInOrder(['Tâches en retard', '1', 'Adhésions à renouveler', '1', 'Soldes à régler', '1', 'Attestations à préparer', '1', 'Attestations à compléter', '0'])
        ->assertSeeHtml(['?tab=late', '?tab=renewals', '?tab=unpaid', '?tab=to_attest', '?tab=to_complete']);
    livewire(ProspectsOverview::class)
        ->assertSeeInOrder(["Demande d'information", '1', 'Prospect qualifié', '0', 'Dossier envoyé', '1', 'Relance', '0']);
    livewire(MyNextTasks::class)
        ->assertCanSeeTableRecords(app(FollowUpService::class)->tasksOf(Activity::query(), auth()->user())->orderBy('planned_on')->get(), inOrder: true);
});

it('opens the prospects of one status from their counter', function () {
    $this->actingAs(($this->account)('ines@crmnc.test'));

    livewire(ListCompanies::class)
        ->set('activeTab', 'prospects')
        ->set('tableFilters', ['commercial_status' => ['value' => 'dossier_envoye']])
        ->assertCanSeeTableRecords([($this->company)('Cosmética Verde Andalucía SL')])
        ->assertCanNotSeeTableRecords([($this->company)('Atelier Sauge')]);
});

it('counts what the committee has to do', function () {
    $this->actingAs(($this->account)('comite@crmnc.test'));

    livewire(EvaluatorAttention::class)
        ->assertSeeInOrder(['Ingrédients à revoir', '1', 'Dossiers à contrôler', '0', 'Dossiers en étude', '1', '0 en retard', 'Dérogations proches de leur fin', '1'])
        ->assertSeeHtml(['?tab=submitted', '?tab=to_check', '?tab=under_study', '?tab=expiring']);

    $this->travel(7)->days();
    livewire(EvaluatorAttention::class)->assertSee('1 en retard');
});

it('lists only the tasks of the person signed in', function () {
    $other = User::factory()->gestionnaire()->create();
    $this->actingAs($other);
    livewire(MyNextTasks::class)->assertCountTableRecords(0)->assertSee('Aucune tâche');

    $company = ($this->company)('Atelier Sauge');
    $task = app(ActivityService::class)->plan($company, $other, ['type' => ActivityType::Call, 'planned_on' => ParisCalendar::today()->toDateString(), 'owner_id' => $other->getKey()]);
    livewire(MyNextTasks::class)->assertCanSeeTableRecords([$task])->assertCountTableRecords(1);
});

it('tells an established member where things stand', function () {
    $company = ($this->company)('Savonnerie des Alpilles');
    $home = ($this->home)($company);
    $end = $home['membership']->ends_on->format('d/m/Y');

    expect($home['attestation']->membership_id)->toBe($home['membership']->getKey())
        ->and(array_column($home['todo'], 'label'))->toBe(["Renouveler l'adhésion, qui se termine le {$end}", 'Régler le solde : 80,00 €'])
        ->and(($this->products)($company))->toBe(['Savon au miel' => "Accepté, sur l'attestation", 'Savon doré' => "Accepté, sur l'attestation"]);

    $this->actingAs(($this->account)('adherent@crmnc.test'));
    get('/portal')->assertOk()
        ->assertSee(["Active jusqu'au {$end}", $home['attestation']->number, route('attestations.download', $home['attestation']), 'Savon au miel'])
        ->assertDontSee(['Crème mains au karité', 'Laboratoire Crèmes du Vercors', 'Relancer pour le solde', 'Tâches']);
});

it('tells a member what the committee expects from them', function () {
    $company = ($this->company)('Laboratoire Crèmes du Vercors');
    $due = Formula::query()->where('internal_code', 'CREME-MAINS')->sole()->versions()->sole()->evaluation->due_at->timezone('Europe/Paris')->format('d/m/Y');

    expect(($this->todo)($company))->toBe([
        'Compléter : Aloe vera 200:1 (informations demandées)',
        'Renouveler les documents : Beurre de karité brut bio (approuvé jusqu\'au '.ParisCalendar::today()->addDays(30)->format('d/m/Y').')',
    ])->and(($this->products)($company))->toBe([
        'Crème mains au karité' => "En étude, réponse prévue avant le {$due}",
        'Crème visage à la mauve' => 'Brouillon',
    ]);

    $this->travel(7)->days();
    expect(($this->products)($company)['Crème mains au karité'])->toBe("En étude, réponse en retard (prévue avant le {$due})");
});

it('says so when a member has nothing to do', function () {
    $company = ($this->company)('Huilerie de la Drôme');
    expect(($this->home)($company))->toMatchArray(['todo' => [], 'attestation' => null])
        ->and(($this->products)($company))->toBe(['Huile corps au tournesol' => "Accepté, pas encore sur l'attestation"]);

    $this->actingAs(User::factory()->adherent($company)->create());
    Filament::setCurrentPanel('portal');
    livewire(MemberOverview::class)->assertSee(['Rien à faire pour le moment', 'Aucune attestation en cours']);
});

it('asks for an incomplete file until a newer version is submitted', function () {
    $company = ($this->company)('Laboratoire Crèmes du Vercors');
    $version = Formula::query()->where('internal_code', 'CREME-MAINS')->sole()->versions()->sole();
    FormulaVersion::query()->whereKey($version)->update(['workflow_status' => FormulaVersionStatus::Incomplet]);
    expect(($this->todo)($company))->toContain('Compléter : CREME-MAINS, version 1 (dossier incomplet)')
        ->and(($this->products)($company)['Crème mains au karité'])->toBe('Dossier incomplet');

    FormulaVersion::query()->whereKey($version)->update(['workflow_status' => FormulaVersionStatus::AttenteInfo]);
    expect(($this->todo)($company))->toContain('Compléter : CREME-MAINS, version 1 (informations demandées)');

    $newer = app(FormulaVersionCreationService::class)->createDraft($version->formula, ($this->account)('cremes@crmnc.test'), copyFrom: $version);
    expect(($this->todo)($company))->toContain('Soumettre : CREME-MAINS, version 2 (prête)', 'Compléter : CREME-MAINS, version 1 (informations demandées)');

    FormulaVersion::query()->whereKey($newer)->update(['submitted_at' => now(), 'workflow_status' => FormulaVersionStatus::Soumis]);
    expect(implode(' ', ($this->todo)($company)))->not->toContain('CREME-MAINS');
});

it('asks to replace an ingredient only where its refusal matters', function () {
    $company = ($this->company)('Savonnerie des Alpilles');
    $perfume = LabIngredient::query()->where('commercial_name', 'Parfum miel doux')->sole();
    expect(implode(' ', ($this->todo)($company)))->not->toContain('Parfum');

    $this->travel(46)->days();
    expect(($this->todo)($company))->toContain('Remplacer ou soumettre de nouveau : Parfum miel doux (refusé)')
        ->and(($this->products)($company)['Savon au miel'])->toBe("Accepté, mais un ingrédient n'est plus valide");

    $company->products()->update(['commercial_status' => 'retire']);
    expect(implode(' ', ($this->todo)($company)))->not->toContain('Parfum')
        ->and(($this->products)($company))->toBe([]);
});

it('explains a membership that is pending, upcoming or over', function () {
    $company = Company::factory()->create();
    expect(($this->home)($company)['membership'])->toBeNull();

    $pending = Membership::factory()->for($company)->create(['amount_due' => 0]);
    $this->actingAs(User::factory()->adherent($company)->create());
    Filament::setCurrentPanel('portal');
    livewire(MemberOverview::class)->assertSee("En attente d'activation");

    Membership::query()->whereKey($pending)->update(['status' => 'active', 'activated_at' => now()]);
    livewire(MemberOverview::class)->assertSee("Active jusqu'au");

    $this->travel(13)->months();
    livewire(MemberOverview::class)->assertSee('Terminée depuis le')->assertSee("Renouveler l'adhésion, terminée le");
});

it('asks the member to finish what only they can finish', function () {
    $company = ($this->company)('Laboratoire Crèmes du Vercors');
    $hugo = ($this->account)('cremes@crmnc.test');
    $draft = Formula::query()->where('internal_code', 'CREME-VISAGE')->sole()->versions()->sole();

    // Waiting for the committee only: nothing to ask.
    expect(implode(' ', ($this->todo)($company)))->not->toContain('CREME-VISAGE');

    $draft->lines()->where('position', 2)->sole()->update(['percentage' => 10]);
    expect(($this->todo)($company))->toContain('Terminer : CREME-VISAGE, version 1 (formule incomplète)');
    $draft->lines()->where('position', 2)->sole()->update(['percentage' => 15, 'lab_ingredient_id' => null]);
    expect(($this->todo)($company))->toContain('Terminer : CREME-VISAGE, version 1 (formule incomplète)');

    $company->products()->where('name', 'like', 'Crème visage%')->sole()->update(['current_formula_version_id' => null]);
    expect(($this->todo)($company))->toContain('Choisir une formule : Crème visage à la mauve');

    $hand = Formula::query()->where('internal_code', 'CREME-MAINS')->sole()->versions()->sole();
    FormulaVersion::query()->whereKey($hand)->update(['workflow_status' => FormulaVersionStatus::Refuse]);
    expect(($this->todo)($company))->toContain('Corriger : CREME-MAINS, version 1 (formule refusée)');

    $newer = app(FormulaVersionCreationService::class)->createDraft($hand->formula, $hugo, copyFrom: $hand);
    expect(implode(' ', ($this->todo)($company)))->not->toContain('Corriger : CREME-MAINS');

    FormulaVersion::query()->whereKey($newer)->update(['submitted_at' => now(), 'workflow_status' => FormulaVersionStatus::Accepte]);
    expect(($this->todo)($company))->toContain('Choisir la version acceptée : Crème mains au karité (CREME-MAINS, version 2)');
});

it('warns about an ingredient of a formula under study, even without a product', function () {
    $company = ($this->company)('Laboratoire Crèmes du Vercors');
    $company->products()->get()->each->delete();
    Formula::query()->where('internal_code', 'CREME-VISAGE')->sole()->versions()->sole()->lines()->delete();
    $this->travel(31)->days();

    expect(($this->todo)($company))->toContain('Soumettre de nouveau : Beurre de karité brut bio (approbation expirée)');
});

it('opens the page where the member can act', function () {
    $company = ($this->company)('Laboratoire Crèmes du Vercors');
    $url = fn (string $label): ?string => collect(($this->home)($company)['todo'])->first(fn (array $item): bool => str_starts_with($item['label'], $label))['url'] ?? null;

    expect($url('Renouveler les documents : Beurre de karité'))->toEndWith('/edit')
        // The committee's comment is on the record page.
        ->and($url('Compléter : Aloe vera'))->not->toBeNull()->not->toEndWith('/edit');

    $version = FormulaVersion::query()->whereRelation('formula', 'internal_code', 'CREME-MAINS')->sole();
    $version->forceFill(['workflow_status' => FormulaVersionStatus::Incomplet])->saveQuietly();
    app(FormulaVersionCreationService::class)->createDraft($version->formula, ($this->account)('cremes@crmnc.test'), copyFrom: $version);
    expect($url('Soumettre : CREME-MAINS, version 2'))->toEndWith('/edit')
        ->and($url('Compléter : CREME-MAINS, version 1'))->not->toBeNull()->not->toEndWith('/edit');

    $this->actingAs(($this->account)('cremes@crmnc.test'));
    $this->get($url('Soumettre : CREME-MAINS, version 2'))->assertOk()->assertSee('Soumettre la formule');

    $this->travel(31)->days();
    expect($url('Soumettre de nouveau : Beurre de karité'))->toEndWith('/edit');
    $this->get($url('Soumettre de nouveau : Beurre de karité'))->assertOk()->assertSee('Soumettre pour revue');
});

it('still recognises an attested product after its formula is renamed', function () {
    $company = ($this->company)('Savonnerie des Alpilles');
    Formula::query()->where('internal_code', 'SAVON-MIEL')->sole()->update(['internal_code' => 'SAVON-2027']);

    expect(($this->products)($company)['Savon au miel'])->toBe("Accepté, sur l'attestation");
});

it('counts on the home page what the linked list shows', function (string $widget) {
    $this->actingAs(($this->account)('admin@crmnc.test'));
    $stats = (fn (): array => $this->getStats())->call(new $widget);

    foreach ($stats as $stat) {
        $url = parse_url($stat->getUrl());
        parse_str($url['query'], $query);
        $resource = collect(Filament::getPanel('admin')->getResources())->first(fn (string $resource): bool => str_ends_with($url['path'], '/'.$resource::getSlug()));
        $list = livewire($resource::getPages()['index']->getPage())->set('activeTab', $query['tab']);

        if (isset($query['filters'])) {
            $list->set('tableFilters', $query['filters']);
        }

        $list->assertCountTableRecords((int) $stat->getValue());
    }
})->with([ManagerAttention::class, EvaluatorAttention::class, ProspectsOverview::class]);

it('does not run more queries when there are more products', function () {
    $company = ($this->company)('Huilerie de la Drôme');
    $count = function (Closure $work): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $lists = fn () => app(FollowUpService::class)->attestationsToPrepare(Membership::query())->count();
    $incomplete = fn () => app(FollowUpService::class)->attestationsToComplete(Attestation::query())->count();
    $home = fn () => ($this->home)($company);
    Attestation::factory()->for($company->memberships()->sole())->create();
    [$listsBefore, $incompleteBefore, $homeBefore] = [$count($lists), $count($incomplete), $count($home)];

    $product = $company->products()->sole();
    foreach (range(1, 15) as $number) {
        $product->replicate()->fill(['name' => "Huile {$number}"])->save();
    }

    expect($count($lists))->toBeLessThanOrEqual($listsBefore)->and($count($incomplete))->toBeLessThanOrEqual($incompleteBefore)->and($count($home))->toBeLessThanOrEqual($homeBefore);
});

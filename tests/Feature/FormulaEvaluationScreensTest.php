<?php

use App\Enums\DerogationScope;
use App\Enums\DocumentType;
use App\Enums\EvaluationDecision;
use App\Enums\EvaluationStatus;
use App\Filament\Resources\Derogations\DerogationResource;
use App\Filament\Resources\Derogations\Pages\ListDerogations;
use App\Filament\Resources\Derogations\Pages\ViewDerogation;
use App\Filament\Resources\FormulaEvaluations\FormulaEvaluationResource;
use App\Filament\Resources\FormulaEvaluations\Pages\ListFormulaEvaluations;
use App\Filament\Resources\FormulaEvaluations\Pages\ViewFormulaEvaluation;
use App\Filament\Resources\FormulaVersions\Pages\EditFormulaVersion;
use App\Filament\Resources\FormulaVersions\Pages\ViewFormulaVersion;
use App\Filament\Resources\IngredientReviews\Pages\ViewIngredientReview;
use App\Filament\Resources\LabIngredients\Pages\ViewLabIngredient;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Models\Derogation;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaEvaluation;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\Product;
use App\Models\User;
use App\Services\DerogationService;
use App\Services\FormulaEvaluationDecisionService;
use App\Services\FormulaEvaluationService;
use App\Services\FormulaEvaluationSlaService;
use App\Services\FormulaVersionSubmissionService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use App\Services\ProductReadinessService;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->evaluator = User::factory()->evaluateur()->create(['name' => 'Camille Comité']);
    $this->formula = Formula::factory()->for($this->adherent->company)->create(['internal_code' => 'CREME-5']);
    $this->evaluations = app(FormulaEvaluationService::class);

    $this->review = function (bool $approve): IngredientReview {
        $ingredient = LabIngredient::factory()->for($this->adherent->company)->create(['commercial_name' => 'Karité brut']);
        Document::factory()->for($ingredient, 'documentable')->create(['type' => DocumentType::Certificate]);
        $review = app(IngredientReviewSubmissionService::class)->submit($ingredient, $this->adherent);
        $decisions = app(IngredientReviewDecisionService::class);

        return $approve ? $decisions->approve($review, $this->evaluator, null) : $decisions->refuse($review, $this->evaluator, 'Non conforme.');
    };

    $this->draftLine = fn (LabIngredient $ingredient): FormulaLine => FormulaLine::factory()
        ->for(FormulaVersion::factory()->for($this->formula)->state(['version_number' => (int) $this->formula->versions()->max('version_number') + 1]), 'version')
        ->create(['ingredient_ref_id' => $ingredient->ingredient_ref_id, 'lab_ingredient_id' => $ingredient->getKey(), 'percentage' => 100, 'position' => 1]);

    $this->submitted = fn (): FormulaEvaluation => app(FormulaVersionSubmissionService::class)
        ->submit(($this->draftLine)(($this->review)(true)->labIngredient)->version, $this->adherent)->evaluation;

    $this->actAs = function (User $user, string $panel = 'admin'): void {
        $this->actingAs($user);
        Filament::setCurrentPanel($panel);
    };
});

it('keeps members out of the evaluation and derogation screens', function () {
    $evaluation = ($this->submitted)();

    $this->actingAs($this->adherent);
    $this->get(FormulaEvaluationResource::getUrl('view', ['record' => $evaluation], panel: 'admin'))->assertForbidden();
    $this->get(DerogationResource::getUrl('index', panel: 'admin'))->assertForbidden();

    expect(Filament::getPanel('portal')->getResources())
        ->not->toContain(FormulaEvaluationResource::class)
        ->not->toContain(DerogationResource::class);
});

it('sorts evaluations into tabs', function () {
    $new = ($this->submitted)();
    $underStudy = $this->evaluations->markComplete(($this->submitted)(), $this->evaluator);
    $waiting = app(FormulaEvaluationSlaService::class)->pause($this->evaluations->markComplete(($this->submitted)(), $this->evaluator), $this->evaluator, 'Info.');
    $decided = app(FormulaEvaluationDecisionService::class)->refuse($this->evaluations->markComplete(($this->submitted)(), $this->evaluator), $this->evaluator, 'Non.');
    $all = compact('new', 'underStudy', 'waiting', 'decided');

    ($this->actAs)($this->evaluator);

    foreach (['to_check' => 'new', 'under_study' => 'underStudy', 'waiting' => 'waiting', 'decided' => 'decided'] as $tab => $expected) {
        livewire(ListFormulaEvaluations::class)
            ->set('activeTab', $tab)
            ->assertCanSeeTableRecords([$all[$expected]])
            ->assertCanNotSeeTableRecords(array_values(array_diff_key($all, [$expected => true])));
    }
});

it('walks an evaluation from reception to acceptance', function () {
    $evaluation = ($this->submitted)();
    ($this->actAs)($this->evaluator);
    $page = fn () => livewire(ViewFormulaEvaluation::class, ['record' => $evaluation->getRouteKey()]);

    $page()->assertActionHidden('accept')->callAction('markComplete')->assertNotified();
    $page()->callAction('pause', data: ['comment' => ''])->assertHasFormErrors(['comment' => 'required']);
    $page()->callAction('pause', data: ['comment' => 'Précisez le pH.'])->assertHasNoFormErrors();
    expect($evaluation->refresh()->workflow_status)->toBe(EvaluationStatus::Waiting);
    $page()->assertActionHidden('answerChecks')->callAction('resume');

    $page()->callAction('accept')->assertNotified('Cette formule ne peut pas encore être acceptée');
    expect($evaluation->refresh()->decision)->toBeNull();

    $answers = $evaluation->checks()->pluck('id')->mapWithKeys(fn (int $id): array => ["check_{$id}" => ['result' => 'conforme', 'comment' => 'Vu.']])->all();
    $page()->callAction('answerChecks', data: $answers)->assertHasNoFormErrors();
    expect($evaluation->checks()->whereNull('result')->exists())->toBeFalse();

    $page()->callAction('accept', data: ['summary' => 'Conforme au label.'])->assertHasNoFormErrors();

    expect($evaluation->refresh()->decision)->toBe(EvaluationDecision::Accepted);
    $page()->assertSee('Conforme au label.')->assertActionHidden('refuse')->assertActionHidden('answerChecks');
});

it('lets a gestionnaire look but not act', function () {
    $evaluation = ($this->submitted)();
    ($this->actAs)(User::factory()->gestionnaire()->create());

    livewire(ViewFormulaEvaluation::class, ['record' => $evaluation->getRouteKey()])
        ->assertOk()
        ->assertActionHidden('markComplete')
        ->assertActionHidden('markIncomplete');
});

it('grants a line derogation from the ingredient review and unblocks the formula', function () {
    $review = ($this->review)(false);
    $line = ($this->draftLine)($review->labIngredient);
    ($this->actAs)($this->evaluator);

    livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()])
        ->callAction('grantDerogation', data: [
            'scope' => DerogationScope::Line->value,
            'formula_line_id' => $line->getKey(),
            'reason' => 'Usage limité à cette ligne.',
            'effective_from' => today()->toDateString(),
            'expires_at' => today()->addMonth()->toDateString(),
        ])
        ->assertHasNoFormErrors()
        ->assertNotified('Dérogation accordée');

    expect(Derogation::query()->sole()->formula_line_id)->toBe($line->getKey());

    ($this->actAs)($this->adherent, 'portal');
    livewire(EditFormulaVersion::class, ['record' => $line->formula_version_id])->assertActionEnabled('submit');
});

it('requires the target and the expiry in the derogation form', function () {
    $review = ($this->review)(false);
    ($this->actAs)($this->evaluator);

    livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()])
        ->callAction('grantDerogation', data: [
            'scope' => DerogationScope::Line->value,
            'reason' => 'Motif.',
            'effective_from' => today()->toDateString(),
        ])
        ->assertHasFormErrors(['formula_line_id' => 'required', 'expires_at' => 'required']);
});

it('lifts a derogation from its page', function () {
    $ingredient = ($this->review)(false)->labIngredient;
    $derogation = Derogation::factory()->for($ingredient)->create();
    ($this->actAs)($this->evaluator);

    livewire(ListDerogations::class)->assertCanSeeTableRecords([$derogation]);
    livewire(ViewDerogation::class, ['record' => $derogation->getRouteKey()])
        ->callAction('lift', data: ['lift_reason' => 'Plus nécessaire.'])
        ->assertHasNoFormErrors();

    expect($derogation->refresh()->lift_reason)->toBe('Plus nécessaire.');
    livewire(ViewDerogation::class, ['record' => $derogation->getRouteKey()])->assertActionHidden('lift');

    ($this->actAs)(User::factory()->gestionnaire()->create());
    livewire(ViewDerogation::class, ['record' => Derogation::factory()->for($ingredient)->create()->getRouteKey()])->assertActionHidden('lift');
});

it('shows members the evaluation and derogations without naming the evaluator', function () {
    $evaluation = app(FormulaEvaluationSlaService::class)->pause(
        $this->evaluations->markComplete(($this->submitted)(), $this->evaluator),
        $this->evaluator,
        'Précisez le fournisseur du beurre.',
    );
    $ingredient = $evaluation->formulaVersion->lines()->firstOrFail()->labIngredient;
    app(DerogationService::class)->grant($ingredient, $this->evaluator, [
        'scope' => 'tous_usages', 'reason' => 'Dérogation temporaire.', 'effective_from' => today()->toDateString(), 'is_permanent' => true,
    ]);
    ($this->actAs)($this->adherent, 'portal');

    livewire(ViewFormulaVersion::class, ['record' => $evaluation->formula_version_id])
        ->assertSee('Précisez le fournisseur du beurre.')
        ->assertDontSee('Camille Comité');
    livewire(ViewLabIngredient::class, ['record' => $ingredient->getRouteKey()])
        ->assertSee('Dérogation temporaire.')
        ->assertDontSee('Camille Comité');
});

it('tells the member when a line cannot be removed because of a derogation', function () {
    $ingredient = ($this->review)(false)->labIngredient;
    $line = ($this->draftLine)($ingredient);
    Derogation::factory()->for($ingredient)->create(['scope' => DerogationScope::Line, 'formula_line_id' => $line->getKey()]);
    ($this->actAs)($this->adherent, 'portal');

    livewire(EditFormulaVersion::class, ['record' => $line->formula_version_id])
        ->set('data.lines', [])
        ->call('save')
        ->assertSee('une dérogation porte sur cet élément');

    expect($line->fresh())->not->toBeNull();
});

it('follows the formula on the product cockpit and reports technical eligibility', function () {
    $evaluation = $this->evaluations->markComplete(($this->submitted)(), $this->evaluator);
    $product = Product::factory()->for($this->adherent->company)->create(['current_formula_version_id' => $evaluation->formula_version_id]);
    $assess = fn (): array => app(ProductReadinessService::class)->assess(Product::query()->findOrFail($product->getKey()));

    expect($assess()['stage'])->toBe('review')->and($assess()['is_eligible'])->toBeFalse();

    $this->evaluations->answerChecks($evaluation, $this->evaluator, $evaluation->checks()->pluck('id')->mapWithKeys(fn (int $id): array => [$id => ['result' => 'conforme']])->all());
    app(FormulaEvaluationDecisionService::class)->accept($evaluation, $this->evaluator);

    expect($assess()['stage_label'])->toBe('Formule acceptée')->and($assess()['is_eligible'])->toBeTrue();

    $ingredient = $evaluation->formulaVersion->lines()->firstOrFail()->labIngredient;
    $ingredient->update(['grade' => 'Autre']);
    expect($assess()['is_eligible'])->toBeFalse();

    app(DerogationService::class)->grant($ingredient, $this->evaluator, [
        'scope' => 'produit', 'product_id' => $product->getKey(), 'reason' => 'Ce produit seulement.', 'effective_from' => today()->toDateString(), 'is_permanent' => true,
    ]);
    $otherProduct = Product::factory()->for($this->adherent->company)->create(['current_formula_version_id' => $evaluation->formula_version_id]);

    expect($assess()['is_eligible'])->toBeTrue()
        ->and(app(ProductReadinessService::class)->assess($otherProduct)['is_eligible'])->toBeFalse();

    ($this->actAs)($this->adherent, 'portal');
    livewire(ViewProduct::class, ['record' => $product->getRouteKey()])->assertSee('Formule acceptée')->assertSee('Éligible');
});

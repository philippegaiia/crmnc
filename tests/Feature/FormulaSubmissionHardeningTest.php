<?php

use App\Enums\DocumentType;
use App\Filament\Resources\Formulas\Pages\EditFormula;
use App\Filament\Resources\FormulaVersions\FormulaVersionResource;
use App\Filament\Resources\FormulaVersions\Pages\EditFormulaVersion;
use App\Filament\Resources\FormulaVersions\Pages\ListFormulaVersions;
use App\Filament\Resources\FormulaVersions\Pages\ViewFormulaVersion;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\IngredientRef;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\Product;
use App\Models\User;
use App\Services\FormulaVersionSubmissionService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use App\Services\ProductReadinessService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->evaluator = User::factory()->evaluateur()->create();
    $this->formula = Formula::factory()->for($this->adherent->company)->create();

    $this->ingredient = function (string $genericName, bool $approve = true): array {
        $ingredient = LabIngredient::factory()
            ->for($this->adherent->company)
            ->for(IngredientRef::factory()->state(['display_name' => $genericName]), 'ingredientRef')
            ->create();
        Document::factory()->for($ingredient, 'documentable')->create(['type' => DocumentType::Certificate]);
        $review = app(IngredientReviewSubmissionService::class)->submit($ingredient, $this->adherent);

        if ($approve) {
            app(IngredientReviewDecisionService::class)->approve($review, $this->evaluator, null);
        }

        return [$ingredient->refresh(), $review];
    };

    $this->version = function (int $number, array $lines): FormulaVersion {
        $version = FormulaVersion::factory()->for($this->formula)->create(['version_number' => $number]);

        foreach ($lines as $position => [$ingredient, $percentage]) {
            FormulaLine::factory()->for($version, 'version')->create([
                'ingredient_ref_id' => $ingredient->ingredient_ref_id,
                'lab_ingredient_id' => $ingredient->getKey(),
                'percentage' => $percentage,
                'position' => $position + 1,
            ]);
        }

        return $version->refresh();
    };

    $this->portal = function (): void {
        $this->actingAs($this->adherent);
        Filament::setCurrentPanel('portal');
    };
});

it('drops a laboratory ingredient link that no longer matches its generic ingredient when copying', function () {
    [$water] = ($this->ingredient)('Eau');
    [$glycerine] = ($this->ingredient)('Glycérine');
    $source = app(FormulaVersionSubmissionService::class)->submit(
        ($this->version)(1, [[$water, 70], [$glycerine, 30]]),
        $this->adherent,
    );
    $glycerine->update(['ingredient_ref_id' => IngredientRef::factory()->create()->getKey()]);

    ($this->portal)();

    livewire(ViewFormulaVersion::class, ['record' => $source->getRouteKey()])
        ->callAction('newVersion')
        ->assertHasNoErrors();

    $copy = $this->formula->versions()->where('version_number', 2)->sole();
    $copiedGlycerineLine = $copy->lines()->where('position', 2)->sole();

    expect($copy->lines()->count())->toBe(2)
        ->and($copiedGlycerineLine->lab_ingredient_id)->toBeNull()
        ->and($copiedGlycerineLine->ingredient_ref_id)->toBe($source->lines()->where('position', 2)->sole()->ingredient_ref_id)
        ->and($copy->lines()->where('position', 1)->sole()->lab_ingredient_id)->toBe($water->getKey());
});

it('copies the latest version, not the first one', function () {
    [$water] = ($this->ingredient)('Eau');
    [$glycerine] = ($this->ingredient)('Glycérine');
    [$oil] = ($this->ingredient)('Huile');
    ($this->version)(1, [[$water, 70], [$glycerine, 30]]);
    ($this->version)(2, [[$water, 60], [$glycerine, 30], [$oil, 10]]);

    ($this->portal)();

    livewire(EditFormula::class, ['record' => $this->formula->getRouteKey()])
        ->callAction('newVersion');

    expect($this->formula->versions()->where('version_number', 3)->sole()->lines()->count())->toBe(3);
});

it('protects a submitted version even from an instance loaded before submission', function () {
    [$water] = ($this->ingredient)('Eau');
    $version = ($this->version)(1, [[$water, 100]]);
    $staleInstance = FormulaVersion::query()->findOrFail($version->getKey());

    app(FormulaVersionSubmissionService::class)->submit($version, $this->adherent);

    expect(fn () => $staleInstance->update(['version_note' => 'Réécrite après soumission']))->toThrow(ValidationException::class)
        ->and(fn () => FormulaVersion::query()->findOrFail($version->getKey())->delete())->toThrow(ValidationException::class);

    $staleForDelete = FormulaVersion::query()->findOrFail($version->getKey());
    $staleForDelete->setRawAttributes([...$staleForDelete->getAttributes(), 'submitted_at' => null], sync: true);

    expect(fn () => $staleForDelete->delete())->toThrow(ValidationException::class)
        ->and($version->refresh()->version_note)->not->toBe('Réécrite après soumission');
});

it('does not show the composition as complete on the cockpit when a percentage is missing', function () {
    [$water] = ($this->ingredient)('Eau');
    [$glycerine] = ($this->ingredient)('Glycérine');
    $version = ($this->version)(1, [[$water, 100], [$glycerine, null]]);
    $product = Product::factory()->for($this->adherent->company)->create(['current_formula_version_id' => $version->getKey()]);

    $checks = collect(app(ProductReadinessService::class)->assess($product)['checks'])->keyBy('key');

    expect($checks['formula_total']['passed'])->toBeFalse();
});

it('names the blocking lines when a submission is rejected', function () {
    [$water] = ($this->ingredient)('Eau');
    [$glycerine] = ($this->ingredient)('Glycérine');
    $version = ($this->version)(1, [[$water, 70], [$glycerine, null]]);

    try {
        app(FormulaVersionSubmissionService::class)->submit($version, $this->adherent);
        $this->fail('The submission should have been rejected.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['formula'])->toContain('Ligne 2 — Glycérine : Pourcentage manquant');
    }
});

it('skips submitted versions when bulk deleting', function () {
    [$water] = ($this->ingredient)('Eau');
    $submitted = app(FormulaVersionSubmissionService::class)->submit(($this->version)(1, [[$water, 100]]), $this->adherent);
    $draft = ($this->version)(2, [[$water, 100]]);

    ($this->portal)();

    livewire(ListFormulaVersions::class)
        ->selectTableRecords([$submitted->getKey(), $draft->getKey()])
        ->callAction(TestAction::make('delete')->table()->bulk());

    expect(FormulaVersion::query()->whereKey($submitted->getKey())->exists())->toBeTrue()
        ->and($submitted->lines()->count())->toBe(1)
        ->and(FormulaVersion::query()->whereKey($draft->getKey())->exists())->toBeFalse();
});

it('walks a formula from pending ingredient to frozen submission', function () {
    [$water] = ($this->ingredient)('Eau');
    [$glycerine, $pendingReview] = ($this->ingredient)('Glycérine', approve: false);
    $version = ($this->version)(1, [[$water, 70], [$glycerine, 30]]);

    ($this->portal)();

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->assertActionDisabled('submit');

    app(IngredientReviewDecisionService::class)->approve(IngredientReview::query()->findOrFail($pendingReview->getKey()), $this->evaluator, null);

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->assertActionEnabled('submit')
        ->callAction('submit');

    $this->get(FormulaVersionResource::getUrl('edit', ['record' => $version], panel: 'portal'))->assertForbidden();

    expect(fn () => $version->lines()->firstOrFail()->update(['percentage' => 50]))->toThrow(ValidationException::class)
        ->and($version->refresh()->submitted_at)->not->toBeNull();
});

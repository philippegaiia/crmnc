<?php

use App\Enums\DocumentType;
use App\Enums\FormulaVersionStatus;
use App\Filament\Resources\Formulas\Pages\EditFormula;
use App\Filament\Resources\FormulaVersions\Pages\ViewFormulaVersion;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\Product;
use App\Models\User;
use App\Services\FormulaVersionCreationService;
use App\Services\FormulaVersionSubmissionService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use App\Services\ProductReadinessService;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->formula = Formula::factory()->for($this->adherent->company)->create();

    $this->submittedVersion = function (): FormulaVersion {
        $version = FormulaVersion::factory()->for($this->formula)->create(['version_number' => 1]);

        foreach ([[70, 1, 'Eau déminéralisée'], [30, 2, null]] as [$percentage, $position, $comment]) {
            $ingredient = LabIngredient::factory()->for($this->adherent->company)->create();
            Document::factory()->for($ingredient, 'documentable')->create(['type' => DocumentType::Certificate]);
            $review = app(IngredientReviewSubmissionService::class)->submit($ingredient, $this->adherent);
            app(IngredientReviewDecisionService::class)->approve($review, User::factory()->evaluateur()->create(), null);

            FormulaLine::factory()->for($version, 'version')->create([
                'ingredient_ref_id' => $ingredient->ingredient_ref_id,
                'lab_ingredient_id' => $ingredient->getKey(),
                'percentage' => $percentage,
                'position' => $position,
                'technical_comment' => $comment,
            ]);
        }

        return app(FormulaVersionSubmissionService::class)->submit($version->refresh(), $this->adherent);
    };

    $this->lineValues = fn (FormulaVersion $version): array => $version->lines()
        ->get(['ingredient_ref_id', 'lab_ingredient_id', 'percentage', 'position', 'technical_comment', 'is_qsp'])
        ->map(fn (FormulaLine $line): array => $line->only(['ingredient_ref_id', 'lab_ingredient_id', 'percentage', 'position', 'technical_comment', 'is_qsp']))
        ->all();
});

it('copies every line of a version into the next draft', function () {
    $source = ($this->submittedVersion)();

    $copy = app(FormulaVersionCreationService::class)->createDraft($this->formula, $this->adherent, copyFrom: $source);

    expect($copy->version_number)->toBe(2)
        ->and($copy->workflow_status)->toBe(FormulaVersionStatus::Brouillon)
        ->and($copy->submitted_at)->toBeNull()
        ->and(($this->lineValues)($copy))->toBe(($this->lineValues)($source))
        ->and($source->refresh()->lines()->count())->toBe(2)
        ->and($source->submitted_at)->not->toBeNull();
});

it('refuses to copy a version from another formula', function () {
    $source = ($this->submittedVersion)();
    $otherFormula = Formula::factory()->for($this->adherent->company)->create();

    expect(fn () => app(FormulaVersionCreationService::class)->createDraft($otherFormula, $this->adherent, copyFrom: $source))
        ->toThrow(ValidationException::class);

    expect($otherFormula->versions()->count())->toBe(0);
});

it('creates a new version from a submitted version in the panel', function () {
    $source = ($this->submittedVersion)();
    $this->actingAs($this->adherent);
    Filament::setCurrentPanel('portal');

    livewire(ViewFormulaVersion::class, ['record' => $source->getRouteKey()])
        ->callAction('newVersion');

    $copy = $this->formula->versions()->where('version_number', 2)->sole();

    expect(($this->lineValues)($copy))->toBe(($this->lineValues)($source));
});

it('hides new-version creation from evaluators', function () {
    $source = ($this->submittedVersion)();
    $this->actingAs(User::factory()->evaluateur()->create());
    Filament::setCurrentPanel('admin');

    livewire(ViewFormulaVersion::class, ['record' => $source->getRouteKey()])
        ->assertActionHidden('newVersion');
});

it('copies the latest version when starting a new version from the formula', function () {
    ($this->submittedVersion)();
    $this->actingAs($this->adherent);
    Filament::setCurrentPanel('portal');

    livewire(EditFormula::class, ['record' => $this->formula->getRouteKey()])
        ->callAction('newVersion');

    expect($this->formula->versions()->where('version_number', 2)->sole()->lines()->count())->toBe(2);
});

it('shows a submitted current formula on the product cockpit', function () {
    $source = ($this->submittedVersion)();
    $product = Product::factory()->for($this->adherent->company)->create(['current_formula_version_id' => $source->getKey()]);

    $assessment = app(ProductReadinessService::class)->assess($product);

    expect($assessment['stage'])->toBe('submitted')
        ->and($assessment['stage_label'])->toBe('Formule soumise')
        ->and(collect($assessment['checks'])->keyBy('key')['ingredient_approvals']['passed'])->toBeTrue();

    $this->actingAs($this->adherent);
    Filament::setCurrentPanel('portal');

    livewire(ViewProduct::class, ['record' => $product->getRouteKey()])
        ->assertSee('Formule soumise');
});

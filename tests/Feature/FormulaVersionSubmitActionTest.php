<?php

use App\Enums\DocumentType;
use App\Enums\FormulaVersionStatus;
use App\Filament\Resources\FormulaVersions\FormulaVersionResource;
use App\Filament\Resources\FormulaVersions\Pages\EditFormulaVersion;
use App\Filament\Resources\FormulaVersions\Pages\ViewFormulaVersion;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\IngredientRef;
use App\Models\LabIngredient;
use App\Models\User;
use App\Services\FormulaVersionSubmissionService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->evaluator = User::factory()->evaluateur()->create();

    $this->ingredient = function (string $genericName, bool $approve = true): array {
        $ingredient = LabIngredient::factory()
            ->for($this->adherent->company)
            ->for(IngredientRef::factory()->state(['display_name' => $genericName]), 'ingredientRef')
            ->create(['commercial_name' => "{$genericName} commerciale"]);
        Document::factory()->for($ingredient, 'documentable')->create(['type' => DocumentType::Certificate]);
        $review = app(IngredientReviewSubmissionService::class)->submit($ingredient, $this->adherent);

        if ($approve) {
            app(IngredientReviewDecisionService::class)->approve($review, $this->evaluator, null);
        }

        return [$ingredient->refresh(), $review];
    };

    $this->version = function (bool $approveSecond = true): FormulaVersion {
        $version = FormulaVersion::factory()
            ->for(Formula::factory()->for($this->adherent->company))
            ->create(['version_note' => 'Note initiale']);

        foreach ([['Eau', 70, 1, true], ['Glycérine', 30, 2, $approveSecond]] as [$name, $percentage, $position, $approve]) {
            [$ingredient] = ($this->ingredient)($name, $approve);
            FormulaLine::factory()->for($version, 'version')->create([
                'ingredient_ref_id' => $ingredient->ingredient_ref_id,
                'lab_ingredient_id' => $ingredient->getKey(),
                'percentage' => $percentage,
                'position' => $position,
            ]);
        }

        return $version->refresh();
    };

    $this->actingAs($this->adherent);
    Filament::setCurrentPanel('portal');
});

it('shows the submission readiness and disables submission while a line is not ready', function () {
    $version = ($this->version)(approveSecond: false);

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->assertSee('Préparation à la soumission')
        ->assertSee('Glycérine')
        ->assertSee('Ingrédient soumis, en attente de revue')
        ->assertActionVisible('submit')
        ->assertActionDisabled('submit');
});

it('submits a ready version and opens it read-only', function () {
    $version = ($this->version)();

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->assertActionEnabled('submit')
        ->callAction('submit')
        ->assertRedirect(FormulaVersionResource::getUrl('view', ['record' => $version], panel: 'portal'));

    expect($version->refresh()->workflow_status)->toBe(FormulaVersionStatus::Soumis)
        ->and($version->submitted_at)->not->toBeNull();
});

it('saves pending edits before submitting', function () {
    $version = ($this->version)();

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->fillForm(['version_note' => 'Note mise à jour avant soumission'])
        ->callAction('submit');

    expect($version->refresh())
        ->version_note->toBe('Note mise à jour avant soumission')
        ->and($version->submitted_at)->not->toBeNull();
});

it('rejects pending edits that break readiness and keeps the draft', function () {
    $version = ($this->version)();
    $glycerine = $version->lines()->where('position', 2)->sole();

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->set("data.lines.record-{$glycerine->getKey()}.percentage", 20)
        ->callAction('submit')
        ->assertNotified();

    expect($version->refresh()->submitted_at)->toBeNull()
        ->and((float) $glycerine->refresh()->percentage)->toBe(20.0);
});

it('makes a submitted version read-only in the panel', function () {
    $version = app(FormulaVersionSubmissionService::class)->submit(($this->version)(), $this->adherent);

    $this->get(FormulaVersionResource::getUrl('edit', ['record' => $version], panel: 'portal'))
        ->assertForbidden();

    livewire(ViewFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->assertOk()
        ->assertSee('Eau')
        ->assertSee('Glycérine commerciale')
        ->assertSee('70 %')
        ->assertSee('100 %')
        ->assertActionHidden('edit')
        ->assertActionDoesNotExist('delete');
});

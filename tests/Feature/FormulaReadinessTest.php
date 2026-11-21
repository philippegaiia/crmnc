<?php

use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\IngredientRef;
use App\Models\LabIngredient;
use App\Models\User;
use App\Services\FormulaReadinessService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->evaluator = User::factory()->evaluateur()->create();
    $this->version = FormulaVersion::factory()
        ->for(Formula::factory()->for($this->adherent->company))
        ->create();

    $this->ingredient = function (string $genericName, string $state = 'approved'): LabIngredient {
        $ingredient = LabIngredient::factory()
            ->for($this->adherent->company)
            ->for(IngredientRef::factory()->state(['display_name' => $genericName]), 'ingredientRef')
            ->create();

        if ($state === 'draft') {
            return $ingredient;
        }

        Document::factory()->for($ingredient, 'documentable')->create(['type' => DocumentType::Certificate]);
        $review = app(IngredientReviewSubmissionService::class)->submit($ingredient, $this->adherent);
        $decisions = app(IngredientReviewDecisionService::class);

        match ($state) {
            'approved' => $decisions->approve($review, $this->evaluator, null),
            'refused' => $decisions->refuse($review, $this->evaluator, 'Non conforme.'),
            'information' => $decisions->requestInformation($review, $this->evaluator, 'Précisez.'),
            'under_review' => $decisions->startReview($review, $this->evaluator),
            'submitted' => null,
        };

        return $ingredient->refresh();
    };

    $this->line = function (?LabIngredient $ingredient, ?float $percentage, int $position, array $attributes = []): FormulaLine {
        return FormulaLine::factory()->for($this->version, 'version')->create([
            'ingredient_ref_id' => $ingredient?->ingredient_ref_id ?? IngredientRef::factory()->create(['display_name' => 'Générique libre'])->getKey(),
            'lab_ingredient_id' => $ingredient?->getKey(),
            'percentage' => $percentage,
            'position' => $position,
            ...$attributes,
        ]);
    };

    $this->assess = fn (): array => app(FormulaReadinessService::class)->assess($this->version->refresh());
    $this->check = fn (array $readiness, string $key): bool => collect($readiness['checks'])->keyBy('key')[$key]['passed'];
});

it('passes a complete version with approved ingredients totalling 100 %', function () {
    ($this->line)(($this->ingredient)('Eau'), 70, 1);
    ($this->line)(($this->ingredient)('Glycérine'), 30, 2);

    $readiness = ($this->assess)();

    expect($readiness['is_ready'])->toBeTrue()
        ->and($readiness['total'])->toBe(100.0)
        ->and($readiness['line_issues'])->toBe([])
        ->and(collect($readiness['checks'])->pluck('key')->all())->toBe([
            'lines_present', 'percentages_complete', 'total_100', 'ingredients_assigned', 'ingredients_approved',
        ]);
});

it('blocks an empty version', function () {
    $readiness = ($this->assess)();

    expect($readiness['is_ready'])->toBeFalse()
        ->and(($this->check)($readiness, 'lines_present'))->toBeFalse();
});

it('applies the 100 % rule within ±0.01 inclusive', function (float $waterPercentage, bool $passes) {
    ($this->line)(($this->ingredient)('Eau'), $waterPercentage, 1);
    ($this->line)(($this->ingredient)('Glycérine'), 30, 2);

    expect(($this->check)(($this->assess)(), 'total_100'))->toBe($passes);
})->with([
    '99.99' => [69.99, true],
    '100.00' => [70.0, true],
    '100.01' => [70.01, true],
    '99.98' => [69.98, false],
    '100.02' => [70.02, false],
]);

it('explains the gap to 100 %', function () {
    ($this->line)(($this->ingredient)('Eau'), 68.5, 1);
    ($this->line)(($this->ingredient)('Glycérine'), 30, 2);

    $detail = collect(($this->assess)()['checks'])->keyBy('key')['total_100']['detail'];

    expect($detail)->toContain('98,5 %')->toContain('Il manque 1,5 %');
});

it('reports missing percentages and unassigned ingredients per line, in line order', function () {
    ($this->line)(($this->ingredient)('Eau'), 70, 1);
    ($this->line)(null, 20, 3, ['ingredient_ref_id' => IngredientRef::factory()->create(['display_name' => 'Huile de tournesol'])->getKey()]);
    ($this->line)(($this->ingredient)('Glycérine'), null, 2);

    $readiness = ($this->assess)();

    expect($readiness['is_ready'])->toBeFalse()
        ->and(($this->check)($readiness, 'percentages_complete'))->toBeFalse()
        ->and(($this->check)($readiness, 'ingredients_assigned'))->toBeFalse()
        ->and($readiness['line_issues'])->toBe([
            ['position' => 2, 'ingredient' => 'Glycérine', 'message' => 'Pourcentage manquant'],
            ['position' => 3, 'ingredient' => 'Huile de tournesol', 'message' => 'Ingrédient du laboratoire à sélectionner'],
        ]);
});

it('names the laboratory ingredient status of each unapproved line', function (string $state, string $message) {
    ($this->line)(($this->ingredient)('Eau'), 70, 1);
    ($this->line)(($this->ingredient)('Glycérine', $state), 30, 2);

    $readiness = ($this->assess)();

    expect(($this->check)($readiness, 'ingredients_approved'))->toBeFalse()
        ->and($readiness['line_issues'])->toBe([
            ['position' => 2, 'ingredient' => 'Glycérine', 'message' => $message],
        ]);
})->with([
    'not submitted' => ['draft', 'Ingrédient à soumettre'],
    'submitted' => ['submitted', 'Ingrédient soumis, en attente de revue'],
    'under review' => ['under_review', 'Ingrédient en revue'],
    'information requested' => ['information', 'Informations demandées'],
    'refused' => ['refused', 'Ingrédient refusé'],
]);

it('flags an approved ingredient changed since its approval', function () {
    $glycerine = ($this->ingredient)('Glycérine');
    ($this->line)(($this->ingredient)('Eau'), 70, 1);
    ($this->line)($glycerine, 30, 2);
    $glycerine->update(['grade' => 'Nouveau grade']);

    expect(($this->assess)()['line_issues'])->toBe([
        ['position' => 2, 'ingredient' => 'Glycérine', 'message' => "Modifié depuis l'approbation : à soumettre de nouveau"],
    ]);
});

it('flags an expired approval', function () {
    $glycerine = LabIngredient::factory()
        ->for($this->adherent->company)
        ->for(IngredientRef::factory()->state(['display_name' => 'Glycérine']), 'ingredientRef')
        ->create();
    Document::factory()->for($glycerine, 'documentable')->create(['type' => DocumentType::Certificate]);
    $review = app(IngredientReviewSubmissionService::class)->submit($glycerine, $this->adherent);
    $review->update(['status' => 'decidee', 'decision' => 'approuve', 'decided_at' => now(), 'valid_until' => today()->subDay()]);

    ($this->line)(($this->ingredient)('Eau'), 70, 1);
    ($this->line)($glycerine->refresh(), 30, 2);

    expect(($this->assess)()['line_issues'])->toBe([
        ['position' => 2, 'ingredient' => 'Glycérine', 'message' => 'Approbation expirée'],
    ]);
});

it('rejects a QSP line from older data', function () {
    ($this->line)(($this->ingredient)('Eau'), 70, 1, ['is_qsp' => true]);
    ($this->line)(($this->ingredient)('Glycérine'), 30, 2);

    $readiness = ($this->assess)();

    expect($readiness['is_ready'])->toBeFalse()
        ->and($readiness['line_issues'])->toBe([
            ['position' => 1, 'ingredient' => 'Eau', 'message' => 'QSP non accepté : indiquez le pourcentage exact'],
        ]);
});

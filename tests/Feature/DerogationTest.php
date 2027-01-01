<?php

use App\Enums\DerogationScope;
use App\Enums\DerogationStatus;
use App\Enums\DocumentType;
use App\Models\Derogation;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\Product;
use App\Models\User;
use App\Services\DerogationCoverageService;
use App\Services\DerogationService;
use App\Services\FormulaReadinessService;
use App\Services\FormulaVersionCreationService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->evaluator = User::factory()->evaluateur()->create();
    $this->derogations = app(DerogationService::class);
    $this->coverage = app(DerogationCoverageService::class);
    $this->formula = Formula::factory()->for($this->adherent->company)->create();
    $this->ingredient = LabIngredient::factory()->for($this->adherent->company)->create();

    $this->lineUsing = function (LabIngredient $ingredient, ?FormulaVersion $version = null, int $position = 1): FormulaLine {
        $version ??= FormulaVersion::factory()->for($this->formula)->create([
            'version_number' => (int) $this->formula->versions()->max('version_number') + 1,
        ]);

        return FormulaLine::factory()->for($version, 'version')->create([
            'ingredient_ref_id' => $ingredient->ingredient_ref_id,
            'lab_ingredient_id' => $ingredient->getKey(),
            'percentage' => 100,
            'position' => $position,
        ])->refresh();
    };

    $this->grant = fn (array $changes = [], ?User $actor = null): Derogation => $this->derogations->grant(
        $this->ingredient,
        $actor ?? $this->evaluator,
        [
            'scope' => DerogationScope::AllUses->value,
            'reason' => 'Matière indisponible en qualité certifiée.',
            'effective_from' => today()->toDateString(),
            'expires_at' => today()->addMonth()->toDateString(),
            ...$changes,
        ],
    );
});

it('covers only the selected scope', function () {
    $line = ($this->lineUsing)($this->ingredient);
    $siblingLine = ($this->lineUsing)($this->ingredient, $line->version, 2);
    $otherVersionLine = ($this->lineUsing)($this->ingredient);

    ($this->grant)(['scope' => DerogationScope::Line->value, 'formula_line_id' => $line->getKey()]);

    expect($this->coverage->coversLine($line))->toBeTrue()
        ->and($this->coverage->coversLine($siblingLine))->toBeFalse()
        ->and($this->coverage->coversLine($otherVersionLine))->toBeFalse();

    ($this->grant)(['scope' => DerogationScope::Version->value, 'formula_version_id' => $line->formula_version_id]);

    expect($this->coverage->coversLine($siblingLine))->toBeTrue()
        ->and($this->coverage->coversLine($otherVersionLine))->toBeFalse();

    ($this->grant)();

    expect($this->coverage->coversLine($otherVersionLine))->toBeTrue();
});

it('never covers another ingredient or another company', function () {
    $otherIngredientLine = ($this->lineUsing)(LabIngredient::factory()->for($this->adherent->company)->create());
    $foreignIngredient = LabIngredient::factory()->create();
    $foreignLine = FormulaLine::factory()
        ->for(FormulaVersion::factory()->for(Formula::factory()->for($foreignIngredient->company)), 'version')
        ->create(['ingredient_ref_id' => $foreignIngredient->ingredient_ref_id, 'lab_ingredient_id' => $foreignIngredient->getKey()]);

    ($this->grant)();

    expect($this->coverage->coversLine($otherIngredientLine))->toBeFalse()
        ->and($this->coverage->coversLine($foreignLine))->toBeFalse();
});

it('counts a product derogation only for that product', function () {
    $line = ($this->lineUsing)($this->ingredient);
    $product = Product::factory()->for($this->adherent->company)->create(['current_formula_version_id' => $line->formula_version_id]);
    $otherProduct = Product::factory()->for($this->adherent->company)->create(['current_formula_version_id' => $line->formula_version_id]);

    ($this->grant)(['scope' => DerogationScope::Product->value, 'product_id' => $product->getKey()]);

    expect($this->coverage->coversLine($line))->toBeFalse()
        ->and($this->coverage->coversLine($line, $product))->toBeTrue()
        ->and($this->coverage->coversLine($line, $otherProduct))->toBeFalse();
});

it('derives its status from dates and stops covering when it ends', function () {
    $line = ($this->lineUsing)($this->ingredient);
    $derogation = ($this->grant)([
        'effective_from' => today()->addDays(2)->toDateString(),
        'expires_at' => today()->addDays(5)->toDateString(),
    ]);

    expect($derogation->status())->toBe(DerogationStatus::Upcoming)
        ->and($this->coverage->coversLine($line))->toBeFalse();

    foreach ([[2, DerogationStatus::Active, true], [5, DerogationStatus::Active, true], [6, DerogationStatus::Expired, false]] as [$days, $status, $covers]) {
        $this->travelTo(today()->addDays($days)->addHours(12), function () use ($derogation, $line, $status, $covers) {
            expect($derogation->status())->toBe($status)
                ->and($this->coverage->coversLine($line))->toBe($covers);
        });
    }
});

it('keeps a permanent derogation active until it is lifted', function () {
    $line = ($this->lineUsing)($this->ingredient);
    $derogation = ($this->grant)(['is_permanent' => true, 'expires_at' => null]);

    $this->travel(5)->years();
    expect($this->coverage->coversLine($line))->toBeTrue();

    $lifted = $this->derogations->lift($derogation, $this->evaluator, 'Ingrédient remplacé.');

    expect($lifted->status())->toBe(DerogationStatus::Lifted)
        ->and($lifted->lifted_by)->toBe($this->evaluator->getKey())
        ->and($this->coverage->coversLine($line))->toBeFalse()
        ->and(fn () => $this->derogations->lift($lifted, $this->evaluator, 'Encore.'))->toThrow(ValidationException::class);
});

it('stops covering when the ingredient behind it changes', function () {
    $line = ($this->lineUsing)($this->ingredient);
    ($this->grant)();

    Document::factory()->for($this->ingredient, 'documentable')->create(['type' => DocumentType::Certificate]);
    expect($this->coverage->coversLine($line->refresh()))->toBeTrue();

    $this->ingredient->update(['grade' => 'Autre qualité']);
    expect($this->coverage->coversLine($line->refresh()))->toBeFalse();
});

it('makes a line ready without touching the refused review', function () {
    Document::factory()->for($this->ingredient, 'documentable')->create(['type' => DocumentType::Certificate]);
    $review = app(IngredientReviewDecisionService::class)->refuse(
        app(IngredientReviewSubmissionService::class)->submit($this->ingredient, $this->adherent),
        $this->evaluator,
        'Non conforme.',
    );
    $line = ($this->lineUsing)($this->ingredient->refresh());
    $assess = fn (): array => app(FormulaReadinessService::class)->assess(FormulaVersion::query()->findOrFail($line->formula_version_id));
    $before = $review->refresh()->getRawOriginal();

    expect($assess()['is_ready'])->toBeFalse();

    ($this->grant)(['scope' => DerogationScope::Line->value, 'formula_line_id' => $line->getKey()]);

    expect($assess()['is_ready'])->toBeTrue()
        ->and($assess()['line_issues'])->toBe([])
        ->and($review->refresh()->getRawOriginal())->toBe($before);
});

it('does not carry a line derogation into a new version', function () {
    $line = ($this->lineUsing)($this->ingredient);
    ($this->grant)(['scope' => DerogationScope::Line->value, 'formula_line_id' => $line->getKey()]);

    $copy = app(FormulaVersionCreationService::class)->createDraft($this->formula, $this->adherent, copyFrom: $line->version);

    expect($this->coverage->coversLine($copy->lines()->sole()))->toBeFalse();
});

it('rejects an inconsistent derogation', function (array $changes) {
    expect(fn () => ($this->grant)($changes))->toThrow(ValidationException::class);
    expect(Derogation::query()->count())->toBe(0);
})->with([
    'no target for the scope' => [['scope' => 'ligne']],
    'no reason' => [['reason' => ' ']],
    'no expiry' => [['expires_at' => null]],
    'permanent with an expiry' => [['is_permanent' => true]],
    'expiry before the start' => [['expires_at' => '2000-01-01']],
]);

it('rejects a target that does not use the ingredient or belongs to another company', function () {
    $unrelatedLine = ($this->lineUsing)(LabIngredient::factory()->for($this->adherent->company)->create());
    $foreignProduct = Product::factory()->create();

    expect(fn () => ($this->grant)(['scope' => 'ligne', 'formula_line_id' => $unrelatedLine->getKey()]))->toThrow(ValidationException::class)
        ->and(fn () => ($this->grant)(['scope' => 'version', 'formula_version_id' => $unrelatedLine->formula_version_id]))->toThrow(ValidationException::class)
        ->and(fn () => ($this->grant)(['scope' => 'produit', 'product_id' => $foreignProduct->getKey()]))->toThrow(ValidationException::class);
});

it('only lets active admins and evaluators grant and lift', function (string $role) {
    $derogation = ($this->grant)();
    $actor = $role === 'adherent' ? $this->adherent : User::factory()->{$role}()->create();

    expect(fn () => ($this->grant)([], $actor))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->derogations->lift($derogation, $actor, 'Motif.'))->toThrow(AuthorizationException::class);
})->with(['gestionnaire', 'adherent']);

it('protects a granted derogation and the records it points to', function () {
    $line = ($this->lineUsing)($this->ingredient);
    $product = Product::factory()->for($this->adherent->company)->create();
    $derogation = ($this->grant)(['scope' => 'ligne', 'formula_line_id' => $line->getKey()]);
    ($this->grant)(['scope' => 'version', 'formula_version_id' => $line->formula_version_id]);
    ($this->grant)(['scope' => 'produit', 'product_id' => $product->getKey()]);

    expect(fn () => $derogation->update(['reason' => 'Réécrit']))->toThrow(ValidationException::class)
        ->and(fn () => $derogation->refresh()->delete())->toThrow(ValidationException::class)
        ->and(fn () => $line->delete())->toThrow(ValidationException::class)
        ->and(fn () => $line->version->delete())->toThrow(ValidationException::class)
        ->and(fn () => $product->delete())->toThrow(ValidationException::class)
        ->and(fn () => $this->ingredient->delete())->toThrow(ValidationException::class)
        ->and($this->adherent->can('delete', $product))->toBeFalse()
        ->and($this->adherent->can('delete', $line->version))->toBeFalse()
        ->and($this->adherent->can('delete', $this->ingredient))->toBeFalse();
});

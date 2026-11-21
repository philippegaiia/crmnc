<?php

use App\Enums\DocumentType;
use App\Enums\FormulaVersionStatus;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\User;
use App\Services\FormulaVersionSubmissionService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->submissions = app(FormulaVersionSubmissionService::class);

    $this->approvedIngredient = function (): LabIngredient {
        $ingredient = LabIngredient::factory()->for($this->adherent->company)->create();
        Document::factory()->for($ingredient, 'documentable')->create(['type' => DocumentType::Certificate]);
        $review = app(IngredientReviewSubmissionService::class)->submit($ingredient, $this->adherent);
        app(IngredientReviewDecisionService::class)->approve($review, User::factory()->evaluateur()->create(), null);

        return $ingredient->refresh();
    };

    $this->readyVersion = function (?float $secondPercentage = 30): FormulaVersion {
        $version = FormulaVersion::factory()->for(Formula::factory()->for($this->adherent->company))->create();

        foreach ([[70, 1], [$secondPercentage, 2]] as [$percentage, $position]) {
            $ingredient = ($this->approvedIngredient)();
            FormulaLine::factory()->for($version, 'version')->create([
                'ingredient_ref_id' => $ingredient->ingredient_ref_id,
                'lab_ingredient_id' => $ingredient->getKey(),
                'percentage' => $percentage,
                'position' => $position,
            ]);
        }

        return $version->refresh();
    };
});

it('submits a ready version and freezes it', function () {
    $version = ($this->readyVersion)();

    $submitted = $this->submissions->submit($version, $this->adherent);

    expect($submitted->submitted_at)->not->toBeNull()
        ->and($submitted->workflow_status)->toBe(FormulaVersionStatus::Soumis);
});

it('rejects a version that is not ready, with its blocking messages', function () {
    $version = ($this->readyVersion)(20);

    expect(fn () => $this->submissions->submit($version, $this->adherent))
        ->toThrow(ValidationException::class, 'Total à 100 %');

    expect($version->refresh()->submitted_at)->toBeNull()
        ->and($version->workflow_status)->toBe(FormulaVersionStatus::Brouillon);
});

it('rejects a second submission, including a stale one', function () {
    $version = ($this->readyVersion)();
    $staleCopy = FormulaVersion::query()->findOrFail($version->getKey());

    $this->submissions->submit($version, $this->adherent);

    expect(fn () => $this->submissions->submit($staleCopy, $this->adherent))
        ->toThrow(ValidationException::class, 'Cette version a déjà été soumise.');
});

it('lets the company adherent, admins and gestionnaires submit', function (string $actorKind) {
    $version = ($this->readyVersion)();
    $actor = match ($actorKind) {
        'adherent' => $this->adherent,
        'admin' => User::factory()->admin()->create(),
        'gestionnaire' => User::factory()->gestionnaire()->create(),
    };

    expect($this->submissions->submit($version, $actor)->submitted_at)->not->toBeNull();
})->with(['adherent', 'admin', 'gestionnaire']);

it('denies evaluators, other companies and inactive users', function (string $actorKind) {
    $version = ($this->readyVersion)();
    $actor = match ($actorKind) {
        'evaluateur' => User::factory()->evaluateur()->create(),
        'other company adherent' => User::factory()->adherent()->create(),
        'inactive adherent' => User::factory()->adherent($this->adherent->company)->create(['is_active' => false]),
    };

    expect(fn () => $this->submissions->submit($version, $actor))->toThrow(AuthorizationException::class)
        ->and($version->refresh()->submitted_at)->toBeNull();
})->with(['evaluateur', 'other company adherent', 'inactive adherent']);

it('blocks every technical change once submitted', function () {
    $version = $this->submissions->submit(($this->readyVersion)(), $this->adherent);
    $line = $version->lines()->firstOrFail();
    $draft = FormulaVersion::factory()->for($version->formula)->create(['version_number' => 2]);
    $draftLine = FormulaLine::factory()->for($draft, 'version')->create();

    expect(fn () => $line->update(['percentage' => 50]))->toThrow(ValidationException::class)
        ->and(fn () => $line->delete())->toThrow(ValidationException::class)
        ->and(fn () => FormulaLine::factory()->for($version, 'version')->create())->toThrow(ValidationException::class)
        ->and(fn () => $line->refresh()->update(['formula_version_id' => $draft->getKey()]))->toThrow(ValidationException::class)
        ->and(fn () => $draftLine->update(['formula_version_id' => $version->getKey()]))->toThrow(ValidationException::class)
        ->and(fn () => $version->update(['version_note' => 'Réécrite']))->toThrow(ValidationException::class)
        ->and(fn () => $version->refresh()->update(['formula_id' => Formula::factory()->for($this->adherent->company)->create()->getKey()]))->toThrow(ValidationException::class)
        ->and(fn () => $version->refresh()->delete())->toThrow(ValidationException::class);

    expect($version->refresh()->lines()->count())->toBe(2)
        ->and((float) $line->refresh()->percentage)->toBe(70.0);
});

it('still allows workflow status changes on a submitted version', function () {
    $version = $this->submissions->submit(($this->readyVersion)(), $this->adherent);

    $version->update(['workflow_status' => FormulaVersionStatus::EnEtude]);

    expect($version->refresh()->workflow_status)->toBe(FormulaVersionStatus::EnEtude);
});

it('denies editing and deleting a submitted version through the policy', function () {
    $version = ($this->readyVersion)();

    expect($this->adherent->can('update', $version))->toBeTrue()
        ->and($this->adherent->can('submit', $version))->toBeTrue();

    $this->submissions->submit($version, $this->adherent);
    $version->refresh();

    expect($this->adherent->can('update', $version))->toBeFalse()
        ->and($this->adherent->can('delete', $version))->toBeFalse()
        ->and($this->adherent->can('submit', $version))->toBeFalse()
        ->and($this->adherent->can('createVersion', $version))->toBeTrue()
        ->and(User::factory()->evaluateur()->create()->can('createVersion', $version))->toBeFalse();
});

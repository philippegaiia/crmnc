<?php

use App\Enums\DocumentType;
use App\Enums\EvaluationCheckResult;
use App\Enums\EvaluationDecision;
use App\Enums\EvaluationStatus;
use App\Enums\FormulaVersionStatus;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\FormulaEvaluations\Pages\ViewFormulaEvaluation;
use App\Filament\Resources\FormulaVersions\Pages\EditFormulaVersion;
use App\Filament\Resources\IngredientReviews\Pages\ViewIngredientReview;
use App\Models\Company;
use App\Models\Derogation;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaEvaluation;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\User;
use App\Services\DerogationCoverageService;
use App\Services\DerogationService;
use App\Services\FormulaEvaluationService;
use App\Services\FormulaReadinessService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->evaluator = User::factory()->evaluateur()->create();
    $this->ingredient = LabIngredient::factory()->for($this->adherent->company)->create(['grade' => 'A']);
    $this->version = FormulaVersion::factory()->for(Formula::factory()->for($this->adherent->company))->create();
    $this->line = fn (?float $percentage, int $position = 1): FormulaLine => FormulaLine::factory()->for($this->version, 'version')->create([
        'ingredient_ref_id' => $this->ingredient->ingredient_ref_id,
        'lab_ingredient_id' => $this->ingredient->getKey(),
        'percentage' => $percentage,
        'position' => $position,
    ])->refresh();
    $this->grant = fn (array $target): Derogation => app(DerogationService::class)->grant($this->ingredient, $this->evaluator, [
        'scope' => 'ligne', 'reason' => 'Faible dose.', 'effective_from' => today()->toDateString(), 'is_permanent' => true, ...$target,
    ]);
    $this->covers = fn (FormulaLine $line): bool => app(DerogationCoverageService::class)->coversLine(FormulaLine::query()->findOrFail($line->getKey()));
    $this->refusedReview = function (): IngredientReview {
        Document::factory()->for($this->ingredient, 'documentable')->create(['type' => DocumentType::Certificate]);

        return app(IngredientReviewDecisionService::class)->refuse(
            app(IngredientReviewSubmissionService::class)->submit($this->ingredient, $this->adherent), $this->evaluator, 'Non.',
        );
    };
    $this->evaluation = function (): FormulaEvaluation {
        FormulaVersion::query()->whereKey($this->version->getKey())->update(['submitted_at' => now(), 'workflow_status' => 'soumis']);

        return app(FormulaEvaluationService::class)->markComplete(app(FormulaEvaluationService::class)->open($this->version), $this->evaluator);
    };
    $this->actAs = function (User $user, string $panel = 'admin'): void {
        $this->actingAs($user);
        Filament::setCurrentPanel($panel);
    };
});

it('stops covering a line whose percentage rises above what was agreed', function () {
    $line = ($this->line)(1);
    ($this->grant)(['formula_line_id' => $line->getKey()]);

    $line->update(['percentage' => 0.5]);
    expect(($this->covers)($line))->toBeTrue();

    $line->update(['percentage' => 95]);
    expect(($this->covers)($line))->toBeFalse();
});

it('limits a version derogation to the total agreed for the ingredient', function () {
    $line = ($this->line)(1);
    ($this->grant)(['scope' => 'version', 'formula_version_id' => $this->version->getKey()]);
    expect(($this->covers)($line))->toBeTrue();

    ($this->line)(2, 2);
    expect(($this->covers)($line))->toBeFalse();
});

it('needs a percentage before granting a line derogation', function () {
    $line = ($this->line)(null);

    expect(fn () => ($this->grant)(['formula_line_id' => $line->getKey()]))->toThrow(ValidationException::class);
});

it('refuses a derogation from a review that no longer describes the ingredient', function () {
    $review = ($this->refusedReview)();
    $this->ingredient->update(['grade' => 'B']);
    ($this->actAs)($this->evaluator);

    livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()])
        ->callAction('grantDerogation', data: [
            'scope' => 'tous_usages', 'reason' => 'Motif.', 'effective_from' => today()->toDateString(), 'expires_at' => today()->addMonth()->toDateString(),
        ])
        ->assertNotified("L'ingrédient a changé depuis cette soumission. Demandez à l'adhérent de le soumettre de nouveau.");

    expect(Derogation::query()->count())->toBe(0);
});

it('never lets a used ingredient move to another company', function (string $usage) {
    match ($usage) {
        'line' => ($this->line)(1),
        'review' => ($this->refusedReview)(),
        'derogation' => Derogation::factory()->for($this->ingredient)->create(),
    };

    expect(fn () => $this->ingredient->refresh()->update(['company_id' => Company::factory()->create()->getKey()]))->toThrow(ValidationException::class);
})->with(['line', 'review', 'derogation']);

it('keeps newer checklist answers when an older form is saved', function () {
    $evaluation = ($this->evaluation)();
    [$first, $second] = $evaluation->checks()->limit(2)->get()->all();
    ($this->actAs)($this->evaluator);
    $stale = livewire(ViewFormulaEvaluation::class, ['record' => $evaluation->getRouteKey()])->mountAction('answerChecks');

    $first->update(['result' => EvaluationCheckResult::NonCompliant, 'comment' => 'Grave']);
    $stale->fillForm(["check_{$second->getKey()}" => ['result' => 'conforme']])->callMountedAction();

    expect($first->refresh()->result)->toBe(EvaluationCheckResult::NonCompliant)
        ->and($first->comment)->toBe('Grave')
        ->and($second->refresh()->result)->toBe(EvaluationCheckResult::Compliant);
});

it('rejects a checklist answer changed by two people', function () {
    $evaluation = ($this->evaluation)();
    $check = $evaluation->checks()->firstOrFail();
    ($this->actAs)($this->evaluator);
    $stale = livewire(ViewFormulaEvaluation::class, ['record' => $evaluation->getRouteKey()])->mountAction('answerChecks');

    $check->update(['result' => EvaluationCheckResult::NonCompliant]);
    $stale->fillForm(["check_{$check->getKey()}" => ['result' => 'conforme']])->callMountedAction()->assertNotified();

    expect($check->refresh()->result)->toBe(EvaluationCheckResult::NonCompliant);
});

it('opens an evaluation for versions submitted before evaluations existed', function () {
    $expected = [
        'soumis' => EvaluationStatus::ToCheck,
        'incomplet' => EvaluationStatus::Incomplete,
        'en_etude' => EvaluationStatus::UnderStudy,
        'attente_info' => EvaluationStatus::Waiting,
        'accepte' => EvaluationStatus::Decided,
        'refuse' => EvaluationStatus::Decided,
        'remplace' => EvaluationStatus::Decided,
    ];
    $versions = collect($expected)->map(fn (EvaluationStatus $status, string $versionStatus): FormulaVersion => FormulaVersion::factory()
        ->create(['submitted_at' => now()->subMonth(), 'workflow_status' => $versionStatus]));

    $migration = require database_path('migrations/2027_01_01_100300_open_evaluations_for_submitted_versions.php');
    $migration->up();
    $migration->up();

    expect(FormulaEvaluation::query()->count())->toBe(7)
        ->and($this->version->evaluation()->exists())->toBeFalse();

    foreach ($versions as $versionStatus => $version) {
        $evaluation = $version->evaluation()->firstOrFail();
        expect($evaluation->workflow_status)->toBe($expected[$versionStatus])
            ->and($evaluation->decided_by)->toBeNull()
            ->and($evaluation->checks()->count())->toBe(count(config('evaluation.criteria')));
    }

    expect($versions['refuse']->evaluation->decision)->toBe(EvaluationDecision::Refused)
        ->and(app(FormulaEvaluationService::class)->markComplete($versions['soumis']->evaluation, $this->evaluator)->formulaVersion->workflow_status)->toBe(FormulaVersionStatus::EnEtude);

    ($this->actAs)($this->evaluator);
    livewire(ViewFormulaEvaluation::class, ['record' => $versions['accepte']->evaluation->getKey()])->assertOk();
});

it('accepts a decimal comma and explains invalid settings in French', function () {
    ($this->actAs)(User::factory()->admin()->create());

    livewire(ManageSettings::class)->fillForm(['total_tolerance' => '0,05'])->call('save')->assertHasNoFormErrors();
    expect(app(SettingsService::class)->totalTolerance())->toBe(0.05);

    livewire(ManageSettings::class)
        ->fillForm(['sla_days' => 999])
        ->call('save')
        ->assertHasFormErrors(['sla_days'])
        ->assertSee('ne peut pas dépasser 365')
        ->assertDontSee('validation.');
});

it('does not offer to delete a user who took decisions', function () {
    $admin = User::factory()->admin()->create();
    expect($admin->can('delete', $this->evaluator))->toBeTrue();

    Derogation::factory()->for($this->ingredient)->create(['granted_by' => $this->evaluator->getKey()]);
    expect($admin->can('delete', $this->evaluator))->toBeFalse();

    $reviewer = User::factory()->evaluateur()->create();
    IngredientReview::factory()->create(['reviewer_id' => $reviewer->getKey()]);
    expect($admin->can('delete', $reviewer))->toBeFalse();
});

it('saves nothing when removing one of several lines is refused', function () {
    $other = ($this->line)(2);
    $protected = ($this->line)(1, 2);
    ($this->grant)(['formula_line_id' => $protected->getKey()]);
    ($this->actAs)($this->adherent, 'portal');

    livewire(EditFormulaVersion::class, ['record' => $this->version->getRouteKey()])->set('data.lines', [])->call('save');

    expect($protected->fresh())->not->toBeNull()->and($other->fresh())->not->toBeNull();
});

it('checks readiness without extra queries per derogated line', function () {
    ($this->line)(1);
    Derogation::factory()->for($this->ingredient)->create();
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(FormulaReadinessService::class)->assess(FormulaVersion::query()->findOrFail($this->version->getKey()));

        return count(DB::getQueryLog());
    };
    $single = $count();

    foreach (range(2, 8) as $position) {
        $ingredient = LabIngredient::factory()->for($this->adherent->company)->create();
        Derogation::factory()->for($ingredient)->create();
        FormulaLine::factory()->for($this->version, 'version')->create([
            'ingredient_ref_id' => $ingredient->ingredient_ref_id, 'lab_ingredient_id' => $ingredient->getKey(), 'percentage' => 1, 'position' => $position,
        ]);
    }

    expect($count())->toBe($single);
});

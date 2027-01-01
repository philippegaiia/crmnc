<?php

use App\Enums\DocumentType;
use App\Enums\EvaluationCheckResult;
use App\Enums\EvaluationDecision;
use App\Enums\EvaluationStatus;
use App\Enums\FormulaVersionStatus;
use App\Models\Derogation;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaEvaluation;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\User;
use App\Services\DerogationService;
use App\Services\FormulaEvaluationDecisionService;
use App\Services\FormulaEvaluationService;
use App\Services\FormulaEvaluationSlaService;
use App\Services\FormulaVersionCreationService;
use App\Services\FormulaVersionSubmissionService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use App\Services\SettingsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo('2027-03-01 10:00:00');
    $this->adherent = User::factory()->adherent()->create();
    $this->evaluator = User::factory()->evaluateur()->create();
    $this->admin = User::factory()->admin()->create();
    $this->formula = Formula::factory()->for($this->adherent->company)->create();
    $this->evaluations = app(FormulaEvaluationService::class);
    $this->sla = app(FormulaEvaluationSlaService::class);
    $this->decisions = app(FormulaEvaluationDecisionService::class);

    $this->ingredient = LabIngredient::factory()->for($this->adherent->company)->create();
    Document::factory()->for($this->ingredient, 'documentable')->create(['type' => DocumentType::Certificate]);
    app(IngredientReviewDecisionService::class)->approve(
        app(IngredientReviewSubmissionService::class)->submit($this->ingredient, $this->adherent),
        $this->evaluator,
        null,
    );

    $this->submit = function (): FormulaEvaluation {
        $version = FormulaVersion::factory()->for($this->formula)->create([
            'version_number' => (int) $this->formula->versions()->max('version_number') + 1,
        ]);
        FormulaLine::factory()->for($version, 'version')->create([
            'ingredient_ref_id' => $this->ingredient->ingredient_ref_id,
            'lab_ingredient_id' => $this->ingredient->getKey(),
            'percentage' => 100,
        ]);

        return app(FormulaVersionSubmissionService::class)->submit($version->refresh(), $this->adherent)->evaluation;
    };

    $this->answerAll = fn (FormulaEvaluation $evaluation, EvaluationCheckResult $result = EvaluationCheckResult::Compliant): FormulaEvaluation => $this->evaluations->answerChecks(
        $evaluation,
        $this->evaluator,
        $evaluation->checks()->pluck('id')->mapWithKeys(fn (int $id): array => [$id => ['result' => $result->value, 'comment' => 'Vérifié.']])->all(),
    );

    $this->underStudy = fn (): FormulaEvaluation => $this->evaluations->markComplete(($this->submit)(), $this->evaluator);
});

it('opens an evaluation with the current checklist when a version is submitted', function () {
    $evaluation = ($this->submit)();

    expect($evaluation->workflow_status)->toBe(EvaluationStatus::ToCheck)
        ->and($evaluation->received_at->toDateTimeString())->toBe('2027-03-01 10:00:00')
        ->and($evaluation->due_at)->toBeNull()
        ->and($evaluation->grid_version)->toBe(1)
        ->and($evaluation->checks()->pluck('criterion')->all())->toBe(array_column(app(SettingsService::class)->criteria(), 'label'))
        ->and($evaluation->checks()->whereNotNull('result')->exists())->toBeFalse();
});

it('starts the deadline when the file is marked complete and keeps its own number of days', function () {
    $evaluation = ($this->submit)();
    $this->travel(3)->days();
    $evaluation = $this->evaluations->markComplete($evaluation, $this->evaluator);

    expect($evaluation->workflow_status)->toBe(EvaluationStatus::UnderStudy)
        ->and($evaluation->due_at->toDateTimeString())->toBe('2027-03-19 10:00:00')
        ->and($evaluation->formulaVersion->workflow_status)->toBe(FormulaVersionStatus::EnEtude);

    $settings = app(SettingsService::class);
    $settings->update(['sla_days' => 30, 'total_tolerance' => 0.01, 'criteria' => [['label' => 'Nouvelle grille', 'is_required' => true]]], $this->admin);

    $this->sla->pause($evaluation, $this->evaluator, 'Précisez le fournisseur.');
    $this->travel(1)->days();
    $resumed = $this->sla->resume($evaluation, $this->evaluator);

    expect($resumed->due_at->toDateTimeString())->toBe('2027-03-20 10:00:00')
        ->and($resumed->checks()->where('criterion', 'Nouvelle grille')->exists())->toBeFalse();

    $later = ($this->underStudy)();

    expect($later->sla_days)->toBe(30)
        ->and($later->grid_version)->toBe(2)
        ->and($later->checks()->pluck('criterion')->all())->toBe(['Nouvelle grille']);
});

it('preserves the remaining time across repeated pauses', function () {
    $evaluation = ($this->underStudy)();
    $this->travel(5)->days();
    $remaining = $this->sla->remainingSeconds($evaluation);

    foreach ([2, 4] as $pausedDays) {
        $evaluation = $this->sla->pause($evaluation, $this->evaluator, 'Information demandée.');
        expect($evaluation->workflow_status)->toBe(EvaluationStatus::Waiting)
            ->and($evaluation->formulaVersion->workflow_status)->toBe(FormulaVersionStatus::AttenteInfo);

        $this->travel($pausedDays)->days();
        expect($this->sla->remainingSeconds($evaluation))->toBe($remaining);

        $evaluation = $this->sla->resume($evaluation, $this->evaluator);
        expect($this->sla->remainingSeconds($evaluation))->toBe($remaining)
            ->and($evaluation->paused_at)->toBeNull();
    }

    expect($evaluation->total_paused_seconds)->toBe(6 * 86400)
        ->and($evaluation->due_at->toDateTimeString())->toBe('2027-03-22 10:00:00');
});

it('marks a file incomplete, then complete', function () {
    $evaluation = $this->evaluations->markIncomplete(($this->submit)(), $this->evaluator, 'Fiche technique manquante.');

    expect($evaluation->workflow_status)->toBe(EvaluationStatus::Incomplete)
        ->and($evaluation->status_comment)->toBe('Fiche technique manquante.')
        ->and($evaluation->formulaVersion->workflow_status)->toBe(FormulaVersionStatus::Incomplet);

    expect($this->evaluations->markComplete($evaluation, $this->evaluator)->status_comment)->toBeNull();
});

it('accepts a covered version whose required checks pass', function () {
    $evaluation = ($this->answerAll)(($this->underStudy)());
    $accepted = $this->decisions->accept($evaluation, $this->evaluator, 'Conforme.');

    expect($accepted->workflow_status)->toBe(EvaluationStatus::Decided)
        ->and($accepted->decision)->toBe(EvaluationDecision::Accepted)
        ->and($accepted->decided_by)->toBe($this->evaluator->getKey())
        ->and($accepted->formulaVersion->workflow_status)->toBe(FormulaVersionStatus::Accepte);
});

it('blocks acceptance while a required check is unanswered or fails', function (?EvaluationCheckResult $result) {
    $evaluation = ($this->answerAll)(($this->underStudy)());
    $check = $evaluation->checks()->where('is_required', true)->firstOrFail();
    $check->update(['result' => $result]);

    expect(fn () => $this->decisions->accept($evaluation, $this->evaluator))->toThrow(ValidationException::class)
        ->and($evaluation->refresh()->decision)->toBeNull();
})->with([null, EvaluationCheckResult::NonCompliant, EvaluationCheckResult::MissingInformation]);

it('accepts when only an optional check is unanswered', function () {
    $evaluation = ($this->answerAll)(($this->underStudy)());
    $evaluation->checks()->where('is_required', false)->firstOrFail()->update(['result' => null]);

    expect($this->decisions->accept($evaluation, $this->evaluator)->decision)->toBe(EvaluationDecision::Accepted);
});

it('blocks acceptance when an ingredient lost its approval, unless a derogation covers it', function () {
    $evaluation = ($this->answerAll)(($this->underStudy)());
    $this->ingredient->update(['grade' => 'Autre qualité']);

    expect(fn () => $this->decisions->accept($evaluation, $this->evaluator))->toThrow(ValidationException::class);

    app(DerogationService::class)->grant($this->ingredient->refresh(), $this->evaluator, [
        'scope' => 'version',
        'formula_version_id' => $evaluation->formula_version_id,
        'reason' => 'Changement de qualité accepté.',
        'effective_from' => today()->toDateString(),
        'is_permanent' => true,
    ]);

    expect($this->decisions->accept($evaluation, $this->evaluator)->decision)->toBe(EvaluationDecision::Accepted)
        ->and(Derogation::query()->count())->toBe(1);
});

it('refuses with a mandatory summary, whatever the checks say', function () {
    $evaluation = ($this->underStudy)();

    expect(fn () => $this->decisions->refuse($evaluation, $this->evaluator, '  '))->toThrow(ValidationException::class);

    $refused = $this->decisions->refuse($evaluation, $this->evaluator, 'Allégation non justifiée.');

    expect($refused->decision)->toBe(EvaluationDecision::Refused)
        ->and($refused->summary)->toBe('Allégation non justifiée.')
        ->and($refused->formulaVersion->workflow_status)->toBe(FormulaVersionStatus::Refuse);
});

it('replaces the previously accepted version and never accepts an older one afterwards', function () {
    $first = ($this->answerAll)(($this->underStudy)());
    $second = ($this->answerAll)(($this->underStudy)());
    $third = ($this->answerAll)(($this->underStudy)());

    $this->decisions->accept($first, $this->evaluator);
    $this->decisions->accept($third, $this->evaluator);

    expect($first->formulaVersion->refresh()->workflow_status)->toBe(FormulaVersionStatus::Remplace)
        ->and(fn () => $this->decisions->accept($second, $this->evaluator))->toThrow(ValidationException::class);
});

it('rejects actions from the wrong status and after a decision', function () {
    $evaluation = ($this->submit)();

    expect(fn () => $this->decisions->accept($evaluation, $this->evaluator))->toThrow(ValidationException::class)
        ->and(fn () => $this->sla->pause($evaluation, $this->evaluator, 'Info.'))->toThrow(ValidationException::class)
        ->and(fn () => $this->sla->resume($evaluation, $this->evaluator))->toThrow(ValidationException::class)
        ->and(fn () => ($this->answerAll)($evaluation))->toThrow(ValidationException::class);

    $decided = $this->decisions->refuse($this->evaluations->markComplete($evaluation, $this->evaluator), $this->evaluator, 'Refus.');

    expect(fn () => $this->decisions->accept($decided, $this->evaluator))->toThrow(ValidationException::class)
        ->and(fn () => ($this->answerAll)($decided))->toThrow(ValidationException::class)
        ->and(fn () => $decided->update(['summary' => 'Réécrit']))->toThrow(ValidationException::class)
        ->and(fn () => $decided->checks()->firstOrFail()->update(['comment' => 'Réécrit']))->toThrow(ValidationException::class)
        ->and(fn () => $decided->checks()->firstOrFail()->delete())->toThrow(ValidationException::class)
        ->and(fn () => $decided->delete())->toThrow(ValidationException::class);
});

it('only answers checks of its own evaluation', function () {
    $evaluation = ($this->underStudy)();
    $foreignCheck = ($this->underStudy)()->checks()->firstOrFail();

    expect(fn () => $this->evaluations->answerChecks($evaluation, $this->evaluator, [
        $foreignCheck->getKey() => ['result' => 'conforme', 'comment' => null],
    ]))->toThrow(ValidationException::class)
        ->and($foreignCheck->refresh()->result)->toBeNull();
});

it('only lets active admins and evaluators evaluate', function (string $role) {
    $evaluation = ($this->submit)();
    $actor = $role === 'adherent' ? $this->adherent : User::factory()->{$role}()->create();

    expect(fn () => $this->evaluations->markComplete($evaluation, $actor))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->evaluations->markIncomplete($evaluation, $actor, 'Motif.'))->toThrow(AuthorizationException::class);

    $evaluation = $this->evaluations->markComplete($evaluation, $this->evaluator);

    expect(fn () => $this->decisions->accept($evaluation, $actor))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->decisions->refuse($evaluation, $actor, 'Motif.'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->sla->pause($evaluation, $actor, 'Motif.'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->evaluations->answerChecks($evaluation, $actor, []))->toThrow(AuthorizationException::class);
})->with(['gestionnaire', 'adherent']);

it('only follows the allowed status transitions on a submitted version', function () {
    $version = ($this->submit)()->formulaVersion;

    expect(fn () => $version->update(['workflow_status' => FormulaVersionStatus::Accepte]))->toThrow(ValidationException::class)
        ->and(fn () => $version->refresh()->update(['workflow_status' => FormulaVersionStatus::Brouillon]))->toThrow(ValidationException::class);
});

it('opens a separate evaluation for a corrected version', function () {
    $evaluation = $this->decisions->refuse(($this->underStudy)(), $this->evaluator, 'À corriger.');
    $copy = app(FormulaVersionCreationService::class)->createDraft($this->formula, $this->adherent, copyFrom: $evaluation->formulaVersion);
    $corrected = app(FormulaVersionSubmissionService::class)->submit($copy, $this->adherent)->evaluation;

    expect($corrected->getKey())->not->toBe($evaluation->getKey())
        ->and($corrected->workflow_status)->toBe(EvaluationStatus::ToCheck)
        ->and($evaluation->refresh()->decision)->toBe(EvaluationDecision::Refused);
});

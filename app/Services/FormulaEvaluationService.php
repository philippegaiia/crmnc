<?php

namespace App\Services;

use App\Enums\EvaluationCheckResult;
use App\Enums\EvaluationStatus;
use App\Enums\FormulaVersionStatus;
use App\Models\EvaluationCheck;
use App\Models\FormulaEvaluation;
use App\Models\FormulaVersion;
use App\Models\User;
use App\Services\Concerns\TransitionsFormulaEvaluations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Opens evaluations, checks whether the file is complete and records the checklist answers.
 */
class FormulaEvaluationService
{
    use TransitionsFormulaEvaluations;

    public function __construct(
        private readonly SettingsService $settings,
    ) {}

    /**
     * Open the evaluation of a version being submitted, with its own copy of the current checklist.
     */
    public function open(FormulaVersion $version): FormulaEvaluation
    {
        return DB::transaction(function () use ($version): FormulaEvaluation {
            $evaluation = FormulaEvaluation::query()->create([
                'formula_version_id' => $version->getKey(),
                'grid_version' => $this->settings->gridVersion(),
                'received_at' => now(),
            ]);

            foreach ($this->settings->criteria() as $index => $criterion) {
                $evaluation->checks()->create([
                    'criterion' => $criterion['label'],
                    'is_required' => $criterion['is_required'],
                    'position' => $index + 1,
                ]);
            }

            return $evaluation;
        });
    }

    public function markIncomplete(FormulaEvaluation $evaluation, User $actor, string $comment): FormulaEvaluation
    {
        return $this->transition(
            $evaluation,
            $actor,
            [EvaluationStatus::ToCheck],
            EvaluationStatus::Incomplete,
            FormulaVersionStatus::Incomplet,
            fn (): array => ['status_comment' => $this->requiredText($comment, 'comment', 'Indiquez ce qui manque')],
        );
    }

    /**
     * Start the deadline, using the number of days configured now.
     */
    public function markComplete(FormulaEvaluation $evaluation, User $actor): FormulaEvaluation
    {
        return $this->transition(
            $evaluation,
            $actor,
            [EvaluationStatus::ToCheck, EvaluationStatus::Incomplete],
            EvaluationStatus::UnderStudy,
            FormulaVersionStatus::EnEtude,
            function (): array {
                $slaDays = $this->settings->slaDays();

                return [
                    'complete_at' => now(),
                    'sla_days' => $slaDays,
                    'due_at' => ParisCalendar::addDays(now(), $slaDays),
                    'status_comment' => null,
                ];
            },
        );
    }

    /**
     * Give `seen` (EvaluationCheck::answerHash() when the form opened) to protect answers saved by someone else since.
     *
     * @param  array<int, array{result?: mixed, comment?: string|null, seen?: string|null}>  $answers  Keyed by check ID.
     */
    public function answerChecks(FormulaEvaluation $evaluation, User $actor, array $answers): FormulaEvaluation
    {
        Gate::forUser($actor)->authorize('evaluate', $evaluation);

        return DB::transaction(function () use ($evaluation, $actor, $answers): FormulaEvaluation {
            $freshEvaluation = FormulaEvaluation::query()->whereKey($evaluation->getKey())->firstOrFail();

            if ($freshEvaluation->workflow_status !== EvaluationStatus::UnderStudy) {
                throw ValidationException::withMessages([
                    'evaluation' => 'La grille se remplit uniquement pendant l\'étude du dossier.',
                ]);
            }

            $checks = $freshEvaluation->checks()->get()->keyBy('id');

            foreach ($answers as $checkId => $answer) {
                $check = $checks->get($checkId);
                $result = $answer['result'] ?? null;
                $result = $result instanceof EvaluationCheckResult ? $result : EvaluationCheckResult::tryFrom((string) $result);

                if ($check === null || ($result === null && filled($answer['result'] ?? null))) {
                    throw ValidationException::withMessages(['evaluation' => 'Réponse invalide pour cette grille.']);
                }

                $comment = trim((string) ($answer['comment'] ?? '')) ?: null;

                $seen = $answer['seen'] ?? null;
                $newHash = EvaluationCheck::hashAnswer($result, $comment);

                if ($newHash === $check->answerHash() || $newHash === $seen) {
                    continue;
                }

                if ($seen !== null && $seen !== $check->answerHash()) {
                    throw ValidationException::withMessages([
                        'evaluation' => "Quelqu'un vient de modifier le critère « {$check->criterion} ». Rouvrez la grille pour voir sa réponse.",
                    ]);
                }

                $check->update([
                    'result' => $result,
                    'comment' => $comment,
                    'evaluator_id' => $actor->getKey(),
                    'checked_at' => now(),
                ]);
            }

            return $freshEvaluation->refresh();
        });
    }
}

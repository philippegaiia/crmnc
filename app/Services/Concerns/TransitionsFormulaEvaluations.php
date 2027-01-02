<?php

namespace App\Services\Concerns;

use App\Enums\EvaluationStatus;
use App\Enums\FormulaVersionStatus;
use App\Models\FormulaEvaluation;
use App\Models\FormulaVersion;
use App\Models\User;
use App\Services\FollowUpNotifier;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Moves an evaluation and its formula version together.
 *
 * The update is conditional on the current status, so two people acting at once cannot both succeed.
 */
trait TransitionsFormulaEvaluations
{
    /**
     * @param  list<EvaluationStatus>  $from
     * @param  Closure(FormulaEvaluation): array<string, mixed>  $changes  Runs inside the transaction; may reject the action.
     */
    private function transition(
        FormulaEvaluation $evaluation,
        User $actor,
        array $from,
        EvaluationStatus $to,
        FormulaVersionStatus $versionStatus,
        Closure $changes,
    ): FormulaEvaluation {
        Gate::forUser($actor)->authorize('evaluate', $evaluation);

        return DB::transaction(function () use ($evaluation, $actor, $from, $to, $versionStatus, $changes): FormulaEvaluation {
            $freshEvaluation = FormulaEvaluation::query()
                ->with('formulaVersion')
                ->whereKey($evaluation->getKey())
                ->firstOrFail();
            $currentStatus = $freshEvaluation->workflow_status;
            $currentVersionStatus = $freshEvaluation->formulaVersion->workflow_status;

            if (! in_array($currentStatus, $from, true) || ! $currentVersionStatus->canTransitionTo($versionStatus)) {
                throw ValidationException::withMessages([
                    'evaluation' => "Cette action n'est pas possible au statut « {$currentStatus->getLabel()} ».",
                ]);
            }

            $updatedRows = FormulaEvaluation::query()
                ->whereKey($freshEvaluation->getKey())
                ->where('workflow_status', $currentStatus)
                ->update([
                    ...$changes($freshEvaluation),
                    'workflow_status' => $to,
                    'evaluator_id' => $actor->getKey(),
                    'updated_at' => now(),
                ]);

            $updatedVersions = FormulaVersion::query()
                ->whereKey($freshEvaluation->formula_version_id)
                ->where('workflow_status', $currentVersionStatus)
                ->update(['workflow_status' => $versionStatus, 'updated_at' => now()]);

            if ($updatedRows === 0 || $updatedVersions === 0) {
                throw ValidationException::withMessages([
                    'evaluation' => 'Cette évaluation vient d\'être modifiée par une autre personne.',
                ]);
            }

            app(FollowUpNotifier::class)->formulaMoved($freshEvaluation->formulaVersion, $versionStatus, $actor);

            return $freshEvaluation->refresh();
        });
    }

    private function requiredText(string $text, string $field, string $message): string
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > 5000) {
            throw ValidationException::withMessages([$field => $message.' (5000 caractères maximum).']);
        }

        return $text;
    }
}

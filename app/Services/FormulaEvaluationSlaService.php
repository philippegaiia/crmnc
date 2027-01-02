<?php

namespace App\Services;

use App\Enums\EvaluationStatus;
use App\Enums\FormulaVersionStatus;
use App\Models\FormulaEvaluation;
use App\Models\User;
use App\Services\Concerns\TransitionsFormulaEvaluations;

/**
 * Pauses the evaluation deadline while the member is asked for information (BUILD_SPEC §6 rule 11).
 */
class FormulaEvaluationSlaService
{
    use TransitionsFormulaEvaluations;

    public function pause(FormulaEvaluation $evaluation, User $actor, string $comment): FormulaEvaluation
    {
        return $this->transition(
            $evaluation,
            $actor,
            [EvaluationStatus::UnderStudy],
            EvaluationStatus::Waiting,
            FormulaVersionStatus::AttenteInfo,
            fn (): array => [
                'paused_at' => now(),
                'status_comment' => $this->requiredText($comment, 'comment', "Indiquez l'information attendue"),
            ],
        );
    }

    public function resume(FormulaEvaluation $evaluation, User $actor): FormulaEvaluation
    {
        return $this->transition(
            $evaluation,
            $actor,
            [EvaluationStatus::Waiting],
            EvaluationStatus::UnderStudy,
            FormulaVersionStatus::EnEtude,
            function (FormulaEvaluation $fresh): array {
                $totalPausedSeconds = $fresh->total_paused_seconds + (int) $fresh->paused_at?->diffInSeconds(now());

                return [
                    'paused_at' => null,
                    'total_paused_seconds' => $totalPausedSeconds,
                    'due_at' => $fresh->complete_at === null
                        ? null
                        : ParisCalendar::addDays($fresh->complete_at, (int) $fresh->sla_days)->addSeconds($totalPausedSeconds),
                    'status_comment' => null,
                ];
            },
        );
    }

    /**
     * Seconds left before the deadline, negative when overdue, or null when no deadline is running.
     */
    public function remainingSeconds(FormulaEvaluation $evaluation): ?int
    {
        if ($evaluation->due_at === null || $evaluation->workflow_status === EvaluationStatus::Decided) {
            return null;
        }

        return (int) ($evaluation->paused_at ?? now())->diffInSeconds($evaluation->due_at, absolute: false);
    }

    /**
     * Total suspended time, including the pause under way.
     */
    public function suspendedSeconds(FormulaEvaluation $evaluation): int
    {
        return $evaluation->total_paused_seconds + (int) ($evaluation->paused_at?->diffInSeconds(now()) ?? 0);
    }
}

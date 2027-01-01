<?php

namespace App\Services;

use App\Enums\EvaluationDecision;
use App\Enums\EvaluationStatus;
use App\Enums\FormulaVersionStatus;
use App\Models\EvaluationCheck;
use App\Models\FormulaEvaluation;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\User;
use App\Services\Concerns\TransitionsFormulaEvaluations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Final decision on a formula version (BUILD_SPEC §6 rule 6).
 */
class FormulaEvaluationDecisionService
{
    use TransitionsFormulaEvaluations;

    public function __construct(
        private readonly FormulaReadinessService $readiness,
    ) {}

    public function accept(FormulaEvaluation $evaluation, User $actor, ?string $summary = null): FormulaEvaluation
    {
        return DB::transaction(function () use ($evaluation, $actor, $summary): FormulaEvaluation {
            $accepted = $this->transition(
                $evaluation,
                $actor,
                [EvaluationStatus::UnderStudy],
                EvaluationStatus::Decided,
                FormulaVersionStatus::Accepte,
                function (FormulaEvaluation $fresh) use ($actor, $summary): array {
                    $blockers = $this->acceptanceBlockers($fresh);

                    if ($blockers !== []) {
                        throw ValidationException::withMessages(['evaluation' => $blockers]);
                    }

                    return $this->decisionFields(EvaluationDecision::Accepted, $actor, filled($summary)
                        ? $this->requiredText($summary, 'summary', 'La synthèse est trop longue')
                        : null);
                },
            );

            FormulaVersion::query()
                ->where('formula_id', $accepted->formulaVersion->formula_id)
                ->whereKeyNot($accepted->formula_version_id)
                ->where('workflow_status', FormulaVersionStatus::Accepte)
                ->update(['workflow_status' => FormulaVersionStatus::Remplace, 'updated_at' => now()]);

            return $accepted;
        });
    }

    public function refuse(FormulaEvaluation $evaluation, User $actor, string $summary): FormulaEvaluation
    {
        return $this->transition(
            $evaluation,
            $actor,
            [EvaluationStatus::UnderStudy],
            EvaluationStatus::Decided,
            FormulaVersionStatus::Refuse,
            fn (): array => $this->decisionFields(
                EvaluationDecision::Refused,
                $actor,
                $this->requiredText($summary, 'summary', 'Un motif de refus est obligatoire'),
            ),
        );
    }

    /**
     * Everything that prevents acceptance right now, in plain words.
     *
     * @return list<string>
     */
    public function acceptanceBlockers(FormulaEvaluation $evaluation): array
    {
        $version = FormulaVersion::query()
            ->with(['lines.ingredient', 'lines.labIngredient.latestReview', 'lines.labIngredient.documents', 'lines.labIngredient.derogations'])
            ->whereKey($evaluation->formula_version_id)
            ->firstOrFail();
        $newerVersionAccepted = FormulaVersion::query()
            ->where('formula_id', $version->formula_id)
            ->where('version_number', '>', $version->version_number)
            ->where('workflow_status', FormulaVersionStatus::Accepte)
            ->exists();

        return [
            ...$version->lines
                ->reject(fn (FormulaLine $line): bool => $this->readiness->isIngredientCovered($line))
                ->map(fn (FormulaLine $line): string => 'Ligne '.($line->position ?? '-')." — {$line->ingredient?->display_name} : ".($this->readiness->lineIssue($line)['message'] ?? 'Ingrédient non couvert'))
                ->all(),
            ...$evaluation->checks()->get()
                ->filter(fn (EvaluationCheck $check): bool => $check->is_required && $check->result?->allowsAcceptance() !== true)
                ->map(fn (EvaluationCheck $check): string => "Critère « {$check->criterion} » : ".($check->result?->getLabel() ?? 'sans réponse'))
                ->all(),
            ...($newerVersionAccepted ? ['Une version plus récente de cette formule est déjà acceptée.'] : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decisionFields(EvaluationDecision $decision, User $actor, ?string $summary): array
    {
        return [
            'decision' => $decision,
            'decided_at' => now(),
            'decided_by' => $actor->getKey(),
            'summary' => $summary,
        ];
    }
}

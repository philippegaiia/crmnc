<?php

namespace Database\Seeders;

use App\Enums\EvaluationCheckResult;
use App\Enums\EvaluationDecision;
use App\Enums\EvaluationStatus;
use App\Enums\FormulaVersionStatus;
use App\Enums\UserRole;
use App\Models\Formula;
use App\Models\FormulaEvaluation;
use App\Models\FormulaVersion;
use App\Models\User;
use App\Services\FormulaEvaluationService;
use App\Services\SettingsService;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;

/**
 * Applies the seeded workflow states after the lines exist, and opens the matching evaluations.
 *
 * The query-builder updates deliberately bypass the readiness gate, the freeze guards and the evaluation workflow:
 * these are historical demo records. Slice 7 rebuilds the demo narrative through the services.
 */
class FormulaVersionSubmissionSeeder extends Seeder
{
    public function run(FormulaEvaluationService $evaluations, SettingsService $settings): void
    {
        foreach (FormulaVersionSeeder::workflowStates() as $state) {
            $version = FormulaVersion::query()
                ->where('formula_id', Formula::query()->where('internal_code', $state['formula'])->valueOrFail('id'))
                ->where('version_number', $state['number'])
                ->firstOrFail();

            FormulaVersion::query()->whereKey($version->getKey())->whereNull('submitted_at')->update([
                'workflow_status' => $state['status']->value,
                'submitted_at' => $state['submitted'],
                'updated_at' => now(),
            ]);

            $version->refresh();

            if (! $version->evaluation()->exists() && $version->submitted_at !== null) {
                $this->seedEvaluation($evaluations->open($version), $version->workflow_status, $version->submitted_at, $settings->slaDays());
            }
        }
    }

    private function seedEvaluation(FormulaEvaluation $evaluation, FormulaVersionStatus $status, CarbonInterface $receivedAt, int $slaDays): void
    {
        $evaluatorId = User::query()->where('role', UserRole::Evaluateur)->valueOrFail('id');
        $completeAt = $receivedAt->addDay();
        $studyFields = [
            'evaluator_id' => $evaluatorId,
            'complete_at' => $completeAt,
            'sla_days' => $slaDays,
            'due_at' => $completeAt->addDays($slaDays),
        ];

        $changes = match ($status) {
            FormulaVersionStatus::Incomplet => [
                'workflow_status' => EvaluationStatus::Incomplete,
                'evaluator_id' => $evaluatorId,
                'status_comment' => 'Documentation des tensioactifs à compléter.',
            ],
            FormulaVersionStatus::EnEtude => [...$studyFields, 'workflow_status' => EvaluationStatus::UnderStudy],
            FormulaVersionStatus::Accepte => [
                ...$studyFields,
                'workflow_status' => EvaluationStatus::Decided,
                'decision' => EvaluationDecision::Accepted,
                'decided_at' => $completeAt->addDays(5),
                'decided_by' => $evaluatorId,
                'summary' => 'Formule conforme.',
            ],
            default => [],
        };

        if ($status === FormulaVersionStatus::Accepte) {
            $evaluation->checks()->update([
                'result' => EvaluationCheckResult::Compliant,
                'evaluator_id' => $evaluatorId,
                'checked_at' => $completeAt->addDays(5),
            ]);
        }

        FormulaEvaluation::query()->whereKey($evaluation->getKey())->update([...$changes, 'received_at' => $receivedAt]);
    }
}

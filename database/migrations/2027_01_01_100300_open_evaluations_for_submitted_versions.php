<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives versions submitted before evaluations existed an evaluation at the matching stage.
 *
 * Nobody is recorded as having decided the older decisions, because the application never knew who did.
 */
return new class extends Migration
{
    public function up(): void
    {
        $versions = DB::table('formula_versions')
            ->whereNotNull('submitted_at')
            ->whereNotIn('id', DB::table('formula_evaluations')->select('formula_version_id'))
            ->orderBy('id')
            ->get(['id', 'workflow_status', 'submitted_at']);

        foreach ($versions as $version) {
            $studyFields = [
                'complete_at' => now(),
                'sla_days' => (int) config('evaluation.sla_days'),
                'due_at' => now()->addDays((int) config('evaluation.sla_days')),
            ];

            $evaluationId = DB::table('formula_evaluations')->insertGetId([
                'formula_version_id' => $version->id,
                'grid_version' => 1,
                'received_at' => $version->submitted_at,
                'created_at' => now(),
                'updated_at' => now(),
                ...match ($version->workflow_status) {
                    'incomplet' => ['workflow_status' => 'incomplet'],
                    'en_etude' => ['workflow_status' => 'en_etude', ...$studyFields],
                    'attente_info' => ['workflow_status' => 'en_attente', ...$studyFields, 'paused_at' => now()],
                    'accepte', 'remplace' => ['workflow_status' => 'decide', 'decision' => 'acceptee', 'summary' => 'Décision antérieure au suivi des évaluations.'],
                    'refuse' => ['workflow_status' => 'decide', 'decision' => 'refusee', 'summary' => 'Décision antérieure au suivi des évaluations.'],
                    default => ['workflow_status' => 'a_controler'],
                },
            ]);

            foreach (config('evaluation.criteria') as $index => $criterion) {
                DB::table('evaluation_checks')->insert([
                    'formula_evaluation_id' => $evaluationId,
                    'criterion' => $criterion['label'],
                    'is_required' => $criterion['is_required'],
                    'position' => $index + 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // The evaluations disappear with their tables when the previous migration is rolled back.
    }
};

<?php

namespace Database\Seeders;

use App\Models\Formula;
use App\Models\FormulaVersion;
use Illuminate\Database\Seeder;

/**
 * Applies the seeded workflow states after the lines exist.
 *
 * The query-builder update deliberately bypasses the readiness gate and the freeze guards: these are historical demo
 * records, some referencing ingredients that are not approved. Slice 7 rebuilds the demo narrative through the services.
 */
class FormulaVersionSubmissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach (FormulaVersionSeeder::workflowStates() as $state) {
            FormulaVersion::query()
                ->where('formula_id', Formula::query()->where('internal_code', $state['formula'])->valueOrFail('id'))
                ->where('version_number', $state['number'])
                ->whereNull('submitted_at')
                ->update([
                    'workflow_status' => $state['status']->value,
                    'submitted_at' => $state['submitted'],
                    'updated_at' => now(),
                ]);
        }
    }
}

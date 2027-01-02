<?php

namespace Database\Factories;

use App\Enums\EvaluationStatus;
use App\Models\FormulaEvaluation;
use App\Models\FormulaVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FormulaEvaluation>
 */
class FormulaEvaluationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'formula_version_id' => FormulaVersion::factory(),
            'grid_version' => 1,
            'workflow_status' => EvaluationStatus::ToCheck,
            'received_at' => now(),
        ];
    }
}

<?php

namespace Database\Seeders;

use App\Enums\FormulaVersionStatus;
use App\Models\Formula;
use App\Models\FormulaVersion;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;

class FormulaVersionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $versions = [
            ['formula' => 'HYDRA-001', 'number' => 1, 'note' => 'Première soumission : justificatif du conservateur à compléter.', 'creator' => 'adherent@mediterranee.test'],
            ['formula' => 'HYDRA-001', 'number' => 2, 'note' => 'Formule révisée avec ajout de niacinamide et ajustement du pH.', 'creator' => 'adherent@mediterranee.test'],
            ['formula' => 'DOUCHE-002', 'number' => 1, 'note' => 'Pourcentages des conservateurs et documentation tensioactive à confirmer.', 'creator' => 'adherent@mediterranee.test'],
            ['formula' => 'HUILE-001', 'number' => 1, 'note' => 'Formule générique acceptée sous réserve des documents fournisseurs.', 'creator' => 'adherent@maison-botanique.test'],
            ['formula' => 'SHAMP-002', 'number' => 1, 'note' => 'Brouillon de travail non soumis.', 'creator' => 'adherent@maison-botanique.test'],
        ];

        foreach ($versions as $version) {
            FormulaVersion::query()->firstOrCreate(
                [
                    'formula_id' => Formula::query()->where('internal_code', $version['formula'])->valueOrFail('id'),
                    'version_number' => $version['number'],
                ],
                [
                    'version_note' => $version['note'],
                    'created_by' => User::query()->where('email', $version['creator'])->valueOrFail('id'),
                ],
            );
        }
    }

    /**
     * Seeded workflow states, applied by FormulaVersionSubmissionSeeder once the lines exist.
     *
     * @return list<array{formula: string, number: int, status: FormulaVersionStatus, submitted: CarbonInterface|null}>
     */
    public static function workflowStates(): array
    {
        return [
            ['formula' => 'HYDRA-001', 'number' => 1, 'status' => FormulaVersionStatus::Soumis, 'submitted' => now()->subDays(24)],
            ['formula' => 'HYDRA-001', 'number' => 2, 'status' => FormulaVersionStatus::EnEtude, 'submitted' => now()->subDays(7)],
            ['formula' => 'DOUCHE-002', 'number' => 1, 'status' => FormulaVersionStatus::Incomplet, 'submitted' => now()->subDays(12)],
            ['formula' => 'HUILE-001', 'number' => 1, 'status' => FormulaVersionStatus::Accepte, 'submitted' => now()->subDays(35)],
        ];
    }
}

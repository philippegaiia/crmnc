<?php

namespace App\Services;

use App\Enums\FormulaVersionStatus;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\Product;
use Illuminate\Support\Collection;

class ProductReadinessService
{
    public function __construct(
        private readonly FormulaReadinessService $formulaReadiness,
    ) {}

    /**
     * @return array{
     *     stage: string,
     *     stage_label: string,
     *     is_ready: bool,
     *     is_eligible: bool,
     *     blocking_count: int,
     *     checks: list<array{key: string, label: string, passed: bool, detail: string}>
     * }
     */
    public function assess(Product $product): array
    {
        $product->loadMissing([
            'category',
            'currentFormulaVersion.formula',
            'currentFormulaVersion.lines.labIngredient.latestReview',
            'currentFormulaVersion.lines.labIngredient.documents',
            'currentFormulaVersion.lines.labIngredient.derogations',
        ]);

        $version = $product->current_formula_version_id === null
            ? null
            : $product->currentFormulaVersion;
        $lines = $version === null ? collect() : $version->lines;
        $missingAssignments = $lines->whereNull('lab_ingredient_id')->count();
        $assignedLines = $lines->whereNotNull('lab_ingredient_id');
        $invalidApprovalCount = $assignedLines
            ->reject(fn (FormulaLine $line): bool => $this->formulaReadiness->isIngredientCovered($line))
            ->count();

        $formulaChecks = $version === null
            ? collect()
            : collect($this->formulaReadiness->assess($version)['checks'])->keyBy('key');
        $formulaCheckPassed = fn (string $key): bool => (bool) ($formulaChecks[$key]['passed'] ?? false);

        $checks = [
            $this->check(
                key: 'product_details',
                label: 'Informations du produit',
                passed: filled($product->name) && filled($product->brand),
                detail: 'Nom, marque et catégorie renseignés.',
            ),
            $this->check(
                key: 'formula_selected',
                label: 'Version de formule',
                passed: $version !== null,
                detail: $version === null
                    ? 'Sélectionnez une version de formule.'
                    : "Version {$version->version_number} sélectionnée.",
            ),
            $this->check(
                key: 'formula_total',
                label: 'Composition à 100 %',
                passed: $formulaCheckPassed('lines_present') && $formulaCheckPassed('percentages_complete') && $formulaCheckPassed('total_100'),
                detail: $this->formulaTotalDetail($lines, $formulaChecks),
            ),
            $this->check(
                key: 'ingredient_assignments',
                label: 'Ingrédients laboratoire affectés',
                passed: $formulaCheckPassed('ingredients_assigned'),
                detail: $this->assignmentDetail($lines, $missingAssignments),
            ),
            $this->check(
                key: 'ingredient_approvals',
                label: 'Ingrédients laboratoire approuvés',
                passed: $formulaCheckPassed('ingredients_approved'),
                detail: $this->approvalDetail($assignedLines, $invalidApprovalCount),
            ),
            $this->check(
                key: 'flat_label',
                label: "Maquette à plat de l'étiquette",
                passed: false,
                detail: "Le dépôt de l'étiquette sera ajouté dans la prochaine étape.",
            ),
        ];

        $blockingCount = collect($checks)->where('passed', false)->count();
        $isReady = $blockingCount === 0;

        [$stage, $stageLabel] = match (true) {
            $version?->isSubmitted() === true => $this->submittedStage($version),
            $isReady => ['ready', 'Prêt à soumettre'],
            default => ['draft', 'Brouillon'],
        };

        return [
            'stage' => $stage,
            'stage_label' => $stageLabel,
            'is_ready' => $isReady,
            'is_eligible' => $this->isEligible($product),
            'blocking_count' => $blockingCount,
            'checks' => $checks,
        ];
    }

    /**
     * Whether the product can be attested: its current version is accepted and every ingredient is still covered,
     * counting derogations limited to this product (BUILD_SPEC §5).
     */
    public function isEligible(Product $product): bool
    {
        $version = $product->current_formula_version_id === null ? null : $product->currentFormulaVersion;

        return $version !== null
            && $version->workflow_status === FormulaVersionStatus::Accepte
            && $version->lines->every(fn (FormulaLine $line): bool => $this->formulaReadiness->isIngredientCovered($line, $product));
    }

    /** @return array{string, string} */
    private function submittedStage(FormulaVersion $version): array
    {
        return match ($version->workflow_status) {
            FormulaVersionStatus::Incomplet => ['completeness', 'Dossier incomplet'],
            FormulaVersionStatus::EnEtude => ['review', 'Formule en étude'],
            FormulaVersionStatus::AttenteInfo => ['review', "En attente d'information"],
            FormulaVersionStatus::Accepte => ['decision', 'Formule acceptée'],
            FormulaVersionStatus::Refuse => ['decision', 'Formule refusée'],
            FormulaVersionStatus::Remplace => ['decision', 'Version remplacée'],
            FormulaVersionStatus::Soumis, FormulaVersionStatus::Brouillon => ['submitted', 'Formule soumise'],
        };
    }

    /** @return array{key: string, label: string, passed: bool, detail: string} */
    private function check(string $key, string $label, bool $passed, string $detail): array
    {
        return compact('key', 'label', 'passed', 'detail');
    }

    /**
     * @param  Collection<int, FormulaLine>  $lines
     * @param  Collection<string, array{key: string, label: string, passed: bool, detail: string}>  $formulaChecks
     */
    private function formulaTotalDetail(Collection $lines, Collection $formulaChecks): string
    {
        if ($lines->isEmpty()) {
            return 'La formule ne contient aucune ligne.';
        }

        if (! ($formulaChecks['percentages_complete']['passed'] ?? false)) {
            return $formulaChecks['percentages_complete']['detail'];
        }

        return $formulaChecks['total_100']['detail'] ?? '';
    }

    /** @param Collection<int, FormulaLine> $lines */
    private function assignmentDetail(Collection $lines, int $missingAssignments): string
    {
        if ($lines->isEmpty()) {
            return "Ajoutez d'abord les lignes de formule.";
        }

        if ($missingAssignments === 0) {
            return 'Toutes les lignes ont un ingrédient laboratoire affecté.';
        }

        return $missingAssignments === 1
            ? '1 ligne de formule sans ingrédient laboratoire affecté.'
            : "{$missingAssignments} lignes de formule sans ingrédient laboratoire affecté.";
    }

    /** @param Collection<int, FormulaLine> $assignedLines */
    private function approvalDetail(Collection $assignedLines, int $invalidApprovalCount): string
    {
        if ($assignedLines->isEmpty()) {
            return "Aucun ingrédient laboratoire n'est encore affecté.";
        }

        if ($invalidApprovalCount === 0) {
            return 'Tous les ingrédients affectés disposent d’une approbation valide ou d’une dérogation.';
        }

        return $invalidApprovalCount === 1
            ? "1 ingrédient affecté n'a ni approbation valide ni dérogation."
            : "{$invalidApprovalCount} ingrédients affectés n'ont ni approbation valide ni dérogation.";
    }
}

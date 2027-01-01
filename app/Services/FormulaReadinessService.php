<?php

namespace App\Services;

use App\Enums\LabIngredientStatus;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * Decides whether a formula version can be submitted (BUILD_SPEC §5, §6 rule 3).
 *
 * Every line carries an explicit percentage and the total must equal 100 % within the configured tolerance, inclusive; QSP is not used
 * (product-owner decision 2026-11-21). Percentages are compared in integer ten-thousandths to avoid float rounding.
 */
class FormulaReadinessService
{
    private const int SCALE = 10_000;

    private const int TARGET = 100 * self::SCALE;

    public function __construct(
        private readonly LabIngredientStatusService $statusService,
        private readonly SettingsService $settings,
        private readonly DerogationCoverageService $derogations,
    ) {}

    /**
     * @return array{
     *     is_ready: bool,
     *     total: float,
     *     checks: list<array{key: string, label: string, passed: bool, detail: string}>,
     *     line_issues: list<array{position: int|null, ingredient: string, message: string}>
     * }
     */
    public function assess(FormulaVersion $version): array
    {
        $version->loadMissing([
            'lines.ingredient',
            'lines.labIngredient.latestReview',
            'lines.labIngredient.documents',
            'lines.labIngredient.derogations',
        ]);

        /** @var Collection<int, FormulaLine> $lines */
        $lines = $version->lines->sortBy([['position', 'asc'], ['id', 'asc']])->values();
        $tolerance = (int) round($this->settings->totalTolerance() * self::SCALE);
        $totalUnits = $lines->sum(fn (FormulaLine $line): int => $this->units($line));
        $missingPercentages = $lines->filter(fn (FormulaLine $line): bool => $this->units($line) <= 0)->count();
        $unassigned = $lines->whereNull('lab_ingredient_id')->count();
        $assigned = $lines->whereNotNull('lab_ingredient_id');
        $unapproved = $assigned->reject(fn (FormulaLine $line): bool => $this->isIngredientCovered($line))->count();
        $hasQspLine = $lines->contains(fn (FormulaLine $line): bool => $line->is_qsp);

        $checks = [
            $this->check(
                'lines_present',
                'Lignes de composition',
                $lines->isNotEmpty() && ! $hasQspLine,
                match (true) {
                    $lines->isEmpty() => 'La formule ne contient aucune ligne.',
                    $hasQspLine => 'Une ligne QSP doit être remplacée par son pourcentage exact.',
                    default => $lines->count().' ligne(s) de composition.',
                },
            ),
            $this->check(
                'percentages_complete',
                'Pourcentages renseignés',
                $lines->isNotEmpty() && $missingPercentages === 0,
                $missingPercentages === 0 ? 'Chaque ligne porte son pourcentage.' : "{$missingPercentages} ligne(s) sans pourcentage.",
            ),
            $this->check(
                'total_100',
                'Total à 100 %',
                $lines->isNotEmpty() && abs($totalUnits - self::TARGET) <= $tolerance,
                $this->totalDetail($lines, $totalUnits, $tolerance),
            ),
            $this->check(
                'ingredients_assigned',
                'Ingrédients du laboratoire affectés',
                $lines->isNotEmpty() && $unassigned === 0,
                $unassigned === 0 ? 'Chaque ligne a un ingrédient du laboratoire.' : "{$unassigned} ligne(s) sans ingrédient du laboratoire.",
            ),
            $this->check(
                'ingredients_approved',
                'Ingrédients approuvés ou couverts par une dérogation',
                $assigned->isNotEmpty() && $unapproved === 0,
                $assigned->isEmpty()
                    ? "Aucun ingrédient du laboratoire n'est encore affecté."
                    : ($unapproved === 0 ? 'Tous les ingrédients affectés sont approuvés ou couverts par une dérogation.' : "{$unapproved} ingrédient(s) sans approbation valide ni dérogation active."),
            ),
        ];

        return [
            'is_ready' => collect($checks)->every(fn (array $check): bool => $check['passed']),
            'total' => $totalUnits / (float) self::SCALE,
            'checks' => $checks,
            'line_issues' => array_values($lines
                ->map(fn (FormulaLine $line): ?array => $this->lineIssue($line))
                ->filter()
                ->all()),
        ];
    }

    /**
     * Whether a line's ingredient may be used: approved, or covered by an active derogation.
     *
     * Give the product to also count derogations limited to that product.
     */
    public function isIngredientCovered(FormulaLine $line, ?Product $product = null): bool
    {
        return $line->labIngredient !== null
            && ($this->statusService->hasValidApproval($line->labIngredient) || $this->derogations->coversLine($line, $product));
    }

    /**
     * The first blocking problem of a line, or null when the line is ready.
     *
     * @return array{position: int|null, ingredient: string, message: string}|null
     */
    public function lineIssue(FormulaLine $line): ?array
    {
        $message = match (true) {
            $line->is_qsp => 'QSP non accepté : indiquez le pourcentage exact',
            $this->units($line) <= 0 => 'Pourcentage manquant',
            $line->labIngredient === null => 'Ingrédient du laboratoire à sélectionner',
            default => $this->ingredientStatusMessage($line),
        };

        if ($message === null) {
            return null;
        }

        return [
            'position' => $line->position,
            'ingredient' => (string) $line->ingredient?->display_name,
            'message' => $message,
        ];
    }

    private function ingredientStatusMessage(FormulaLine $line): ?string
    {
        $ingredient = $line->labIngredient;

        if ($ingredient === null) {
            return 'Ingrédient du laboratoire à sélectionner';
        }

        if ($this->isIngredientCovered($line)) {
            return null;
        }

        if ($this->statusService->hasChangedSinceApproval($ingredient)) {
            return "Modifié depuis l'approbation : à soumettre de nouveau";
        }

        return match ($this->statusService->status($ingredient)) {
            LabIngredientStatus::Approved => null,
            LabIngredientStatus::NotSubmitted => 'Ingrédient à soumettre',
            LabIngredientStatus::Submitted => 'Ingrédient soumis, en attente de revue',
            LabIngredientStatus::UnderReview => 'Ingrédient en revue',
            LabIngredientStatus::InformationRequested => 'Informations demandées',
            LabIngredientStatus::Refused => 'Ingrédient refusé',
            LabIngredientStatus::Expired => 'Approbation expirée',
        };
    }

    private function units(FormulaLine $line): int
    {
        return $line->percentage === null ? 0 : (int) round((float) $line->percentage * self::SCALE);
    }

    /** @param Collection<int, FormulaLine> $lines */
    private function totalDetail(Collection $lines, int $totalUnits, int $tolerance): string
    {
        if ($lines->isEmpty()) {
            return 'La formule ne contient aucune ligne.';
        }

        $detail = 'Total actuel : '.$this->percent($totalUnits).'.';
        $gap = self::TARGET - $totalUnits;

        if (abs($gap) <= $tolerance) {
            return $detail;
        }

        return $detail.($gap > 0
            ? ' Il manque '.$this->percent($gap).'.'
            : ' Excédent de '.$this->percent(-$gap).'.');
    }

    private function percent(int $units): string
    {
        return Number::format($units / self::SCALE, precision: 0, maxPrecision: 4, locale: 'fr').' %';
    }

    /** @return array{key: string, label: string, passed: bool, detail: string} */
    private function check(string $key, string $label, bool $passed, string $detail): array
    {
        return compact('key', 'label', 'passed', 'detail');
    }
}

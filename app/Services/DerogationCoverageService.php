<?php

namespace App\Services;

use App\Enums\DerogationScope;
use App\Enums\DerogationStatus;
use App\Models\Derogation;
use App\Models\FormulaLine;
use App\Models\Product;
use Illuminate\Database\Eloquent\Collection;

/**
 * Whether an active derogation covers one exact formula-line usage (BUILD_SPEC §6 rule 7).
 */
class DerogationCoverageService
{
    public function coversLine(FormulaLine $line, ?Product $product = null): bool
    {
        return $this->coveringDerogation($line, $product) !== null;
    }

    /**
     * Callers checking many lines should eager load labIngredient.derogations; otherwise they are read fresh.
     *
     * Product-scoped derogations only count when that product is given: a formula version can serve several products.
     */
    public function coveringDerogation(FormulaLine $line, ?Product $product = null): ?Derogation
    {
        return $this->coveringDerogations($line, $product)->first();
    }

    /**
     * The covering derogation that lasts longest: a permanent one, otherwise the latest expiry.
     */
    public function longestCoveringDerogation(FormulaLine $line, ?Product $product = null): ?Derogation
    {
        return $this->coveringDerogations($line, $product)
            ->sortByDesc(fn (Derogation $derogation): string => $derogation->is_permanent ? '9999-12-31' : (string) $derogation->expires_at?->toDateString())
            ->first();
    }

    /**
     * @return Collection<int, Derogation>
     */
    private function coveringDerogations(FormulaLine $line, ?Product $product): Collection
    {
        $ingredient = $line->labIngredient;

        if ($ingredient === null) {
            return new Collection;
        }

        $derogations = $ingredient->relationLoaded('derogations')
            ? $ingredient->derogations
            : $ingredient->derogations()->get();

        return $derogations->filter(fn (Derogation $derogation): bool => $derogation->status() === DerogationStatus::Active
                && $derogation->matchesIngredient($ingredient)
                && match ($derogation->scope) {
                    DerogationScope::AllUses => true,
                    DerogationScope::Version => $derogation->formula_version_id === $line->formula_version_id
                        && $this->isWithinLimit($derogation, self::ingredientPercentage($line->formula_version_id, $ingredient->getKey())),
                    DerogationScope::Line => $derogation->formula_line_id === $line->getKey()
                        && $this->isWithinLimit($derogation, (float) $line->percentage),
                    DerogationScope::Product => $product !== null && $derogation->product_id === $product->getKey(),
                });
    }

    /**
     * Total share of one laboratory ingredient in a version.
     */
    public static function ingredientPercentage(int $versionId, int $ingredientId): float
    {
        return (float) FormulaLine::query()
            ->where('formula_version_id', $versionId)
            ->where('lab_ingredient_id', $ingredientId)
            ->sum('percentage');
    }

    /**
     * Line and version derogations cover the amount the committee saw, or less.
     */
    private function isWithinLimit(Derogation $derogation, float $percentage): bool
    {
        return $derogation->max_percentage !== null
            && round($percentage, 4) <= round((float) $derogation->max_percentage, 4);
    }
}

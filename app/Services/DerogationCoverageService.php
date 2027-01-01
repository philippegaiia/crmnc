<?php

namespace App\Services;

use App\Enums\DerogationScope;
use App\Enums\DerogationStatus;
use App\Models\Derogation;
use App\Models\FormulaLine;
use App\Models\Product;

/**
 * Whether an active derogation covers one exact formula-line usage (BUILD_SPEC §6 rule 7).
 */
class DerogationCoverageService
{
    public function __construct(
        private readonly IngredientReviewSubmissionService $submissionService,
    ) {}

    public function coversLine(FormulaLine $line, ?Product $product = null): bool
    {
        return $this->coveringDerogation($line, $product) !== null;
    }

    /**
     * Product-scoped derogations only count when that product is given: a formula version can serve several products.
     */
    public function coveringDerogation(FormulaLine $line, ?Product $product = null): ?Derogation
    {
        $ingredient = $line->labIngredient;

        if ($ingredient === null) {
            return null;
        }

        $currentFingerprint = $this->submissionService->fingerprintFor($ingredient, []);

        return Derogation::query()
            ->where('lab_ingredient_id', $ingredient->getKey())
            ->whereNull('lifted_at')
            ->orderBy('id')
            ->get()
            ->first(fn (Derogation $derogation): bool => $derogation->status() === DerogationStatus::Active
                && $derogation->ingredient_fingerprint === $currentFingerprint
                && match ($derogation->scope) {
                    DerogationScope::AllUses => true,
                    DerogationScope::Version => $derogation->formula_version_id === $line->formula_version_id,
                    DerogationScope::Line => $derogation->formula_line_id === $line->getKey(),
                    DerogationScope::Product => $product !== null && $derogation->product_id === $product->getKey(),
                });
    }
}

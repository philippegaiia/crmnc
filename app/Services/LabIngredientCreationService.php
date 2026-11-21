<?php

namespace App\Services;

use App\Models\LabIngredient;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Inline creation from the formula builder: the ingredient, its documents and its review submission land together
 * or not at all (BUILD_SPEC §8 "Formula builder").
 */
class LabIngredientCreationService
{
    public function __construct(
        private readonly IngredientReviewSubmissionService $submissionService,
    ) {}

    /**
     * @param  array<string, mixed>  $ingredientData
     * @param  list<array<string, mixed>>  $documents
     */
    public function createAndSubmit(array $ingredientData, array $documents, User $submitter): LabIngredient
    {
        return DB::transaction(function () use ($ingredientData, $documents, $submitter): LabIngredient {
            $ingredient = LabIngredient::query()->create($ingredientData);

            foreach ($documents as $document) {
                $ingredient->documents()->create([
                    ...$document,
                    'original_name' => filled($document['original_name'] ?? null)
                        ? $document['original_name']
                        : basename((string) $document['file_path']),
                ]);
            }

            $this->submissionService->submit($ingredient, $submitter);

            return $ingredient;
        });
    }
}

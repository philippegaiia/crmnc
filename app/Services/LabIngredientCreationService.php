<?php

namespace App\Services;

use App\Models\Document;
use App\Models\LabIngredient;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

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
        try {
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
        } catch (Throwable $exception) {
            $this->deleteStoredFiles($documents);

            throw $exception;
        }
    }

    /**
     * Uploaded files are already on the private disk before the transaction runs, so a rollback must remove them.
     *
     * @param  list<array<string, mixed>>  $documents
     */
    private function deleteStoredFiles(array $documents): void
    {
        $paths = array_values(array_filter(
            array_map(fn (array $document): string => (string) ($document['file_path'] ?? ''), $documents),
            fn (string $path): bool => $path !== '' && ! Document::query()->where('file_path', $path)->exists(),
        ));

        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }
    }
}

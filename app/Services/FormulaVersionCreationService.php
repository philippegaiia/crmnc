<?php

namespace App\Services;

use App\Enums\FormulaVersionStatus;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FormulaVersionCreationService
{
    /**
     * Allocate the next version number and create a draft, optionally copying the lines of another version of the
     * same formula (a correction after submission starts from the submitted composition).
     */
    public function createDraft(Formula $formula, User $creator, ?string $versionNote = null, ?FormulaVersion $copyFrom = null): FormulaVersion
    {
        if ($copyFrom !== null && $copyFrom->formula_id !== $formula->getKey()) {
            throw ValidationException::withMessages([
                'formula' => 'La version à copier doit appartenir à la même formule.',
            ]);
        }

        return DB::transaction(function () use ($formula, $creator, $versionNote, $copyFrom): FormulaVersion {
            $lockedFormula = Formula::query()
                ->whereKey($formula->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $nextVersionNumber = ((int) $lockedFormula->versions()->max('version_number')) + 1;

            $draft = $lockedFormula->versions()->create([
                'version_number' => $nextVersionNumber,
                'workflow_status' => FormulaVersionStatus::Brouillon,
                'created_by' => $creator->getKey(),
                'version_note' => $versionNote,
            ]);

            if ($copyFrom !== null) {
                foreach ($copyFrom->lines()->with('labIngredient')->get() as $line) {
                    $draft->lines()->create([
                        'ingredient_ref_id' => $line->ingredient_ref_id,
                        'lab_ingredient_id' => $this->stillCompatibleLabIngredientId($line, $lockedFormula),
                        'percentage' => $line->percentage,
                        'position' => $line->position,
                        'technical_comment' => $line->technical_comment,
                        'is_qsp' => false,
                    ]);
                }
            }

            return $draft;
        });
    }

    /**
     * Start a new draft from the formula's latest version, or an empty one when the formula has no version yet.
     */
    public function createDraftFromLatest(Formula $formula, User $creator): FormulaVersion
    {
        $latestVersion = $formula->versions()->orderByDesc('version_number')->first();

        return $this->createDraft($formula, $creator, copyFrom: $latestVersion);
    }

    /**
     * Keep a line's laboratory ingredient only if it still matches the generic ingredient and the formula's company;
     * laboratory ingredients stay editable after submission, so the member reselects one when it no longer fits.
     */
    private function stillCompatibleLabIngredientId(FormulaLine $line, Formula $formula): ?int
    {
        $ingredient = $line->labIngredient;

        return $ingredient !== null
            && $ingredient->ingredient_ref_id === $line->ingredient_ref_id
            && $ingredient->company_id === $formula->company_id
                ? $ingredient->getKey()
                : null;
    }
}

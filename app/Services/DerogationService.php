<?php

namespace App\Services;

use App\Enums\DerogationScope;
use App\Models\Derogation;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Grants and lifts derogations; the ingredient's review is never touched (BUILD_SPEC §4.5).
 */
class DerogationService
{
    public function __construct(
        private readonly IngredientReviewSubmissionService $submissionService,
        private readonly FollowUpNotifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  string|null  $expectedFingerprint  Fingerprint of the ingredient as shown to the grantor; the grant is refused if it changed.
     */
    public function grant(LabIngredient $ingredient, User $grantor, array $data, ?string $expectedFingerprint = null): Derogation
    {
        Gate::forUser($grantor)->authorize('grant', Derogation::class);

        $isPermanent = (bool) ($data['is_permanent'] ?? false);
        $validated = Validator::make([...$data, 'is_permanent' => $isPermanent, 'reason' => trim((string) ($data['reason'] ?? ''))], [
            'scope' => ['required', Rule::enum(DerogationScope::class)],
            'reason' => ['required', 'string', 'max:5000'],
            'conditions' => ['nullable', 'string', 'max:5000'],
            'effective_from' => ['required', 'date', 'after_or_equal:'.ParisCalendar::today()->toDateString()],
            'is_permanent' => ['boolean'],
            'expires_at' => $isPermanent ? ['prohibited'] : ['required', 'date', 'after_or_equal:effective_from'],
            'formula_version_id' => ['nullable', 'integer'],
            'formula_line_id' => ['nullable', 'integer'],
            'product_id' => ['nullable', 'integer'],
        ], [
            'effective_from.after_or_equal' => "La dérogation ne peut pas commencer avant aujourd'hui.",
        ])->validate();

        $scope = $validated['scope'] instanceof DerogationScope
            ? $validated['scope']
            : DerogationScope::from($validated['scope']);
        $freshIngredient = LabIngredient::query()->whereKey($ingredient->getKey())->firstOrFail();

        $fingerprint = $this->submissionService->fingerprintFor($freshIngredient, []);

        if ($expectedFingerprint !== null && $expectedFingerprint !== $fingerprint) {
            throw ValidationException::withMessages([
                'derogation' => "L'ingrédient a changé depuis cette soumission. Demandez à l'adhérent de le soumettre de nouveau.",
            ]);
        }

        $target = $this->target($scope, $validated, $freshIngredient);

        $derogation = Derogation::query()->create([
            'lab_ingredient_id' => $freshIngredient->getKey(),
            'scope' => $scope,
            ...$target,
            'max_percentage' => $this->agreedPercentage($scope, $target, $freshIngredient),
            'reason' => $validated['reason'],
            'conditions' => $validated['conditions'] ?? null,
            'ingredient_fingerprint' => $fingerprint,
            'granted_by' => $grantor->getKey(),
            'granted_at' => now(),
            'effective_from' => $validated['effective_from'],
            'is_permanent' => $isPermanent,
            'expires_at' => $validated['expires_at'] ?? null,
        ]);
        $this->notifier->derogationChanged($derogation, $grantor);

        return $derogation;
    }

    public function lift(Derogation $derogation, User $actor, string $reason): Derogation
    {
        Gate::forUser($actor)->authorize('lift', $derogation);

        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 5000) {
            throw ValidationException::withMessages(['lift_reason' => 'Un motif de levée est obligatoire (5000 caractères maximum).']);
        }

        $updatedRows = Derogation::query()->whereKey($derogation->getKey())->whereNull('lifted_at')->update([
            'lifted_at' => now(),
            'lifted_by' => $actor->getKey(),
            'lift_reason' => $reason,
            'updated_at' => now(),
        ]);

        if ($updatedRows === 0) {
            throw ValidationException::withMessages(['derogation' => 'Cette dérogation a déjà été levée.']);
        }

        $derogation->refresh();
        $this->notifier->derogationChanged($derogation, $actor);

        return $derogation;
    }

    /**
     * Share of the ingredient the committee agrees to: the line's, or its total in the version.
     *
     * @param  array<string, int>  $target
     */
    private function agreedPercentage(DerogationScope $scope, array $target, LabIngredient $ingredient): ?float
    {
        $percentage = match ($scope) {
            DerogationScope::Line => (float) FormulaLine::query()->whereKey($target['formula_line_id'])->value('percentage'),
            DerogationScope::Version => DerogationCoverageService::ingredientPercentage($target['formula_version_id'], $ingredient->getKey()),
            DerogationScope::AllUses, DerogationScope::Product => null,
        };

        if ($percentage !== null && $percentage <= 0) {
            throw ValidationException::withMessages([
                (string) $scope->targetColumn() => "L'adhérent doit d'abord indiquer le pourcentage de cet ingrédient.",
            ]);
        }

        return $percentage;
    }

    /**
     * The single foreign key the scope requires, checked against the ingredient and its company.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, int>
     */
    private function target(DerogationScope $scope, array $data, LabIngredient $ingredient): array
    {
        $column = $scope->targetColumn();

        if ($column === null) {
            return [];
        }

        $targetId = $data[$column] ?? null;
        $isValid = $targetId !== null && match ($scope) {
            DerogationScope::Line => FormulaLine::query()
                ->whereKey($targetId)
                ->where('lab_ingredient_id', $ingredient->getKey())
                ->exists(),
            DerogationScope::Version => FormulaVersion::query()
                ->whereKey($targetId)
                ->whereHas('lines', fn (Builder $lines): Builder => $lines->where('lab_ingredient_id', $ingredient->getKey()))
                ->exists(),
            DerogationScope::Product => Product::query()
                ->whereKey($targetId)
                ->where('company_id', $ingredient->company_id)
                ->exists(),
            DerogationScope::AllUses => true,
        };

        if (! $isValid) {
            throw ValidationException::withMessages([
                $column => "Sélectionnez un élément de la même société qui correspond à la portée et à l'ingrédient.",
            ]);
        }

        return [$column => (int) $targetId];
    }
}

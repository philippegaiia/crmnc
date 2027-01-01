<?php

namespace Database\Factories;

use App\Enums\DerogationScope;
use App\Models\Derogation;
use App\Models\LabIngredient;
use App\Models\User;
use App\Services\IngredientReviewSubmissionService;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Derogation>
 */
class DerogationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lab_ingredient_id' => LabIngredient::factory(),
            'scope' => DerogationScope::AllUses,
            'reason' => fake()->sentence(),
            'ingredient_fingerprint' => fn (array $attributes): string => app(IngredientReviewSubmissionService::class)->fingerprintFor(
                LabIngredient::query()->whereKey($attributes['lab_ingredient_id'])->firstOrFail(),
                [],
            ),
            'granted_by' => User::factory()->evaluateur(),
            'granted_at' => now(),
            'effective_from' => today(),
            'is_permanent' => false,
            'expires_at' => today()->addMonths(3),
        ];
    }
}

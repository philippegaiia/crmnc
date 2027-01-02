<?php

namespace Database\Factories;

use App\Enums\FormulaVersionStatus;
use App\Models\Attestation;
use App\Models\AttestationProduct;
use App\Models\Derogation;
use App\Models\Product;
use App\Services\ParisCalendar;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttestationProduct>
 */
class AttestationProductFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'attestation_id' => Attestation::factory(),
            'product_id' => fn (array $attributes): Product => Product::factory()->create([
                'company_id' => Attestation::query()->whereKey($attributes['attestation_id'])->firstOrFail()->company_id,
                'white_label_client' => null,
            ]),
            'snapshot' => fn (array $attributes): array => $this->snapshot($attributes, []),
        ];
    }

    public function withDerogations(Derogation ...$derogations): static
    {
        return $this->state(fn (): array => [
            'snapshot' => fn (array $attributes): array => $this->snapshot($attributes, array_values($derogations)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<Derogation>  $derogations
     * @return array<string, mixed>
     */
    private function snapshot(array $attributes, array $derogations): array
    {
        $product = Product::query()->whereKey($attributes['product_id'])->firstOrFail();

        return [
            'name' => $product->name,
            'brand' => $product->brand,
            'white_label_client' => $product->white_label_client,
            'category' => null,
            'formula_code' => 'F-'.$product->getKey(),
            'formula_version' => 1,
            'decision' => FormulaVersionStatus::Accepte->value,
            'decided_on' => ParisCalendar::today()->toDateString(),
            'derogations' => array_map(fn (Derogation $derogation): array => [
                'id' => $derogation->getKey(),
                'ingredient' => (string) $derogation->labIngredient?->commercial_name,
                'scope' => $derogation->scope->value,
                'reason' => $derogation->reason,
                'conditions' => $derogation->conditions,
                'expires_at' => $derogation->is_permanent ? null : $derogation->expires_at?->toDateString(),
            ], $derogations),
        ];
    }
}

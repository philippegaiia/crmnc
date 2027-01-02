<?php

namespace Database\Factories;

use App\Enums\AttestationStatus;
use App\Models\Attestation;
use App\Models\Membership;
use App\Models\User;
use App\Services\AttestationPdfRenderer;
use App\Services\ParisCalendar;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An issued attestation without its PDF, covering its membership from today.
 *
 * @extends Factory<Attestation>
 */
class AttestationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $sequence = (int) Attestation::query()->max('sequence') + 1;

        return [
            'membership_id' => Membership::factory()->active(),
            'company_id' => fn (array $attributes): int => $this->membership($attributes)->company_id,
            'number' => sprintf('NC-%d-%04d', ParisCalendar::today()->year, $sequence),
            'year' => ParisCalendar::today()->year,
            'sequence' => $sequence,
            'status' => AttestationStatus::Issued,
            'issued_at' => now(),
            'issued_by' => User::factory()->gestionnaire(),
            'valid_from' => ParisCalendar::today(),
            'valid_until' => fn (array $attributes): string => $this->membership($attributes)->ends_on->toDateString(),
            'template_version' => AttestationPdfRenderer::TEMPLATE_VERSION,
            'snapshot' => fn (array $attributes): array => [
                'company' => ['legal_name' => (string) $this->membership($attributes)->company?->legal_name, 'address' => []],
                'association' => ['name' => 'Nouvelle Cosmétique', 'address' => null, 'signatory_name' => null, 'signatory_role' => null, 'wording' => ''],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function membership(array $attributes): Membership
    {
        return Membership::query()->whereKey($attributes['membership_id'])->firstOrFail();
    }
}

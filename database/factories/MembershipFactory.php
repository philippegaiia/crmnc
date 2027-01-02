<?php

namespace Database\Factories;

use App\Enums\MembershipStatus;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Services\ParisCalendar;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Membership>
 */
class MembershipFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'starts_on' => ParisCalendar::today(),
            'ends_on' => ParisCalendar::today()->addYear()->subDay(),
            'amount_due' => '150.00',
        ];
    }

    public function active(): static
    {
        return $this->state(fn (): array => [
            'status' => MembershipStatus::Active,
            'activated_at' => now(),
            'activated_by' => User::factory()->gestionnaire(),
        ]);
    }

    public function terminated(): static
    {
        return $this->state(fn (): array => [
            'status' => MembershipStatus::Terminated,
            'terminated_on' => ParisCalendar::today(),
            'terminated_by' => User::factory()->gestionnaire(),
            'termination_reason' => 'Départ',
        ]);
    }
}

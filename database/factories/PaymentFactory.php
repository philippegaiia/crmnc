<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use App\Services\ParisCalendar;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'membership_id' => Membership::factory(),
            'paid_on' => ParisCalendar::today(),
            'amount' => '50.00',
            'type' => PaymentType::Receipt,
            'method' => PaymentMethod::Transfer,
            'recorded_by' => User::factory()->gestionnaire(),
        ];
    }
}

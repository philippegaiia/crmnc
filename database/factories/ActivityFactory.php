<?php

namespace Database\Factories;

use App\Enums\ActivityNature;
use App\Enums\ActivityStatus;
use App\Enums\ActivityType;
use App\Models\Activity;
use App\Models\Company;
use App\Models\User;
use App\Services\ParisCalendar;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Activity>
 */
class ActivityFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'nature' => ActivityNature::Event,
            'type' => ActivityType::Call,
            'status' => ActivityStatus::Done,
            'done_on' => ParisCalendar::today(),
            'created_by' => User::factory()->gestionnaire(),
        ];
    }

    public function task(?string $plannedOn = null): static
    {
        return $this->state(fn (): array => [
            'nature' => ActivityNature::Task,
            'status' => ActivityStatus::ToDo,
            'planned_on' => $plannedOn ?? ParisCalendar::today(),
            'done_on' => null,
            'owner_id' => User::factory()->gestionnaire(),
        ]);
    }
}

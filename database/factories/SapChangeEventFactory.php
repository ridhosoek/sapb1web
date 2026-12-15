<?php

namespace Database\Factories;

use App\Domain\Sap\Enums\ChangeEventStatus;
use App\Models\SapChangeEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SapChangeEvent>
 */
class SapChangeEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_db' => 'TEST_DB',
            'code' => $this->faker->uuid(),
            'object_type' => '540000006',
            'object_key' => (string) $this->faker->numberBetween(1, 999999),
            'action' => 'A',
            'sap_created_at' => now()->utc()->format('Y-m-d H:i:s.v'),
            'status' => ChangeEventStatus::Pending,
            'attempts' => 0,
        ];
    }

    public function done(): static
    {
        return $this->state(fn (): array => [
            'status' => ChangeEventStatus::Done,
            'processed_at' => now(),
        ]);
    }
}

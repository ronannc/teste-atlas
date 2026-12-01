<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\Seat;
use App\Models\Sector;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Seat>
 */
class SeatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => Event::factory(),
            'sector_id' => fn (array $attributes) => Sector::factory()->state(['event_id' => $attributes['event_id']]),
            'row_label' => 'A',
            'number' => fake()->unique()->numberBetween(1, 5000),
        ];
    }
}

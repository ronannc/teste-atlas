<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\Sector;
use App\Services\Sector\GenerateSeatsService;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Sector>
 */
class SectorFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => Event::factory(),
            'name' => fake()->unique()->words(2, true),
            'price_cents' => 5000,
            'rows_count' => 2,
            'seats_per_row' => 3,
        ];
    }

    /** Gera os assentos do setor, do mesmo jeito que a API. */
    public function withSeats(): static
    {
        return $this->afterCreating(fn (Sector $sector) => app(GenerateSeatsService::class)->execute($sector));
    }
}

<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Event>
 */
class EventFactory extends Factory
{
    /**
     * Por padrão: a venda abre em 10 dias e o evento acontece em 30 dias (nada aberto ainda).
     * O organizador precisa ter a role `organizer`, então rode o RolePermissionSeeder antes.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organizer_id' => User::factory()->organizer(),
            'name' => fake()->sentence(3),
            'description' => fake()->paragraph(),
            'venue' => fake()->company().' - '.fake()->city(),
            'starts_at' => now()->addDays(30),
            'sales_open_at' => now()->addDays(10),
        ];
    }

    public function ownedBy(User $organizer): static
    {
        return $this->state(['organizer_id' => $organizer->getKey()]);
    }

    /** A venda já abriu (e o evento ainda não começou). */
    public function salesOpen(): static
    {
        return $this->state(['sales_open_at' => now()->subDay()]);
    }

    /** O evento já aconteceu (e a venda abriu antes dele). */
    public function past(): static
    {
        return $this->state([
            'starts_at' => now()->subDays(5),
            'sales_open_at' => now()->subDays(20),
        ]);
    }
}

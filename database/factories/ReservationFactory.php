<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Reservation>
 */
class ReservationFactory extends Factory
{
    /**
     * Por padrão: reserva pendente, ainda dentro do prazo.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'event_id' => Event::factory(),
            'seat_count' => 1,
            'total_cents' => 10000,
            'expires_at' => now()->addMinutes(10),
        ];
    }

    public function confirmed(): static
    {
        return $this->state(fn () => ['confirmed_at' => now()]);
    }

    public function cancelled(): static
    {
        return $this->state(fn () => ['confirmed_at' => now()->subHour(), 'cancelled_at' => now()]);
    }

    /** Venceu sem confirmação (ainda não conciliada pela rotina). */
    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => now()->subMinute()]);
    }
}

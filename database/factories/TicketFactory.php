<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\Reservation;
use App\Models\Seat;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ticket>
 */
class TicketFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reservation_id' => Reservation::factory()->confirmed(),
            'event_id' => Event::factory(),
            'seat_id' => Seat::factory(),
            'user_id' => User::factory(),
            'price_cents' => 10000,
            'code' => Ticket::newCode(),
        ];
    }

    public function withCpf(string $cpf = '52998224725'): static
    {
        return $this->afterMaking(fn (Ticket $ticket) => $ticket->setCpf($cpf));
    }
}

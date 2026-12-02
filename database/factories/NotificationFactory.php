<?php

namespace Database\Factories;

use App\Models\Notification;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Notification>
 */
class NotificationFactory extends Factory
{
    /**
     * Por padrão: pendente e pronta para enviar agora.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'reservation_id' => Reservation::factory()->confirmed(),
            'user_id' => User::factory(),
            'type' => Notification::TICKET_ISSUED,
            'status' => Notification::PENDING,
            'next_attempt_at' => now(),
        ];
    }

    public function sent(): static
    {
        return $this->state(fn () => ['status' => Notification::SENT, 'attempts' => 1, 'sent_at' => now(), 'next_attempt_at' => null]);
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => Notification::FAILED, 'attempts' => 6, 'failed_at' => now(), 'next_attempt_at' => null, 'last_error' => 'timeout', 'last_error_at' => now(),
        ]);
    }

    /** Pendente, mas só pode ser tentada daqui a `$seconds`. */
    public function waiting(int $seconds = 600): static
    {
        return $this->state(fn () => ['next_attempt_at' => now()->addSeconds($seconds)]);
    }
}

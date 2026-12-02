<?php

namespace App\Models;

use Database\Factories\NotificationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Notificação ao comprador (outbox). O envio é feito por `SendNotificationJob`.
 *
 * @property int $id
 * @property string $uuid
 * @property int $reservation_id
 * @property int $user_id
 * @property string $type
 * @property string $status
 * @property int $attempts
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $dispatched_at
 * @property Carbon|null $locked_until
 * @property string|null $last_error
 * @property Carbon|null $last_error_at
 * @property Carbon|null $sent_at
 * @property Carbon|null $failed_at
 */
class Notification extends Model
{
    /** @use HasFactory<NotificationFactory> */
    use HasFactory;

    public const TICKET_ISSUED = 'ticket_issued';

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    public const STATUSES = [self::PENDING, self::SENT, self::FAILED, self::SKIPPED];

    /**
     * Prefixo do `last_error` quando a falha faz parte de uma queda do provedor (o circuito abriu ou continua aberto).
     * O Grafana usa este prefixo para separar "provedor fora do ar" de uma falha isolada.
     */
    public const CIRCUIT_OPEN = 'circuito aberto';

    protected function casts(): array
    {
        return [
            'next_attempt_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'locked_until' => 'datetime',
            'last_error_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /** Cria a notificação de um tipo para uma compra, pronta para ser enviada agora. */
    public static function newFor(Reservation $reservation, string $type = self::TICKET_ISSUED): self
    {
        $notification = new self;
        $notification->forceFill([
            'uuid' => (string) Str::uuid(),
            'reservation_id' => $reservation->getKey(),
            'user_id' => $reservation->user_id,
            'type' => $type,
            'status' => self::PENDING,
            'next_attempt_at' => Carbon::now(),
        ]);

        return $notification;
    }

    /** @return BelongsTo<Reservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

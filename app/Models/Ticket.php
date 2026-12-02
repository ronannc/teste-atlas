<?php

namespace App\Models;

use App\Concerns\HasProtectedCpf;
use Database\Factories\TicketFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Ingresso de um assento. Guarda cópia própria do CPF do comprador (criptografado + hash) e, por isso,
 * continua válido mesmo que o cadastro do cliente seja removido.
 *
 * @property int $id
 * @property int $reservation_id
 * @property int $event_id
 * @property int $seat_id
 * @property int $user_id
 * @property int $price_cents
 * @property string $code
 * @property string|null $cpf
 * @property string|null $cpf_hash
 * @property Carbon|null $created_at
 */
#[Hidden(['cpf', 'cpf_hash'])]
class Ticket extends Model
{
    /** @use HasFactory<TicketFactory> */
    use HasFactory, HasProtectedCpf;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'cpf' => 'encrypted',
        ];
    }

    /** Código aleatório de 128 bits em hexadecimal (32 caracteres). É o conteúdo do QR code. */
    public static function newCode(): string
    {
        return Str::lower(bin2hex(random_bytes(16)));
    }

    /** @return BelongsTo<Reservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<Seat, $this> */
    public function seat(): BelongsTo
    {
        return $this->belongsTo(Seat::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

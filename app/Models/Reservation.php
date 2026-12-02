<?php

namespace App\Models;

use Database\Factories\ReservationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $event_id
 * @property int $seat_count
 * @property int $total_cents
 * @property Carbon $expires_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $cancelled_at
 */
class Reservation extends Model
{
    /** @use HasFactory<ReservationFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const CONFIRMED = 'confirmed';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const STATES = [self::PENDING, self::CONFIRMED, self::CANCELLED, self::EXPIRED];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return HasMany<ReservationItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ReservationItem::class);
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    /**
     * Estado deduzido das datas (não existe coluna `status`).
     */
    public function state(): string
    {
        return match (true) {
            $this->cancelled_at !== null => self::CANCELLED,
            $this->confirmed_at !== null => self::CONFIRMED,
            $this->expires_at->lte(Carbon::now()) => self::EXPIRED,
            default => self::PENDING,
        };
    }

    /** Vencida sem confirmação: já não segura nenhum assento. */
    public function hasExpired(): bool
    {
        return $this->confirmed_at === null && $this->expires_at->lte(Carbon::now());
    }

    /**
     * Filtra pelo estado, com a mesma regra de `state()`.
     *
     * @param  Builder<Reservation>  $query
     */
    public function scopeInState(Builder $query, ?string $state): void
    {
        $now = Carbon::now();

        match ($state) {
            self::CANCELLED => $query->whereNotNull('cancelled_at'),
            self::CONFIRMED => $query->whereNotNull('confirmed_at')->whereNull('cancelled_at'),
            self::EXPIRED => $query->whereNull('confirmed_at')->whereNull('cancelled_at')->where('expires_at', '<=', $now),
            self::PENDING => $query->whereNull('confirmed_at')->whereNull('cancelled_at')->where('expires_at', '>', $now),
            default => null,
        };
    }
}

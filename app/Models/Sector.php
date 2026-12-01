<?php

namespace App\Models;

use Database\Factories\SectorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// `event_id`, `rows_count` e `seats_per_row` ficam fora do $fillable: definidos só pelo service.
#[Fillable(['name', 'price_cents'])]
class Sector extends Model
{
    /** @use HasFactory<SectorFactory> */
    use HasFactory;

    public const SORTABLE = ['name', 'price_cents', 'created_at'];

    public const MAX_ROWS = 100;

    public const MAX_SEATS_PER_ROW = 100;

    public const MAX_PRICE_CENTS = 10_000_000;

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return HasMany<Seat, $this> */
    public function seats(): HasMany
    {
        return $this->hasMany(Seat::class);
    }

    public function seatsCount(): int
    {
        return $this->rows_count * $this->seats_per_row;
    }

    /**
     * Ordenação segura: só colunas de SORTABLE, com o id como desempate estável. Padrão: nome.
     *
     * @param  Builder<Sector>  $query
     */
    #[Scope]
    protected function listingOrder(Builder $query, ?string $sort, ?string $direction): void
    {
        $column = in_array($sort, self::SORTABLE, true) ? $sort : 'name';
        $direction = $direction === 'desc' ? 'desc' : 'asc';

        $query->orderBy($column, $direction)->orderBy('id', $direction);
    }
}

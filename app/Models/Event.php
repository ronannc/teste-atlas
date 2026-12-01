<?php

namespace App\Models;

use App\Enums\RoleName;
use App\Exceptions\BusinessRuleException;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $organizer_id
 * @property string $name
 * @property string|null $description
 * @property string $venue
 * @property Carbon $starts_at
 * @property Carbon $sales_open_at
 */
// `organizer_id` fica fora do $fillable: o dono é sempre definido pelo service, nunca pela requisição.
#[Fillable(['name', 'description', 'venue', 'starts_at', 'sales_open_at'])]
class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory;

    public const SALES_UPCOMING = 'upcoming';

    public const SALES_OPEN = 'open';

    public const SALES_CLOSED = 'closed';

    /** Colunas aceitas para ordenar a listagem de eventos. */
    public const SORTABLE = ['name', 'starts_at', 'sales_open_at', 'created_at'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'sales_open_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_id');
    }

    /** @return HasMany<Sector, $this> */
    public function sectors(): HasMany
    {
        return $this->hasMany(Sector::class);
    }

    /** @return HasMany<Seat, $this> */
    public function seats(): HasMany
    {
        return $this->hasMany(Seat::class);
    }

    /** A venda já abriu (`sales_open_at` já passou). A partir daí o evento e o mapa ficam travados. */
    public function salesHaveOpened(): bool
    {
        return $this->sales_open_at->lte(Carbon::now());
    }

    /**
     * O mapa de assentos só muda antes da abertura da venda (criar, editar e remover setores).
     *
     * @throws BusinessRuleException
     */
    public function ensureSeatMapIsOpen(): void
    {
        if ($this->salesHaveOpened()) {
            throw new BusinessRuleException(
                'A venda deste evento já abriu: o mapa de assentos não pode mais ser alterado.'
            );
        }
    }

    /** `upcoming` (ainda não abriu), `open` (aberta) ou `closed` (o evento já começou). */
    public function salesStatus(): string
    {
        $now = Carbon::now();

        return match (true) {
            $this->sales_open_at->gt($now) => self::SALES_UPCOMING,
            $this->starts_at->gt($now) => self::SALES_OPEN,
            default => self::SALES_CLOSED,
        };
    }

    /**
     * O organizador só enxerga os próprios eventos. Admin e cliente enxergam o catálogo inteiro.
     *
     * @param  Builder<Event>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $actor): void
    {
        if ($actor->hasRole(RoleName::Organizer)) {
            $query->where('organizer_id', $actor->getKey());
        }
    }

    /**
     * Busca por parte do nome ou do local. Os curingas do LIKE digitados pelo usuário são escapados.
     *
     * @param  Builder<Event>  $query
     */
    #[Scope]
    protected function search(Builder $query, ?string $term): void
    {
        if (blank($term)) {
            return;
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        $query->where(fn (Builder $query) => $query
            ->where('name', 'like', $like)
            ->orWhere('venue', 'like', $like));
    }

    /**
     * `starts_at` a partir do início do dia informado (UTC).
     *
     * @param  Builder<Event>  $query
     */
    #[Scope]
    protected function startsFrom(Builder $query, ?string $date): void
    {
        if (filled($date)) {
            $query->where('starts_at', '>=', Carbon::parse($date)->utc()->startOfDay());
        }
    }

    /**
     * `starts_at` até o fim do dia informado (UTC).
     *
     * @param  Builder<Event>  $query
     */
    #[Scope]
    protected function startsTo(Builder $query, ?string $date): void
    {
        if (filled($date)) {
            $query->where('starts_at', '<=', Carbon::parse($date)->utc()->endOfDay());
        }
    }

    /**
     * Ordenação segura: só colunas de SORTABLE, com o id como desempate estável. Padrão: início do evento.
     *
     * @param  Builder<Event>  $query
     */
    #[Scope]
    protected function listingOrder(Builder $query, ?string $sort, ?string $direction): void
    {
        $column = in_array($sort, self::SORTABLE, true) ? $sort : 'starts_at';
        $direction = $direction === 'desc' ? 'desc' : 'asc';

        $query->orderBy($column, $direction)->orderBy('id', $direction);
    }
}

<?php

namespace App\Models;

use Database\Factories\SeatFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $event_id
 * @property int $sector_id
 * @property string $row_label
 * @property int $number
 * @property-read string|null $status Só existe quando a consulta usa o scope `withStatus()`.
 */
class Seat extends Model
{
    /** @use HasFactory<SeatFactory> */
    use HasFactory;

    public const AVAILABLE = 'available';

    public const RESERVED = 'reserved';

    public const SOLD = 'sold';

    public const STATUSES = [self::AVAILABLE, self::RESERVED, self::SOLD];

    public $timestamps = false;

    /**
     * ÚNICA definição de disponibilidade do sistema (regras 8 e 9 da spec `reserva-e-checkout`).
     * Considera os aliases `rv` (reserva) e `ri` (item) do scope `withStatus()`; o `?` é o instante atual.
     *
     * - sem item: `available`;
     * - reserva confirmada: `sold`;
     * - reserva não confirmada ainda dentro do prazo: `reserved`;
     * - reserva não confirmada vencida (mesmo que a limpeza ainda não tenha rodado): `available`.
     */
    public static function statusExpression(): string
    {
        return "CASE WHEN rv.id IS NULL THEN 'available' "
            ."WHEN rv.confirmed_at IS NOT NULL THEN 'sold' "
            ."WHEN rv.expires_at > ? THEN 'reserved' "
            ."ELSE 'available' END";
    }

    /**
     * Junta o item e a reserva do assento e devolve a coluna `status`. Um assento tem no máximo um item
     * (UNIQUE em `seat_id`), então a junção não multiplica linhas.
     *
     * @param  Builder<Seat>  $query
     */
    #[Scope]
    protected function withStatus(Builder $query): void
    {
        $query->leftJoin('reservation_items as ri', 'ri.seat_id', '=', 'seats.id')
            ->leftJoin('reservations as rv', 'rv.id', '=', 'ri.reservation_id')
            ->select('seats.*')
            ->selectRaw(self::statusExpression().' as status', [Carbon::now()]);
    }

    /**
     * Filtra pelo status, com a mesma expressão de `withStatus()`. Exige que `withStatus()` já tenha sido aplicado.
     *
     * @param  Builder<Seat>  $query
     */
    #[Scope]
    protected function whereStatus(Builder $query, ?string $status): void
    {
        if (filled($status)) {
            $query->whereRaw('('.self::statusExpression().') = ?', [Carbon::now(), $status]);
        }
    }

    /**
     * Rótulo da fileira estilo planilha: 1 => A, 26 => Z, 27 => AA, 28 => AB...
     */
    public static function rowLabel(int $position): string
    {
        $label = '';

        for ($n = $position; $n > 0; $n = intdiv($n - 1, 26)) {
            $label = chr(65 + ($n - 1) % 26).$label;
        }

        return $label;
    }

    /** Ex.: `A-12`. */
    public function label(): string
    {
        return "{$this->row_label}-{$this->number}";
    }

    /** @return BelongsTo<Sector, $this> */
    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}

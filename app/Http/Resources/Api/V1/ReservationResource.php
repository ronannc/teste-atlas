<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Reservation;
use App\Models\ReservationItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Reservation
 */
class ReservationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            /**
             * Deduzido das datas: `pending` (dentro do prazo), `confirmed`, `cancelled` ou `expired`
             * (venceu sem confirmação).
             *
             * @var 'pending'|'confirmed'|'cancelled'|'expired'
             */
            'state' => $this->state(),
            'seat_count' => $this->seat_count,
            /** Soma dos preços dos assentos no momento da reserva, em centavos de real. */
            'total_cents' => $this->total_cents,
            /** Prazo da reserva (ISO 8601, UTC). Depois dele, sem confirmação, os assentos voltam a ficar livres. */
            'expires_at' => $this->expires_at,
            'confirmed_at' => $this->confirmed_at,
            'cancelled_at' => $this->cancelled_at,
            'created_at' => $this->created_at,
            /**
             * Assentos da reserva. Uma reserva expirada ou cancelada não guarda mais os assentos (lista vazia).
             *
             * @var list<array{seat_id: int, label: string, sector_name: string, price_cents: int}>
             */
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (ReservationItem $item) => [
                'seat_id' => $item->seat_id,
                'label' => $item->seat->label(),
                'sector_name' => $item->seat->sector->name,
                'price_cents' => $item->price_cents,
            ])->values()->all()),
            /** Ingressos emitidos (um por assento). Só existem depois da confirmação. */
            'tickets' => TicketResource::collection($this->whenLoaded('tickets')),
        ];
    }
}

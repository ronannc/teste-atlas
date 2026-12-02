<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Seat;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Seat
 */
class SeatResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sector_id' => $this->sector_id,
            'sector_name' => $this->sector->name,
            /** Fileira (A, B, ..., AA...). */
            'row' => $this->row_label,
            'number' => $this->number,
            /** Ex.: `A-12`. */
            'label' => $this->label(),
            /** Preço do assento (o do setor), em centavos de real. */
            'price_cents' => $this->sector->price_cents,
            /**
             * `available` (livre, inclusive com reserva vencida), `reserved` (segurado por uma reserva ainda
             * dentro do prazo) ou `sold` (compra confirmada).
             *
             * @var 'available'|'reserved'|'sold'
             */
            'status' => $this->status,
        ];
    }
}

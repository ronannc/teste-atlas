<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Ticket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Ticket
 */
class TicketResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Código único do ingresso: é o conteúdo do QR code. */
            'code' => $this->code,
            'reservation_id' => $this->reservation_id,
            'event_id' => $this->event_id,
            /**
             * @var array{id: int, label: string, row: string, number: int, sector_name: string}|null
             */
            'seat' => $this->whenLoaded('seat', fn () => [
                'id' => $this->seat->id,
                'label' => $this->seat->label(),
                'row' => $this->seat->row_label,
                'number' => $this->seat->number,
                'sector_name' => $this->seat->sector->name,
            ]),
            /** Preço do assento na emissão, em centavos de real. */
            'price_cents' => $this->price_cents,
            /** CPF do comprador, sempre mascarado (ex.: `***.982.247-**`). */
            'cpf' => $this->maskedCpf(),
            'created_at' => $this->created_at,
        ];
    }
}

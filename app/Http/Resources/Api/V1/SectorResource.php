<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Sector;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Sector
 */
class SectorResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'name' => $this->name,
            /** Preço de cada assento, em centavos de real (BRL). */
            'price_cents' => $this->price_cents,
            /** Quantidade de fileiras. */
            'rows' => $this->rows_count,
            /** Assentos por fileira. */
            'seats_per_row' => $this->seats_per_row,
            /** Total de assentos do setor (`rows` x `seats_per_row`). */
            'seats_count' => $this->seatsCount(),
            'created_at' => $this->created_at,
        ];
    }
}

<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Event
 */
class EventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'venue' => $this->venue,
            /** Início do evento (ISO 8601, UTC). */
            'starts_at' => $this->starts_at,
            /** Abertura da venda (ISO 8601, UTC). */
            'sales_open_at' => $this->sales_open_at,
            /**
             * `upcoming` (a venda ainda não abriu), `open` (venda aberta) ou `closed` (o evento já começou).
             *
             * @var 'upcoming'|'open'|'closed'
             */
            'sales_status' => $this->salesStatus(),
            /** Dono do evento. Só aparece para o admin e para o próprio organizador. */
            'organizer_id' => $this->when($request->user()?->can('update', $this->resource), $this->organizer_id),
            'created_at' => $this->created_at,
        ];
    }
}

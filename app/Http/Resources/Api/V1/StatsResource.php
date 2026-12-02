<?php

namespace App\Http\Resources\Api\V1;

use App\Models\CustomerStats;
use App\Models\EventStats;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Indicadores de reservas do evento ou do cliente. Só a rotina de conciliação os escreve, então têm atraso de
 * até o intervalo dela (`updated_at` mostra quando foram calculados).
 *
 * @mixin EventStats|CustomerStats
 */
class StatsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $reservations = (int) $this->reservations_count;
        $confirmed = (int) $this->confirmed_count;
        $expired = (int) $this->expired_count;

        return [
            /** Reservas criadas. */
            'reservations' => $reservations,
            /** Reservas confirmadas (não diminui quando há cancelamento). */
            'confirmed' => $confirmed,
            /** Compras confirmadas que foram canceladas depois. */
            'cancelled' => (int) $this->cancelled_count,
            /** Reservas que venceram sem confirmação. */
            'expired' => $expired,
            /** Reservas ainda dentro do prazo: reservas menos confirmadas e menos expiradas. */
            'in_progress' => max(0, $reservations - $confirmed - $expired),
            /** Quando a conciliação calculou estes números (`null` se ainda não calculou). */
            'updated_at' => $this->updated_at,
        ];
    }
}

<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Relatório de vendas de um evento, lido do resumo mantido pela conciliação (atraso de até alguns minutos).
 */
class SalesReportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /**
             * Totais do período. Valores em centavos de real. `occupancy` é de 0 a 1 (vendidos sobre a capacidade).
             * Com `from`/`to`, vendidos e receita são só os do período, e a capacidade é a do evento inteiro.
             * Os `cancelled_*` são as compras confirmadas que foram canceladas (pela data do cancelamento).
             *
             * @var array{tickets_sold: int, reservations_confirmed: int, gross_cents: int, average_ticket_cents: int, capacity: int, occupancy: float, cancelled_reservations: int, cancelled_tickets: int, cancelled_cents: int}
             */
            'summary' => $this->resource['summary'],
            /**
             * Um item por setor do evento, mesmo os sem venda.
             *
             * @var list<array{sector_id: int, name: string, price_cents: int, capacity: int, tickets_sold: int, gross_cents: int, occupancy: float}>
             */
            'by_sector' => $this->resource['by_sector'],
            /**
             * Uma linha por dia (UTC) com venda confirmada, em ordem cronológica. Dias sem venda não aparecem.
             *
             * @var list<array{date: string, tickets_sold: int, reservations_confirmed: int, gross_cents: int}>
             */
            'by_day' => $this->resource['by_day'],
            /** Quando a conciliação gravou a última mudança destes números (UTC). `null` se ainda não há vendas calculadas. */
            'calculated_at' => $this->resource['calculated_at'],
        ];
    }
}

<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\Sector;
use Illuminate\Support\Facades\DB;

class EventSalesReportService
{
    /**
     * Relatório de vendas do evento, lido do resumo que a conciliação mantém (`event_sales_daily` e
     * `event_sector_sales_daily`). Não agrega reservas nem itens: responde em milissegundos mesmo com centenas de
     * milhares de ingressos, ao custo de um atraso de até o intervalo da conciliação (`calculated_at` informa).
     *
     * Vende-se o que está **confirmado e não cancelado**, no dia da confirmação; as compras canceladas aparecem
     * à parte, no dia do cancelamento. `from` e `to` (dias, UTC) filtram as duas coisas por esses dias.
     *
     * @return array{
     *     summary: array{tickets_sold: int, reservations_confirmed: int, gross_cents: int, average_ticket_cents: int, capacity: int, occupancy: float, cancelled_reservations: int, cancelled_tickets: int, cancelled_cents: int},
     *     by_sector: list<array{sector_id: int, name: string, price_cents: int, capacity: int, tickets_sold: int, gross_cents: int, occupancy: float}>,
     *     by_day: list<array{date: string, tickets_sold: int, reservations_confirmed: int, gross_cents: int}>,
     *     calculated_at: string|null,
     * }
     */
    public function execute(Event $event, ?string $from, ?string $to): array
    {
        $days = DB::table('event_sales_daily')
            ->where('event_id', $event->getKey())
            ->when($from, fn ($query) => $query->where('date', '>=', $from))
            ->when($to, fn ($query) => $query->where('date', '<=', $to))
            ->orderBy('date')
            ->get();

        $sold = DB::table('event_sector_sales_daily')
            ->where('event_id', $event->getKey())
            ->when($from, fn ($query) => $query->where('date', '>=', $from))
            ->when($to, fn ($query) => $query->where('date', '<=', $to))
            ->selectRaw('sector_id, SUM(tickets_sold) as tickets, SUM(gross_cents) as cents')
            ->groupBy('sector_id')
            ->get()
            ->keyBy('sector_id');

        $bySector = $event->sectors()->orderBy('id')->get()->map(function (Sector $sector) use ($sold): array {
            $capacity = $sector->rows_count * $sector->seats_per_row;
            $tickets = (int) ($sold[$sector->getKey()]->tickets ?? 0);

            return [
                'sector_id' => $sector->getKey(),
                'name' => $sector->name,
                'price_cents' => $sector->price_cents,
                'capacity' => $capacity,
                'tickets_sold' => $tickets,
                'gross_cents' => (int) ($sold[$sector->getKey()]->cents ?? 0),
                'occupancy' => $this->ratio($tickets, $capacity),
            ];
        })->all();

        $tickets = (int) $days->sum('tickets_sold');
        $gross = (int) $days->sum('gross_cents');
        $capacity = array_sum(array_column($bySector, 'capacity'));

        return [
            'summary' => [
                'tickets_sold' => $tickets,
                'reservations_confirmed' => (int) $days->sum('reservations_confirmed'),
                'gross_cents' => $gross,
                'average_ticket_cents' => $tickets > 0 ? intdiv($gross, $tickets) : 0,
                'capacity' => $capacity,
                'occupancy' => $this->ratio($tickets, $capacity),
                'cancelled_reservations' => (int) $days->sum('cancelled_reservations'),
                'cancelled_tickets' => (int) $days->sum('cancelled_tickets'),
                'cancelled_cents' => (int) $days->sum('cancelled_cents'),
            ],
            'by_sector' => $bySector,
            'by_day' => $days->filter(fn (object $day): bool => $day->tickets_sold > 0 || $day->reservations_confirmed > 0)
                ->map(fn (object $day): array => [
                    'date' => (string) $day->date,
                    'tickets_sold' => (int) $day->tickets_sold,
                    'reservations_confirmed' => (int) $day->reservations_confirmed,
                    'gross_cents' => (int) $day->gross_cents,
                ])->values()->all(),
            'calculated_at' => $days->isEmpty() ? null : (string) $days->max('updated_at'),
        ];
    }

    private function ratio(int $part, int $whole): float
    {
        return $whole > 0 ? round($part / $whole, 4) : 0.0;
    }
}

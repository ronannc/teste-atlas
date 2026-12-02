<?php

namespace App\Services\Event;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RecountEventSalesService
{
    /**
     * Recalcula o resumo de vendas de um evento nos dias de `$fromDay` a `$toDay` (inclusive, UTC), a partir das datas
     * das reservas: apaga as linhas desses dias e grava as novas, na mesma transação, então o relatório nunca vê
     * um dia pela metade. É idempotente e se corrige sozinha, em vez de somar.
     *
     * Vendido = confirmado e não cancelado, no dia da confirmação. Cancelado = no dia do cancelamento. Só entram
     * dias com movimento. Os itens das reservas confirmadas ficam depois da data do evento (só os ingressos são
     * apagados), por isso a fonte são as reservas e os itens.
     *
     * Quem chama (a conciliação) é a única escritora: não há contador na hora da disputa por assento.
     */
    public function execute(int $eventId, string $fromDay, string $toDay): void
    {
        $from = Carbon::parse($fromDay)->startOfDay();
        $until = Carbon::parse($toDay)->addDay()->startOfDay();
        $now = Carbon::now();

        DB::transaction(function () use ($eventId, $from, $until, $now): void {
            // Todas as leituras antes de escrever: no REPEATABLE READ elas veem o mesmo instante do banco.
            $sold = DB::table('reservations')
                ->where('event_id', $eventId)->whereNotNull('confirmed_at')->whereNull('cancelled_at')
                ->where('confirmed_at', '>=', $from)->where('confirmed_at', '<', $until)
                ->selectRaw('DATE(confirmed_at) as day, COUNT(*) as reservations, SUM(seat_count) as tickets, SUM(total_cents) as cents')
                ->groupBy('day')->get();

            $cancelled = DB::table('reservations')
                ->where('event_id', $eventId)->whereNotNull('confirmed_at')->whereNotNull('cancelled_at')
                ->where('cancelled_at', '>=', $from)->where('cancelled_at', '<', $until)
                ->selectRaw('DATE(cancelled_at) as day, COUNT(*) as reservations, SUM(seat_count) as tickets, SUM(total_cents) as cents')
                ->groupBy('day')->get();

            $bySector = DB::table('reservation_items as item')
                ->join('reservations as rv', 'rv.id', '=', 'item.reservation_id')
                ->join('seats as seat', 'seat.id', '=', 'item.seat_id')
                ->where('rv.event_id', $eventId)->whereNotNull('rv.confirmed_at')->whereNull('rv.cancelled_at')
                ->where('rv.confirmed_at', '>=', $from)->where('rv.confirmed_at', '<', $until)
                ->selectRaw('DATE(rv.confirmed_at) as day, seat.sector_id, COUNT(*) as tickets, SUM(item.price_cents) as cents')
                ->groupBy('day', 'seat.sector_id')->get();

            DB::table('event_sales_daily')->where('event_id', $eventId)->where('date', '>=', $from->toDateString())->where('date', '<', $until->toDateString())->delete();
            DB::table('event_sector_sales_daily')->where('event_id', $eventId)->where('date', '>=', $from->toDateString())->where('date', '<', $until->toDateString())->delete();

            $daily = [];

            foreach ($sold as $row) {
                $daily[$row->day] = ['event_id' => $eventId, 'date' => $row->day, 'tickets_sold' => (int) $row->tickets, 'reservations_confirmed' => (int) $row->reservations, 'gross_cents' => (int) $row->cents,
                    'cancelled_reservations' => 0, 'cancelled_tickets' => 0, 'cancelled_cents' => 0, 'updated_at' => $now];
            }

            foreach ($cancelled as $row) {
                $daily[$row->day] ??= ['event_id' => $eventId, 'date' => $row->day, 'tickets_sold' => 0, 'reservations_confirmed' => 0, 'gross_cents' => 0, 'updated_at' => $now];
                $daily[$row->day] = [...$daily[$row->day], 'cancelled_reservations' => (int) $row->reservations, 'cancelled_tickets' => (int) $row->tickets, 'cancelled_cents' => (int) $row->cents];
            }

            foreach (array_chunk(array_values($daily), 500) as $chunk) {
                DB::table('event_sales_daily')->insert($chunk);
            }

            $sectorRows = $bySector->map(fn (object $row): array => [
                'event_id' => $eventId, 'date' => $row->day, 'sector_id' => (int) $row->sector_id, 'tickets_sold' => (int) $row->tickets, 'gross_cents' => (int) $row->cents,
            ])->all();

            foreach (array_chunk($sectorRows, 500) as $chunk) {
                DB::table('event_sector_sales_daily')->insert($chunk);
            }
        });
    }
}

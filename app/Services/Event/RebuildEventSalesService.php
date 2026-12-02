<?php

namespace App\Services\Event;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RebuildEventSalesService
{
    /** Dias recalculados por transação: limita o tamanho de cada uma em eventos com muita história. */
    private const WINDOW_DAYS = 31;

    public function __construct(private readonly RecountEventSalesService $recount) {}

    /**
     * Reconstrói o resumo de vendas da história inteira de um evento (ou de todos). A conciliação só recalcula o que
     * mudou desde a última execução, então isto serve para o que já existia antes do relatório e para reparar
     * qualquer divergência.
     *
     * @return int quantidade de eventos reconstruídos
     */
    public function execute(?int $eventId = null): int
    {
        $rebuilt = 0;

        $ranges = DB::table('reservations')
            ->whereNotNull('confirmed_at')
            ->when($eventId !== null, fn ($query) => $query->where('event_id', $eventId))
            ->groupBy('event_id')
            ->selectRaw('event_id, MIN(DATE(LEAST(confirmed_at, COALESCE(cancelled_at, confirmed_at)))) as first_day, MAX(DATE(GREATEST(confirmed_at, COALESCE(cancelled_at, confirmed_at)))) as last_day')
            ->get();

        foreach ($ranges as $range) {
            $day = Carbon::parse($range->first_day);
            $last = Carbon::parse($range->last_day);

            while ($day->lte($last)) {
                $windowEnd = $day->copy()->addDays(self::WINDOW_DAYS - 1)->min($last);
                $this->recount->execute((int) $range->event_id, $day->toDateString(), $windowEnd->toDateString());
                $day = $windowEnd->copy()->addDay();
            }

            $rebuilt++;
        }

        return $rebuilt;
    }
}

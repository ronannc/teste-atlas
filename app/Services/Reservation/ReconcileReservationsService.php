<?php

namespace App\Services\Reservation;

use App\Models\CustomerStats;
use App\Models\EventStats;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\StatsReconciliation;
use App\Services\Event\RecountEventSalesService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ReconcileReservationsService
{
    private const CHUNK = 1000;

    public function __construct(private readonly RecountEventSalesService $recountSales) {}

    /** Folga na marca d'água: cobre transações que gravaram a reserva um pouco antes e confirmaram um pouco depois. */
    private const MARGIN_SECONDS = 60;

    /** Quanto tempo guardar o histórico das execuções. */
    private const KEEP_RUNS_DAYS = 7;

    /**
     * Conciliação das reservas. É só limpeza e relatório: a disponibilidade dos assentos NÃO depende dela
     * (é decidida pela data, na hora da consulta), então atrasar ou falhar não deixa nada incorreto além dos
     * indicadores.
     *
     * 1. Apaga os itens das reservas vencidas e não confirmadas. O cabeçalho da reserva continua.
     * 2. Recalcula os indicadores (reservas, confirmadas, canceladas, expiradas) dos eventos e clientes afetados
     *    desde a última execução concluída. Recalcula pelas datas, em vez de somar: é idempotente e se corrige
     *    sozinha se uma execução falhar no meio. Uma reserva que apenas VENCEU não muda nenhuma linha, então
     *    também entram os eventos e clientes de reservas cujo `expires_at` caiu na janela desde a última execução.
     * 3. Recalcula o resumo de vendas (relatório do evento) só nos DIAS que mudaram: do dia da confirmação ao do
     *    cancelamento das reservas alteradas desde a última execução.
     *
     * Só UMA execução por vez (lock no cache): é a única escritora dos indicadores, o que evita a linha quente
     * de contador na hora da disputa e qualquer corrida entre conciliações.
     *
     * @return array{skipped: bool, items_released: int, events: int, customers: int}
     */
    public function execute(): array
    {
        $lock = Cache::lock('reservations:reconcile', 600);

        if (! $lock->get()) {
            return ['skipped' => true, 'items_released' => 0, 'events' => 0, 'customers' => 0];
        }

        try {
            return $this->reconcile();
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{skipped: bool, items_released: int, events: int, customers: int}
     */
    private function reconcile(): array
    {
        $now = Carbon::now();

        $since = StatsReconciliation::query()->whereNotNull('finished_at')->max('started_at');
        $since = $since === null ? null : Carbon::parse($since)->subSeconds(self::MARGIN_SECONDS);

        $run = new StatsReconciliation;
        $run->forceFill(['started_at' => $now])->save();

        $released = $this->releaseExpiredItems($now);
        [$eventIds, $userIds] = $this->affectedEntities($since, $now);

        $this->recountEvents($eventIds, $now);
        $this->recountCustomers($userIds, $now);
        $this->recountSales($since);

        $run->forceFill(['finished_at' => Carbon::now()])->save();
        StatsReconciliation::query()->where('started_at', '<', $now->copy()->subDays(self::KEEP_RUNS_DAYS))->delete();

        return ['skipped' => false, 'items_released' => $released, 'events' => count($eventIds), 'customers' => count($userIds)];
    }

    /**
     * Apaga, em lotes, os itens de reservas vencidas e não confirmadas. A condição é reavaliada pelo DELETE (dado
     * atual), então uma confirmação que acabe de ser gravada nunca perde o item. Apagar pela chave primária evita
     * travar intervalos de índice (mesma razão do `StoreReservationService`).
     *
     * `chunkById` pagina pelo "id maior que o último visto", então o laço sempre avança e termina, mesmo quando o
     * DELETE pula um item que acabou de ser confirmado.
     */
    private function releaseExpiredItems(Carbon $now): int
    {
        $released = 0;

        ReservationItem::query()
            ->join('reservations as rv', 'rv.id', '=', 'reservation_items.reservation_id')
            ->whereNull('rv.confirmed_at')
            ->where('rv.expires_at', '<=', $now)
            ->select('reservation_items.id')
            ->chunkById(self::CHUNK, function ($items) use (&$released, $now): void {
                $released += ReservationItem::query()
                    ->whereKey($items->pluck('id')->all())
                    ->whereIn('reservation_id', Reservation::query()->select('id')->whereNull('confirmed_at')->where('expires_at', '<=', $now))
                    ->delete();
            }, 'reservation_items.id', 'id');

        return $released;
    }

    /**
     * Eventos e clientes com reserva alterada (`updated_at`) ou recém-vencida (`expires_at` na janela) desde a
     * última execução concluída. Na primeira execução, todos.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private function affectedEntities(?Carbon $since, Carbon $now): array
    {
        $eventIds = [];
        $userIds = [];

        Reservation::query()
            ->when($since !== null, fn ($query) => $query->where(fn ($query) => $query
                ->where('updated_at', '>=', $since)
                ->orWhere(fn ($query) => $query->whereNull('confirmed_at')->whereBetween('expires_at', [$since, $now]))))
            ->select('event_id', 'user_id')
            ->distinct()
            ->orderBy('event_id')
            ->orderBy('user_id')
            ->chunk(self::CHUNK, function ($rows) use (&$eventIds, &$userIds): void {
                foreach ($rows as $row) {
                    $eventIds[(int) $row->event_id] = true;
                    $userIds[(int) $row->user_id] = true;
                }
            });

        return [array_keys($eventIds), array_keys($userIds)];
    }

    /**
     * Para cada evento com reserva confirmada alterada desde a última execução, recalcula o resumo de vendas do
     * primeiro ao último dia afetado (o dia da confirmação e, se houve cancelamento, o dia dele). Na primeira
     * execução, a história inteira.
     */
    private function recountSales(?Carbon $since): void
    {
        $ranges = DB::table('reservations')
            ->whereNotNull('confirmed_at')
            ->when($since !== null, fn ($query) => $query->where('updated_at', '>=', $since))
            ->groupBy('event_id')
            ->selectRaw('event_id, MIN(DATE(LEAST(confirmed_at, COALESCE(cancelled_at, confirmed_at)))) as first_day, MAX(DATE(GREATEST(confirmed_at, COALESCE(cancelled_at, confirmed_at)))) as last_day')
            ->get();

        foreach ($ranges as $range) {
            $this->recountSales->execute((int) $range->event_id, $range->first_day, $range->last_day);
        }
    }

    /**
     * @param  list<int>  $eventIds
     */
    private function recountEvents(array $eventIds, Carbon $now): void
    {
        $this->recount('event_id', $eventIds, $now, fn (array $rows) => EventStats::query()->upsert(
            $rows, ['event_id'], ['reservations_count', 'confirmed_count', 'cancelled_count', 'expired_count', 'updated_at'],
        ));
    }

    /**
     * @param  list<int>  $userIds
     */
    private function recountCustomers(array $userIds, Carbon $now): void
    {
        $this->recount('user_id', $userIds, $now, fn (array $rows) => CustomerStats::query()->upsert(
            $rows, ['user_id'], ['reservations_count', 'confirmed_count', 'cancelled_count', 'expired_count', 'updated_at'],
        ));
    }

    /**
     * @param  list<int>  $ids
     * @param  callable(list<array<string, mixed>>): mixed  $upsert
     */
    private function recount(string $column, array $ids, Carbon $now, callable $upsert): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = Reservation::query()
                ->whereIn($column, $chunk)
                ->groupBy($column)
                ->selectRaw(
                    "{$column} as entity_id,
                     COUNT(*) as reservations_count,
                     COALESCE(SUM(confirmed_at IS NOT NULL), 0) as confirmed_count,
                     COALESCE(SUM(cancelled_at IS NOT NULL), 0) as cancelled_count,
                     COALESCE(SUM(confirmed_at IS NULL AND expires_at <= ?), 0) as expired_count",
                    [$now],
                )
                ->toBase()
                ->get()
                ->map(fn ($row) => [
                    $column => (int) $row->entity_id,
                    'reservations_count' => (int) $row->reservations_count,
                    'confirmed_count' => (int) $row->confirmed_count,
                    'cancelled_count' => (int) $row->cancelled_count,
                    'expired_count' => (int) $row->expired_count,
                    'updated_at' => $now,
                ])
                ->all();

            if ($rows !== []) {
                $upsert($rows);
            }
        }
    }
}

<?php

namespace App\Services\LoadTest;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class RunLoadTestService
{
    /**
     * Dispara todas as reservas ao mesmo tempo e confere o resultado no banco.
     *
     * @param  array{event_id: int, seat_ids: list<int>, buyers: list<array{id: int, token: string}>}  $scenario
     * @return array{
     *     requests: int,
     *     seats: int,
     *     seats_per_order: int,
     *     elapsed_ms: int,
     *     statuses: array<string, int>,
     *     contended: int,
     *     latency_ms: array{min: int, p50: int, p95: int, max: int},
     *     seats_taken: int,
     *     seats_taken_expected: int|null,
     *     violations: list<string>,
     * }
     */
    public function execute(array $scenario, string $baseUrl, int $seatsPerOrder): array
    {
        $url = rtrim($baseUrl, '/').'/api/v1/events/'.$scenario['event_id'].'/reservations';

        $requested = [];

        foreach ($scenario['buyers'] as $index => $buyer) {
            $requested[$index] = collect($scenario['seat_ids'])->shuffle()->take($seatsPerOrder)->sort()->values()->all();
        }

        $startedAt = microtime(true);

        $responses = Http::pool(function (Pool $pool) use ($scenario, $requested, $url) {
            $calls = [];

            foreach ($scenario['buyers'] as $index => $buyer) {
                $calls[] = $pool->as((string) $index)
                    ->withToken($buyer['token'])
                    ->acceptJson()
                    ->timeout(60)
                    ->post($url, ['seat_ids' => $requested[$index]]);
            }

            return $calls;
        });

        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        $statuses = [];
        $latencies = [];
        $succeeded = [];
        $contended = 0;

        foreach ($scenario['buyers'] as $index => $buyer) {
            $response = $responses[(string) $index] ?? null;

            if (! $response instanceof Response) {
                $statuses['erro de conexão'] = ($statuses['erro de conexão'] ?? 0) + 1;

                continue;
            }

            $statuses[(string) $response->status()] = ($statuses[(string) $response->status()] ?? 0) + 1;
            $latencies[] = (int) round(($response->handlerStats()['total_time'] ?? 0) * 1000);

            // 409 por espera de lock esgotada ou deadlock (e não por assento já ocupado): seguro, mas é venda perdida.
            if ($response->status() === 409 && str_contains((string) $response->json('message'), 'disputados agora')) {
                $contended++;
            }

            if ($response->status() === 201) {
                $succeeded[$index] = $buyer['id'];
            }
        }

        ksort($statuses);

        return [
            'requests' => count($scenario['buyers']),
            'seats' => count($scenario['seat_ids']),
            'seats_per_order' => $seatsPerOrder,
            'elapsed_ms' => $elapsedMs,
            'statuses' => $statuses,
            'contended' => $contended,
            'latency_ms' => $this->percentiles($latencies),
            ...$this->verify($scenario, $requested, $succeeded, $statuses),
        ];
    }

    /**
     * Confere o banco contra as respostas. Qualquer item de `violations` é falha de verdade.
     *
     * @param  array{event_id: int, seat_ids: list<int>, buyers: list<array{id: int, token: string}>}  $scenario
     * @param  array<int, list<int>>  $requested  assentos pedidos por índice de comprador
     * @param  array<int, int>  $succeeded  índice => id do comprador que recebeu 201
     * @param  array<string, int>  $statuses
     * @return array{seats_taken: int, seats_taken_expected: int|null, violations: list<string>}
     */
    private function verify(array $scenario, array $requested, array $succeeded, array $statuses): array
    {
        $violations = [];

        foreach ($statuses as $status => $count) {
            // O PHP converte chaves numéricas em int, por isso o cast.
            if ((string) $status !== '201' && (string) $status !== '409') {
                $violations[] = "{$count} resposta(s) {$status}: só 201 e 409 são esperados.";
            }
        }

        // 1. Pelas respostas: nenhum assento pode constar em dois pedidos que deram 201.
        $claims = [];

        foreach (array_keys($succeeded) as $index) {
            foreach ($requested[$index] as $seatId) {
                $claims[$seatId][] = $index;
            }
        }

        foreach ($claims as $seatId => $owners) {
            if (count($owners) > 1) {
                $violations[] = "Assento {$seatId} confirmado como reservado para ".count($owners).' compradores.';
            }
        }

        // 2. Pelo banco: um assento só pode ter um item de reserva.
        $items = DB::table('reservation_items')
            ->join('reservations', 'reservations.id', '=', 'reservation_items.reservation_id')
            ->where('reservations.event_id', $scenario['event_id'])
            ->get(['reservation_items.seat_id', 'reservations.user_id']);

        foreach ($items->groupBy('seat_id') as $seatId => $rows) {
            if ($rows->count() > 1) {
                $violations[] = "Assento {$seatId} tem {$rows->count()} itens de reserva no banco.";
            }
        }

        // 3. O banco tem de bater com as respostas: quem recebeu 201 tem exatamente os assentos pedidos, e quem
        //    não recebeu não tem nada.
        $heldByBuyer = $items->groupBy('user_id')->map(fn ($rows) => $rows->pluck('seat_id')->map(fn ($id) => (int) $id)->sort()->values()->all());

        foreach ($scenario['buyers'] as $index => $buyer) {
            $held = $heldByBuyer->get($buyer['id'], []);

            if (isset($succeeded[$index])) {
                if ($held !== $requested[$index]) {
                    $violations[] = "Comprador {$buyer['id']} recebeu 201, mas o banco não tem os assentos pedidos.";
                }
            } elseif ($held !== []) {
                $violations[] = "Comprador {$buyer['id']} não recebeu 201, mas tem assentos no banco.";
            }
        }

        $reservationCount = DB::table('reservations')->where('event_id', $scenario['event_id'])->count();

        if ($reservationCount !== count($succeeded)) {
            $violations[] = "O banco tem {$reservationCount} reservas e as respostas 201 foram ".count($succeeded).'.';
        }

        // Com 1 assento por pedido a conta é exata: todo assento pedido por alguém tem de ficar ocupado (os que
        // ninguém sorteou ficam livres). Com mais de 1, depende de quem escolheu o quê.
        $expected = count($requested[0] ?? []) === 1 ? count(array_unique(array_merge(...$requested))) : null;

        return [
            'seats_taken' => $items->count(),
            'seats_taken_expected' => $expected,
            'violations' => $violations,
        ];
    }

    /**
     * @param  list<int>  $values
     * @return array{min: int, p50: int, p95: int, max: int}
     */
    private function percentiles(array $values): array
    {
        if ($values === []) {
            return ['min' => 0, 'p50' => 0, 'p95' => 0, 'max' => 0];
        }

        sort($values);
        $at = fn (float $p): int => $values[(int) min(count($values) - 1, floor($p * count($values)))];

        return ['min' => $values[0], 'p50' => $at(0.5), 'p95' => $at(0.95), 'max' => $values[count($values) - 1]];
    }
}

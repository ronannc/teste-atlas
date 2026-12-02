<?php

namespace App\Console\Commands;

use App\Services\LoadTest\CleanupLoadTestService;
use App\Services\LoadTest\PrepareLoadTestService;
use App\Services\LoadTest\RunLoadTestService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('load:reserve-seats {--buyers=60 : Compradores concorrentes} {--seats=10 : Assentos disputados} {--seats-per-order=1 : Assentos por pedido} {--url=http://nginx : Endereço da API (rede interna do Docker)} {--keep : Mantém os dados criados para inspeção}')]
#[Description('Teste de carga: compradores disputam os mesmos assentos assim que a venda abre e o banco é conferido ao final')]
class LoadReserveSeatsCommand extends Command
{
    private const MAX_SEATS = 10000;

    public function handle(PrepareLoadTestService $prepare, RunLoadTestService $run, CleanupLoadTestService $cleanup): int
    {
        $buyers = (int) $this->option('buyers');
        $seats = (int) $this->option('seats');
        $perOrder = (int) $this->option('seats-per-order');

        if ($buyers < 1 || $seats < 1 || $seats > self::MAX_SEATS || $perOrder < 1 || $perOrder > $seats) {
            $this->components->error('Use --buyers >= 1, --seats entre 1 e '.self::MAX_SEATS.' e --seats-per-order entre 1 e --seats.');

            return self::INVALID;
        }

        $this->components->info("Preparando o cenário: {$buyers} compradores, {$seats} assentos, {$perOrder} por pedido.");
        $scenario = $prepare->execute($buyers, $seats);

        try {
            $this->components->info("Disparando {$buyers} reservas ao mesmo tempo em ".$this->option('url').' ...');
            $result = $run->execute($scenario, (string) $this->option('url'), $perOrder);
        } finally {
            if ($this->option('keep')) {
                $this->components->warn("Dados mantidos (evento {$scenario['event_id']}).");
            } else {
                $cleanup->execute($scenario['event_id'], [$scenario['organizer_id'], ...array_column($scenario['buyers'], 'id')]);
            }
        }

        $this->report($result);

        return $result['violations'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function report(array $result): void
    {
        $this->newLine();
        $this->table(['Métrica', 'Valor'], [
            ['Requisições concorrentes', $result['requests']],
            ['Assentos disputados', $result['seats']],
            ['Assentos por pedido', $result['seats_per_order']],
            ['Tempo total', $result['elapsed_ms'].' ms'],
            ...array_map(fn (string|int $status, int $count) => ["Respostas {$status}", $count], array_keys($result['statuses']), $result['statuses']),
            ['  das quais por disputa de lock', $result['contended']],
            ['Latência mín / p50 / p95 / máx', implode(' / ', $result['latency_ms']).' ms'],
            ['Assentos ocupados no banco', $result['seats_taken'].($result['seats_taken_expected'] !== null ? " (esperado: {$result['seats_taken_expected']})" : '')],
        ]);

        if ($result['seats_taken_expected'] !== null && $result['seats_taken'] < $result['seats_taken_expected']) {
            $this->components->warn('Algum assento pedido ficou livre: houve 409 por disputa de lock (veja a linha acima) em vez de assento ocupado. É seguro (ninguém ficou com assento em dobro), mas é venda perdida.');
        }

        if ($result['violations'] === []) {
            $this->components->info('OK: nenhum assento foi reservado para duas pessoas, e o banco bate com as respostas.');

            return;
        }

        foreach ($result['violations'] as $violation) {
            $this->components->error($violation);
        }
    }
}

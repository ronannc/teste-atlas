<?php

namespace App\Console\Commands;

use App\Services\Event\RebuildEventSalesService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sales:rebuild {--event= : Id de um evento (sem ele, todos)}')]
#[Description('Reconstrói o resumo de vendas (relatório) a partir da história das reservas')]
class RebuildEventSalesCommand extends Command
{
    public function handle(RebuildEventSalesService $rebuild): int
    {
        $eventId = $this->option('event') === null ? null : (int) $this->option('event');

        $this->components->info($rebuild->execute($eventId).' evento(s) reconstruído(s).');

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\Ticket\PurgePastEventTicketsService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tickets:purge-past-events')]
#[Description('Apaga os ingressos (e o CPF deles) de eventos que já aconteceram; a reserva confirmada fica')]
class PurgePastEventTicketsCommand extends Command
{
    public function handle(PurgePastEventTicketsService $purge): int
    {
        $this->components->info("Ingressos apagados: {$purge->execute()}.");

        return self::SUCCESS;
    }
}

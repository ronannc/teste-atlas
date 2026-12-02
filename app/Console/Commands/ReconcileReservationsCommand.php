<?php

namespace App\Console\Commands;

use App\Services\Reservation\ReconcileReservationsService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('reservations:reconcile')]
#[Description('Apaga os itens das reservas vencidas e recalcula os indicadores de reservas dos eventos e clientes')]
class ReconcileReservationsCommand extends Command
{
    public function handle(ReconcileReservationsService $reconcile): int
    {
        $result = $reconcile->execute();

        if ($result['skipped']) {
            $this->components->warn('Já existe uma conciliação em andamento: nada a fazer.');

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            'Conciliação concluída: %d itens liberados, %d eventos e %d clientes recalculados.',
            $result['items_released'], $result['events'], $result['customers'],
        ));

        return self::SUCCESS;
    }
}

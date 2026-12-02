<?php

namespace App\Console\Commands;

use App\Services\Notification\DispatchPendingNotificationsService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('notifications:dispatch-pending')]
#[Description('Redespacha o envio das notificações pendentes e atrasadas (despacho que se perdeu)')]
class DispatchPendingNotificationsCommand extends Command
{
    public function handle(DispatchPendingNotificationsService $sweep): int
    {
        $this->components->info("Notificações redespachadas: {$sweep->execute()}.");

        return self::SUCCESS;
    }
}

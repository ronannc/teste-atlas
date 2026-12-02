<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Services\Notification\RetryNotificationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('notifications:retry-failed {--id= : Reenvia só esta notificação}')]
#[Description('Reenvia as notificações que esgotaram as tentativas (volta para pendente e despacha o envio)')]
class RetryFailedNotificationsCommand extends Command
{
    public function handle(RetryNotificationService $retry): int
    {
        $failed = Notification::query()
            ->where('status', Notification::FAILED)
            ->when($this->option('id'), fn ($query, $id) => $query->whereKey($id))
            ->orderBy('id')
            ->get();

        foreach ($failed as $notification) {
            $retry->execute($notification);
        }

        $this->components->info("Notificações reenviadas: {$failed->count()}.");

        return self::SUCCESS;
    }
}

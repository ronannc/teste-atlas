<?php

namespace App\Http\Controllers;

use App\Enums\NotificationType;
use App\Http\Requests\SendNotificationRequest;
use App\Mail\PurchaseCancelledMail;
use App\Mail\TicketIssuedMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class NotificationController extends Controller
{
    /**
     * Envia um e-mail de notificação (síncrono).
     *
     * O provedor não conhece o comprador: recebe só o destinatário, o tipo e as
     * variáveis do e-mail. É instável de propósito (ver `config/chaos.php`): pode
     * demorar, responder 500/503 sem enviar ou enviar o mesmo e-mail duas vezes.
     * O header `Idempotency-Key` serve só para correlação nos logs; o provedor
     * não deduplica.
     *
     * @response array{message: string, copies: int}
     */
    public function store(SendNotificationRequest $request): JsonResponse
    {
        $to = $request->validated('to');
        $type = $request->notificationType();
        $data = $request->validated('data');

        $copies = $request->attributes->get('duplicate_delivery') ? 2 : 1;

        for ($copy = 0; $copy < $copies; $copy++) {
            Mail::to($to)->send($this->mailFor($type, $data));
        }

        Log::info('Notificação enviada', [
            'type' => $type->value,
            'to' => $this->mask($to),
            'copies' => $copies,
            'idempotency_key' => $request->header('Idempotency-Key'),
        ]);

        return response()->json(['message' => 'Notificação enviada.', 'copies' => $copies]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function mailFor(NotificationType $type, array $data): Mailable
    {
        return match ($type) {
            NotificationType::TicketIssued => new TicketIssuedMail($data),
            NotificationType::PurchaseCancelled => new PurchaseCancelledMail($data),
        };
    }

    private function mask(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2);

        return substr($local, 0, 1).'***@'.$domain;
    }
}

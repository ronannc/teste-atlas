<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ReservationResource;
use App\Models\Reservation;
use App\Services\Reservation\ConfirmReservationService;

class PaymentWebhookController extends Controller
{
    /**
     * Confirmar reserva (webhook de pagamento)
     *
     * Simula o webhook de um provedor de pagamento. **Autenticação própria**: cabeçalho
     * `Authorization: Bearer <PAYMENT_WEBHOOK_TOKEN>` (o token do `.env`), ou o token de login de um admin.
     * O token do webhook é uma simplificação: num sistema real seria gerado e guardado em banco, ou o
     * webhook seria assinado (HMAC do corpo com timestamp).
     *
     * Confirma a reserva e emite **um ingresso por assento** (com a cópia própria do CPF do comprador). É
     * **idempotente**: repetir o webhook devolve o mesmo resultado, sem criar outros ingressos. Responde 409
     * se a reserva venceu antes da confirmação ou foi cancelada.
     */
    public function confirm(Reservation $reservation, ConfirmReservationService $service): ReservationResource
    {
        return ReservationResource::make($service->execute($reservation));
    }
}

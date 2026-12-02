<?php

namespace App\Services\Reservation;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\ConflictException;
use App\Models\Notification;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Notification\NotificationDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ConfirmReservationService
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    /**
     * Confirma a reserva (pagamento simulado) e emite um ingresso por assento, na mesma transação.
     *
     * É idempotente: confirmar de novo uma reserva já confirmada devolve o mesmo resultado e não cria
     * outros ingressos (além disso, `UNIQUE(reservation_id, seat_id)` impede o duplicado no banco).
     *
     * Cria também a notificação ao comprador (outbox, na mesma transação) e despacha o job de envio depois do commit.
     *
     * Contra a corrida com quem reserva um assento de reserva vencida: a linha da reserva é travada, o
     * prazo é conferido DEPOIS do lock e os itens são contados. Quem libera um item vencido reavalia a
     * condição no próprio DELETE, então espera esta transação e não apaga o item de uma compra confirmada.
     *
     * @throws ConflictException reserva cancelada, vencida ou sem os assentos
     * @throws BusinessRuleException comprador sem CPF
     */
    public function execute(Reservation $reservation): Reservation
    {
        $notification = DB::transaction(function () use ($reservation): ?Notification {
            $locked = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->cancelled_at !== null) {
                throw new ConflictException('Esta reserva foi cancelada.');
            }

            if ($locked->confirmed_at !== null) {
                return null;
            }

            // O instante é tomado depois do lock: quem esperou outra transação não confirma com um relógio velho.
            $now = Carbon::now();

            if ($locked->expires_at->lte($now)) {
                throw new ConflictException('A reserva venceu antes da confirmação do pagamento.');
            }

            $items = ReservationItem::query()->where('reservation_id', $locked->getKey())->get();

            if ($items->count() !== $locked->seat_count) {
                throw new ConflictException('Os assentos desta reserva não estão mais disponíveis.');
            }

            $buyer = User::withTrashed()->findOrFail($locked->user_id);

            if (! $buyer->hasCpf()) {
                throw new BusinessRuleException('O comprador não tem CPF cadastrado.');
            }

            $cpf = (string) $buyer->cpf;

            // Um ingresso por assento, com a cópia própria do CPF (criptografada pelo cast do model).
            Ticket::query()->insert($items->map(function (ReservationItem $item) use ($locked, $buyer, $cpf, $now): array {
                $ticket = new Ticket;
                $ticket->forceFill([
                    'reservation_id' => $locked->getKey(),
                    'event_id' => $locked->event_id,
                    'seat_id' => $item->seat_id,
                    'user_id' => $buyer->getKey(),
                    'price_cents' => $item->price_cents,
                    'code' => Ticket::newCode(),
                    'created_at' => $now->toDateTimeString(),
                ]);
                $ticket->setCpf($cpf);

                return $ticket->getAttributes();
            })->all());

            $locked->forceFill(['confirmed_at' => $now])->save();

            // Outbox: a notificação nasce na MESMA transação dos ingressos. Ou a compra confirmada e a notificação
            // existem juntas, ou nenhuma existe. O envio é feito por um job, depois do commit.
            $notification = Notification::newFor($locked);
            $notification->save();

            return $notification;
        });

        if ($notification !== null) {
            $this->dispatch($notification);
        }

        return $reservation->refresh()->load('items.seat.sector', 'tickets.seat.sector');
    }

    /**
     * Despacha o envio depois do commit. Se a fila estiver fora, a confirmação NÃO falha: a notificação continua
     * `pending` na tabela e a varredura a despacha depois.
     */
    private function dispatch(Notification $notification): void
    {
        try {
            $this->dispatcher->dispatch($notification);
        } catch (Throwable $e) {
            Log::warning('Não foi possível despachar a notificação; a varredura vai retomá-la', [
                'notification' => $notification->uuid,
                'exception' => $e::class,
            ]);
        }
    }
}

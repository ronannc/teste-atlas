<?php

namespace App\Services\Reservation;

use App\Enums\RoleName;
use App\Exceptions\BusinessRuleException;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CancelReservationService
{
    /**
     * Cancela uma compra confirmada: invalida (apaga) os ingressos e libera os assentos (apaga os itens), no
     * mesmo instante. O cabeçalho da reserva continua, com `cancelled_at`, para os relatórios.
     *
     * O cliente só cancela até `starts_at` menos `reservations.cancellation_deadline_days` dias (em múltiplos de
     * 24 horas). O admin cancela a qualquer momento.
     *
     * Os itens e os ingressos são apagados pela chave primária, depois de achados com uma leitura comum: um
     * `DELETE ... WHERE reservation_id = ?` travaria o intervalo do índice e poderia bloquear reservas novas.
     *
     * @throws BusinessRuleException reserva não confirmada, já cancelada ou fora do prazo
     */
    public function execute(Reservation $reservation, User $actor): Reservation
    {
        DB::transaction(function () use ($reservation, $actor): void {
            $locked = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->cancelled_at !== null) {
                throw new BusinessRuleException('Esta compra já foi cancelada.');
            }

            if ($locked->confirmed_at === null) {
                throw new BusinessRuleException('Só uma compra confirmada pode ser cancelada.');
            }

            $now = Carbon::now();

            if (! $actor->hasRole(RoleName::Admin) && $now->gt($this->deadline($locked))) {
                throw new BusinessRuleException('O prazo para cancelar esta compra terminou.');
            }

            Ticket::query()->whereKey(Ticket::query()->where('reservation_id', $locked->getKey())->pluck('id')->all())->delete();
            ReservationItem::query()->whereKey(ReservationItem::query()->where('reservation_id', $locked->getKey())->pluck('id')->all())->delete();

            $locked->forceFill(['cancelled_at' => $now])->save();
        });

        return $reservation->refresh()->load('items.seat.sector', 'tickets.seat.sector');
    }

    /** Último instante em que o cliente ainda pode cancelar. */
    private function deadline(Reservation $reservation): Carbon
    {
        return $reservation->event->starts_at->copy()->subDays((int) config('reservations.cancellation_deadline_days'));
    }
}

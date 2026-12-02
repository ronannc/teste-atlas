<?php

namespace App\Services\Reservation;

use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReleasePendingReservationsService
{
    /**
     * Encerra as reservas ainda NÃO confirmadas (e dentro do prazo) do comprador, usado quando ele é removido:
     * apaga os itens (os assentos eram só segurados, voltam a ficar livres) e vence o prazo (`expires_at` = agora),
     * então elas passam a contar como expiradas na conciliação.
     *
     * Compra confirmada NUNCA é tocada: o assento continua vendido e o ingresso continua válido.
     *
     * As linhas das reservas são travadas pela chave primária e a condição é conferida de novo com o lock: uma
     * confirmação que chegue ao mesmo tempo ou vence (e então nada é apagado) ou espera e é recusada com 409.
     */
    public function execute(User $buyer): void
    {
        DB::transaction(function () use ($buyer): void {
            $now = Carbon::now();

            $candidateIds = Reservation::query()
                ->where('user_id', $buyer->getKey())
                ->whereNull('confirmed_at')
                ->whereNull('cancelled_at')
                ->where('expires_at', '>', $now)
                ->pluck('id')
                ->all();

            if ($candidateIds === []) {
                return;
            }

            $lockedIds = Reservation::query()
                ->whereKey($candidateIds)
                ->whereNull('confirmed_at')
                ->where('expires_at', '>', $now)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if ($lockedIds === []) {
                return;
            }

            Reservation::query()->whereKey($lockedIds)->update(['expires_at' => $now]);

            ReservationItem::query()
                ->whereKey(ReservationItem::query()->whereIn('reservation_id', $lockedIds)->pluck('id')->all())
                ->delete();
        });
    }
}

<?php

namespace App\Services\Reservation;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\SeatUnavailableException;
use App\Models\Event;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StoreReservationService
{
    /**
     * Reserva um ou mais assentos para o comprador. É tudo ou nada.
     *
     * Como o mesmo assento nunca é reservado por duas pessoas (três camadas, nesta ordem):
     *
     * 1. LOCK: trava as linhas de `seats` pedidas (`FOR UPDATE`), sempre em ordem crescente de id, para
     *    pedidos com vários assentos não entrarem em deadlock. Quem perde espera o vencedor terminar.
     * 2. CHECAGEM no dado: já com o lock, apaga os itens de reservas vencidas e não confirmadas desses
     *    assentos e confere se ainda sobrou algum item. A leitura que decide NÃO é travante de propósito
     *    (um `FOR UPDATE` sobre uma chave inexistente faria o InnoDB travar o intervalo da chave única e
     *    pedidos de assentos diferentes entrariam em deadlock). Ela é segura porque o snapshot da
     *    transação só nasce depois do lock, então enxerga tudo o que o vencedor anterior já confirmou.
     * 3. UNIQUE(seat_id) em `reservation_items`: a rede de segurança, no banco. Se qualquer caminho passar
     *    pelas camadas acima, a violação vira 409.
     *
     * @param  list<int>  $seatIds
     *
     * @throws BusinessRuleException sem CPF, ou venda fora da janela
     * @throws ValidationException assento que não é do evento
     * @throws SeatUnavailableException assento ocupado
     */
    public function execute(User $buyer, Event $event, array $seatIds): Reservation
    {
        if (! $buyer->hasCpf()) {
            throw new BusinessRuleException('Para reservar, complete o seu cadastro informando o CPF.');
        }

        $this->ensureSalesAreOpen($event);

        // Em ordem crescente (a ordem do lock) e sem repetição. `sort()` já reindexa a lista.
        $ids = array_unique(array_map(intval(...), $seatIds));
        sort($ids);

        $this->ensureSeatsBelongToEvent($event, $ids);

        try {
            // `attempts: 3` repete a transação inteira se o MySQL a abortar por deadlock ou por espera de lock
            // esgotada (o Laravel trata os dois como erro de concorrência). A espera de cada tentativa vem de
            // `DB_LOCK_WAIT_TIMEOUT` (config/database.php), então o pior caso é cerca de 3 x essa espera.
            $reservation = DB::transaction(fn () => $this->reserve($buyer, $event, $ids), attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw new SeatUnavailableException($this->occupiedAmong($ids));
        } catch (DeadlockException|QueryException $e) {
            // Sem tentativas sobrando (deadlock 1213 ou espera de lock 1205), ou transação aninhada, em que o
            // Laravel não repete e lança DeadlockException: outra pessoa está nesses assentos agora.
            if ($e instanceof DeadlockException || in_array($e->errorInfo[1] ?? null, [1205, 1213], true)) {
                throw new SeatUnavailableException($ids, 'Estes assentos estão sendo disputados agora. Tente novamente.');
            }

            throw $e;
        }

        return $reservation->load('items.seat.sector');
    }

    /**
     * @param  list<int>  $ids
     */
    private function reserve(User $buyer, Event $event, array $ids): Reservation
    {
        $now = Carbon::now();

        // 1. Lock, em ordem de id. Só `seats`: travar o setor faria todo mundo do mesmo setor se esperar.
        $seats = Seat::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'sector_id']);

        // 2. Libera quem está com reserva vencida e não confirmada, e confere o que sobrou.
        //
        // NÃO troque estes dois passos (SELECT e depois DELETE) por um único `DELETE ... WHERE seat_id IN (...)`,
        // com ou sem JOIN. Medido no MySQL: no REPEATABLE READ, um DELETE por chave única que não existe trava o
        // intervalo (gap) do índice, e dois pedidos de assentos livres diferentes ficam esperando um o gap do
        // outro no INSERT (deadlock, erro 1205). Como quase todo assento pedido está livre, seria o caso comum.
        // O SELECT comum não trava nada, e o DELETE por chave primária só trava as linhas que existem.
        // O JOIN dentro de um DELETE ainda tomaria lock compartilhado nas linhas de `reservations`.
        $expiredItemIds = ReservationItem::query()
            ->join('reservations as rv', 'rv.id', '=', 'reservation_items.reservation_id')
            ->whereIn('reservation_items.seat_id', $ids)
            ->whereNull('rv.confirmed_at')
            ->where('rv.expires_at', '<=', $now)
            ->pluck('reservation_items.id');

        if ($expiredItemIds->isNotEmpty()) {
            // A condição é reavaliada pelo DELETE (leitura do dado atual): se uma confirmação acabar de ser
            // gravada, o lock de linha da reserva faz esta espera e então NÃO apaga o item de uma compra confirmada.
            ReservationItem::query()
                ->whereKey($expiredItemIds->all())
                ->whereIn('reservation_id', Reservation::query()->select('id')->whereNull('confirmed_at')->where('expires_at', '<=', $now))
                ->delete();
        }

        $occupied = ReservationItem::query()->whereIn('seat_id', $ids)->pluck('seat_id')->map(fn ($id) => (int) $id)->all();

        if ($occupied !== []) {
            throw new SeatUnavailableException($occupied);
        }

        // Preço de cada assento no momento da reserva (copiado para o item).
        $prices = Sector::query()->whereIn('id', $seats->pluck('sector_id')->unique()->all())->pluck('price_cents', 'id');

        $reservation = new Reservation;
        $reservation->forceFill([
            'user_id' => $buyer->getKey(),
            'event_id' => $event->getKey(),
            'seat_count' => count($ids),
            'total_cents' => $seats->sum(fn (Seat $seat) => (int) $prices[$seat->sector_id]),
            'expires_at' => $now->copy()->addMinutes((int) config('reservations.ttl_minutes')),
        ])->save();

        // 3. UNIQUE(seat_id): se algo escapou das camadas acima, o banco recusa aqui.
        ReservationItem::query()->insert($seats->map(fn (Seat $seat) => [
            'reservation_id' => $reservation->getKey(),
            'seat_id' => $seat->getKey(),
            'price_cents' => (int) $prices[$seat->sector_id],
        ])->all());

        return $reservation;
    }

    /** Venda aberta: `sales_open_at` <= agora < `starts_at`. */
    private function ensureSalesAreOpen(Event $event): void
    {
        match ($event->salesStatus()) {
            Event::SALES_UPCOMING => throw new BusinessRuleException('A venda deste evento ainda não abriu.'),
            Event::SALES_CLOSED => throw new BusinessRuleException('A venda deste evento já foi encerrada.'),
            default => null,
        };
    }

    /**
     * @param  list<int>  $ids
     *
     * @throws ValidationException
     */
    private function ensureSeatsBelongToEvent(Event $event, array $ids): void
    {
        $found = Seat::query()->where('event_id', $event->getKey())->whereIn('id', $ids)->count();

        if ($found !== count($ids)) {
            throw ValidationException::withMessages([
                'seat_ids' => 'Um ou mais assentos informados não pertencem a este evento.',
            ]);
        }
    }

    /**
     * Quais dos assentos pedidos estão ocupados agora (para a resposta 409 quando o UNIQUE barra).
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function occupiedAmong(array $ids): array
    {
        $occupied = ReservationItem::query()->whereIn('seat_id', $ids)->pluck('seat_id')->map(fn ($id) => (int) $id)->all();

        // Se o outro pedido já desfez a reserva, nada aparece: devolve todos os pedidos, que não foram reservados.
        return $occupied !== [] ? $occupied : $ids;
    }
}

<?php

namespace App\Services\Ticket;

use App\Models\Ticket;
use Illuminate\Support\Carbon;

class PurgePastEventTicketsService
{
    private const CHUNK = 1000;

    /**
     * Retenção (LGPD): o sistema não retém ingresso de evento passado. Apaga, em lotes, os ingressos (e com eles a
     * cópia do CPF) dos eventos cujo `starts_at` já passou. A reserva confirmada e os itens dela ficam, e com eles
     * o ingresso pode ser regerado depois, se for preciso.
     *
     * Apaga pela chave primária, depois de achar os ids com uma leitura comum.
     *
     * @return int quantos ingressos foram apagados
     */
    public function execute(): int
    {
        $now = Carbon::now();
        $deleted = 0;

        // `chunkById` pagina pelo "id maior que o último visto" e é seguro apagar dentro do callback.
        Ticket::query()
            ->join('events', 'events.id', '=', 'tickets.event_id')
            ->where('events.starts_at', '<', $now)
            ->select('tickets.id')
            ->chunkById(self::CHUNK, function ($tickets) use (&$deleted): void {
                $deleted += Ticket::query()->whereKey($tickets->pluck('id')->all())->delete();
            }, 'tickets.id', 'id');

        return $deleted;
    }
}

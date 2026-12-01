<?php

namespace App\Services\Sector;

use App\Exceptions\BusinessRuleException;
use App\Models\Event;
use App\Models\Sector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StoreSectorService
{
    public function __construct(private readonly GenerateSeatsService $generateSeats) {}

    /**
     * Cria o setor e gera os assentos na MESMA transação: ou nasce completo, ou não nasce.
     *
     * @param  array{name: string, price_cents: int, rows: int, seats_per_row: int}  $data
     *
     * @throws BusinessRuleException quando a venda do evento já abriu
     * @throws ValidationException quando outra requisição criou o mesmo nome ao mesmo tempo
     */
    public function execute(Event $event, array $data): Sector
    {
        $event->ensureSeatMapIsOpen();

        try {
            return DB::transaction(function () use ($event, $data): Sector {
                $sector = new Sector(['name' => $data['name'], 'price_cents' => $data['price_cents']]);
                $sector->event_id = $event->getKey();
                $sector->rows_count = $data['rows'];
                $sector->seats_per_row = $data['seats_per_row'];
                $sector->save();

                $this->generateSeats->execute($sector);

                return $sector;
            });
        } catch (UniqueConstraintViolationException) {
            // A regra de validação já cobre o caso comum; isto cobre a corrida entre duas requisições.
            throw ValidationException::withMessages(['name' => 'Já existe um setor com este nome neste evento.']);
        }
    }
}

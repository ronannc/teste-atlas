<?php

namespace App\Services\Sector;

use App\Exceptions\BusinessRuleException;
use App\Models\Event;
use App\Models\Sector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class UpdateSectorService
{
    /**
     * Altera só `name` e `price_cents`. A geometria do setor (fileiras e assentos) é imutável.
     *
     * @param  array{name?: string, price_cents?: int}  $data
     *
     * @throws BusinessRuleException quando a venda do evento já abriu
     */
    public function execute(Event $event, Sector $sector, array $data): Sector
    {
        $event->ensureSeatMapIsOpen();

        try {
            $sector->update(Arr::only($data, ['name', 'price_cents']));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Já existe um setor com este nome neste evento.']);
        }

        return $sector;
    }
}

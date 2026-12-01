<?php

namespace App\Services\Sector;

use App\Exceptions\BusinessRuleException;
use App\Models\Event;
use App\Models\Sector;

class DestroySectorService
{
    /**
     * Remove o setor e, em cascata, os assentos dele. Só antes da abertura da venda.
     *
     * @throws BusinessRuleException
     */
    public function execute(Event $event, Sector $sector): void
    {
        $event->ensureSeatMapIsOpen();

        $sector->delete();
    }
}

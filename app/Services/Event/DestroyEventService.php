<?php

namespace App\Services\Event;

use App\Exceptions\BusinessRuleException;
use App\Models\Event;

class DestroyEventService
{
    /**
     * Remove o evento, com seus setores e assentos (chaves estrangeiras em cascata).
     * Só é possível antes da abertura da venda.
     *
     * @throws BusinessRuleException
     */
    public function execute(Event $event): void
    {
        if ($event->salesHaveOpened()) {
            throw new BusinessRuleException('A venda deste evento já abriu: o evento não pode mais ser removido.');
        }

        $event->delete();
    }
}

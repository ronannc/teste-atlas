<?php

namespace App\Services\Event;

use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class ValidateEventDatesService
{
    /**
     * Regra de negócio: a venda abre ANTES do início do evento.
     *
     * Vive aqui, e não numa constraint do banco, para ser aplicada igual no cadastro e na
     * atualização. Responde 422 no campo `sales_open_at`, como qualquer erro de validação.
     *
     * @throws ValidationException
     */
    public function execute(CarbonInterface $startsAt, CarbonInterface $salesOpenAt): void
    {
        if ($salesOpenAt->gte($startsAt)) {
            throw ValidationException::withMessages([
                'sales_open_at' => 'A abertura da venda deve ser anterior ao início do evento.',
            ]);
        }
    }
}

<?php

namespace App\Services\Event;

use App\Exceptions\BusinessRuleException;
use App\Models\Event;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class UpdateEventService
{
    public function __construct(private readonly ValidateEventDatesService $validateDates) {}

    /**
     * Atualiza o evento. Depois que a venda abre, só `name`, `description` e `venue` mudam:
     * mexer nas datas no meio da disputa altera as regras de quem já compra.
     * Reenviar o mesmo valor que já está gravado não conta como mudança.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws BusinessRuleException quando a venda já abriu e uma data muda
     * @throws ValidationException quando a abertura da venda não é anterior ao início do evento
     */
    public function execute(Event $event, array $data): Event
    {
        // Decidido uma vez, antes do laço: atribuir um novo `sales_open_at` não pode mudar a resposta.
        $salesHaveOpened = $event->salesHaveOpened();

        $event->fill(Arr::only($data, ['name', 'description', 'venue']));

        foreach (['starts_at', 'sales_open_at'] as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $date = Carbon::parse($data[$field])->utc();

            if ($date->equalTo($event->{$field})) {
                continue;
            }

            if ($salesHaveOpened) {
                throw new BusinessRuleException(
                    'A venda deste evento já abriu: só o nome, a descrição e o local podem ser alterados.'
                );
            }

            $event->{$field} = $date;
        }

        // Confere o estado final (datas enviadas + as que já estavam gravadas), antes de salvar.
        $this->validateDates->execute($event->starts_at, $event->sales_open_at);

        $event->save();

        return $event;
    }
}

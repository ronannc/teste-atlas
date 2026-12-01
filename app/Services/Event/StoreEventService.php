<?php

namespace App\Services\Event;

use App\Enums\RoleName;
use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class StoreEventService
{
    public function __construct(private readonly ValidateEventDatesService $validateDates) {}

    /**
     * Cadastra um evento. O dono é o próprio organizador; o admin informa `organizer_id`.
     * As datas são gravadas em UTC, qualquer que seja o fuso enviado.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException quando a abertura da venda não é anterior ao início do evento
     */
    public function execute(array $data, User $actor): Event
    {
        $event = new Event(Arr::only($data, ['name', 'description', 'venue']));

        $startsAt = Carbon::parse($data['starts_at'])->utc();
        $salesOpenAt = Carbon::parse($data['sales_open_at'])->utc();

        $this->validateDates->execute($startsAt, $salesOpenAt);

        $event->starts_at = $startsAt;
        $event->sales_open_at = $salesOpenAt;
        $event->organizer_id = $actor->hasRole(RoleName::Admin) ? (int) $data['organizer_id'] : $actor->getKey();

        $event->save();

        return $event;
    }
}

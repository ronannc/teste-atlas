<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Reservation\IndexReservationRequest;
use App\Http\Requests\Api\V1\Reservation\StoreReservationRequest;
use App\Http\Resources\Api\V1\ReservationResource;
use App\Models\Event;
use App\Models\Reservation;
use App\Services\Reservation\CancelReservationService;
use App\Services\Reservation\IndexReservationService;
use App\Services\Reservation\StoreReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class ReservationController extends Controller
{
    /**
     * Listar reservas
     *
     * O cliente vê só as próprias reservas; o admin vê todas. Mais recentes primeiro. Filtros opcionais por
     * `state` e `event_id`. Paginada (15 por página por padrão, até 100 com `per_page`).
     */
    public function index(IndexReservationRequest $request, IndexReservationService $service): AnonymousResourceCollection
    {
        $reservations = $service->execute($request->user(), $request->validated(), $request->integer('per_page', 15));

        return ReservationResource::collection($reservations);
    }

    /**
     * Reservar assentos
     *
     * Cliente (ou admin) com CPF cadastrado, com a venda do evento aberta. Reserva um ou mais assentos de
     * uma vez, **tudo ou nada**: se algum já estiver reservado ou vendido, nenhum é reservado e a resposta é
     * 409 com os ids ocupados em `seat_ids`. A reserva dura o prazo do sistema (`expires_at`); sem
     * confirmação até lá, os assentos voltam a ficar livres. Não há limite de assentos por reserva.
     */
    public function store(StoreReservationRequest $request, Event $event, StoreReservationService $service): JsonResponse
    {
        $reservation = $service->execute($request->user(), $event, $request->validated('seat_ids'));

        return ReservationResource::make($reservation)->response()->setStatusCode(201);
    }

    /**
     * Ver reserva
     *
     * O cliente vê só as próprias (a de outro cliente responde 404). O admin vê qualquer uma.
     */
    public function show(Reservation $reservation): ReservationResource
    {
        Gate::authorize('view', $reservation);

        return ReservationResource::make($reservation->load('items.seat.sector', 'tickets.seat.sector'));
    }

    /**
     * Cancelar compra
     *
     * O dono da compra (dentro do prazo) e o admin (a qualquer momento). Só uma compra **confirmada** pode ser
     * cancelada, e a reserva inteira é cancelada: os ingressos são invalidados (apagados) e os assentos voltam a
     * ficar disponíveis na hora. O prazo do cliente é `starts_at` menos `RESERVATION_CANCELLATION_DEADLINE_DAYS`
     * dias (padrão 0: até o início do evento); depois dele responde 422. Reserva pendente, expirada ou já
     * cancelada também responde 422.
     */
    public function cancel(Reservation $reservation, CancelReservationService $service): ReservationResource
    {
        Gate::authorize('cancel', $reservation);

        return ReservationResource::make($service->execute($reservation, request()->user()));
    }
}

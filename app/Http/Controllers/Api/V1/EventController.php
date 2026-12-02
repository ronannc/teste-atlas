<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Event\IndexEventRequest;
use App\Http\Requests\Api\V1\Event\SalesReportEventRequest;
use App\Http\Requests\Api\V1\Event\StoreEventRequest;
use App\Http\Requests\Api\V1\Event\UpdateEventRequest;
use App\Http\Resources\Api\V1\EventResource;
use App\Http\Resources\Api\V1\SalesReportResource;
use App\Http\Resources\Api\V1\StatsResource;
use App\Models\Event;
use App\Models\EventStats;
use App\Services\Event\DestroyEventService;
use App\Services\Event\EventSalesReportService;
use App\Services\Event\IndexEventService;
use App\Services\Event\StoreEventService;
use App\Services\Event\UpdateEventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class EventController extends Controller
{
    /**
     * Listar eventos
     *
     * O escopo vem da role: o admin e o cliente veem todos os eventos (catálogo); o organizador vê só os
     * próprios. Paginada (15 por página por padrão, até 100 com `per_page`). Todos os filtros são
     * opcionais e nenhum é aplicado por padrão.
     */
    public function index(IndexEventRequest $request, IndexEventService $service): AnonymousResourceCollection
    {
        $events = $service->execute($request->validated(), $request->user(), $request->integer('per_page', 15));

        return EventResource::collection($events);
    }

    /**
     * Cadastrar evento
     *
     * Admin ou organizador. O organizador cria sempre para si (qualquer `organizer_id` enviado é
     * ignorado). O admin deve informar `organizer_id`, de um usuário com a role `organizer`. As datas são
     * gravadas em UTC.
     */
    public function store(StoreEventRequest $request, StoreEventService $service): JsonResponse
    {
        $event = $service->execute($request->validated(), $request->user());

        return EventResource::make($event)->response()->setStatusCode(201);
    }

    /**
     * Ver evento
     *
     * O cliente e o admin veem qualquer evento. O organizador vê apenas os próprios; o de outro
     * organizador responde 403.
     */
    public function show(Event $event): EventResource
    {
        Gate::authorize('view', $event);

        return EventResource::make($event);
    }

    /**
     * Atualizar evento
     *
     * O dono do evento e o admin. Todos os campos são opcionais, mas ao menos um deve vir. **Depois que a
     * venda abre**, só `name`, `description` e `venue` podem mudar; alterar `starts_at` ou `sales_open_at`
     * responde 422.
     */
    public function update(UpdateEventRequest $request, Event $event, UpdateEventService $service): EventResource
    {
        return EventResource::make($service->execute($event, $request->validated()));
    }

    /**
     * Remover evento
     *
     * O dono do evento e o admin, **somente antes da abertura da venda** (depois disso responde 422).
     * Remove também os setores e assentos do evento.
     */
    public function destroy(Event $event, DestroyEventService $service): Response
    {
        Gate::authorize('delete', $event);

        $service->execute($event);

        return response()->noContent();
    }

    /**
     * Indicadores de reservas do evento
     *
     * O dono do evento e o admin. Traz as reservas criadas, confirmadas, canceladas e expiradas, mais as em andamento.
     * Os números são calculados pela rotina de conciliação (a cada poucos minutos), então têm um pequeno atraso:
     * `updated_at` informa quando foram calculados (`null` se ainda não houve cálculo).
     */
    public function stats(Event $event): StatsResource
    {
        Gate::authorize('viewStats', $event);

        return StatsResource::make(EventStats::query()->find($event->getKey()) ?? new EventStats);
    }

    /**
     * Relatório de vendas do evento
     *
     * Só o organizador dono e o admin. Mostra o que foi **vendido** (reservas confirmadas e não canceladas):
     * totais, uma linha por setor e a série por dia (UTC). Pendentes, vencidas e canceladas não contam como venda;
     * as canceladas aparecem à parte no resumo. Lê o resumo que a conciliação mantém (a mesma de `/stats`), então responde em milissegundos mesmo com centenas de milhares de ingressos e tem um atraso de até alguns minutos (`calculated_at`).
     * Os filtros `from` e `to` (dias, no máximo 366 de intervalo) limitam as vendas pela data da confirmação.
     */
    public function salesReport(SalesReportEventRequest $request, Event $event, EventSalesReportService $service): SalesReportResource
    {
        return SalesReportResource::make($service->execute($event, $request->validated('from'), $request->validated('to')));
    }
}

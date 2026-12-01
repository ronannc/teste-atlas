<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Sector\IndexSectorRequest;
use App\Http\Requests\Api\V1\Sector\StoreSectorRequest;
use App\Http\Requests\Api\V1\Sector\UpdateSectorRequest;
use App\Http\Resources\Api\V1\SectorResource;
use App\Models\Event;
use App\Models\Sector;
use App\Services\Sector\DestroySectorService;
use App\Services\Sector\IndexSectorService;
use App\Services\Sector\StoreSectorService;
use App\Services\Sector\UpdateSectorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class SectorController extends Controller
{
    /**
     * Listar setores do evento
     *
     * Quem pode ver o evento vê os setores dele (o organizador de outro evento recebe 403). Paginada
     * (15 por página por padrão, até 100 com `per_page`).
     */
    public function index(IndexSectorRequest $request, Event $event, IndexSectorService $service): AnonymousResourceCollection
    {
        $sectors = $service->execute($event, $request->validated(), $request->integer('per_page', 15));

        return SectorResource::collection($sectors);
    }

    /**
     * Criar setor (gera os assentos)
     *
     * O dono do evento e o admin, **somente antes da abertura da venda**. Informe o número de fileiras e de
     * assentos por fileira: o sistema gera os assentos (fileiras A, B, ..., Z, AA, AB... e números de 1 a
     * `seats_per_row`) na mesma transação, de modo que o setor nasce completo ou não nasce. O preço é por
     * setor, em centavos de real. Depois que a venda abre, responde 422.
     */
    public function store(StoreSectorRequest $request, Event $event, StoreSectorService $service): JsonResponse
    {
        $sector = $service->execute($event, $request->validated());

        return SectorResource::make($sector)->response()->setStatusCode(201);
    }

    /**
     * Ver setor
     *
     * Quem pode ver o evento. Um setor de outro evento responde 404.
     */
    public function show(Event $event, Sector $sector): SectorResource
    {
        Gate::authorize('view', $event);

        return SectorResource::make($sector);
    }

    /**
     * Atualizar setor
     *
     * O dono do evento e o admin, **somente antes da abertura da venda**. Altera apenas `name` e
     * `price_cents`; as fileiras e os assentos são imutáveis (para mudá-los, remova o setor e crie outro).
     */
    public function update(UpdateSectorRequest $request, Event $event, Sector $sector, UpdateSectorService $service): SectorResource
    {
        return SectorResource::make($service->execute($event, $sector, $request->validated()));
    }

    /**
     * Remover setor
     *
     * O dono do evento e o admin, **somente antes da abertura da venda**. Remove também os assentos do setor.
     */
    public function destroy(Event $event, Sector $sector, DestroySectorService $service): Response
    {
        Gate::authorize('update', $event);

        $service->execute($event, $sector);

        return response()->noContent();
    }
}

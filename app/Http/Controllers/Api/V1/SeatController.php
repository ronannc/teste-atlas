<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Seat\IndexSeatRequest;
use App\Http\Resources\Api\V1\SeatResource;
use App\Models\Event;
use App\Services\Seat\IndexSeatService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SeatController extends Controller
{
    /**
     * Listar assentos do evento
     *
     * Quem pode ver o evento. Ordenados por setor, fileira e número, com filtros opcionais por `sector_id`
     * e `row`. Paginada (15 por página por padrão, até 100 com `per_page`). O `status` é provisório: por
     * enquanto todos os assentos estão `available`.
     */
    public function index(IndexSeatRequest $request, Event $event, IndexSeatService $service): AnonymousResourceCollection
    {
        $seats = $service->execute($event, $request->validated(), $request->integer('per_page', 15));

        return SeatResource::collection($seats);
    }
}

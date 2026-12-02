<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Ticket\IndexTicketRequest;
use App\Http\Resources\Api\V1\TicketResource;
use App\Models\Ticket;
use App\Services\Ticket\GenerateTicketQrService;
use App\Services\Ticket\IndexTicketService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class TicketController extends Controller
{
    /**
     * Listar ingressos
     *
     * O cliente vê só os próprios ingressos; o admin vê todos. Mais recentes primeiro. Filtro opcional por
     * `event_id`. Paginada (15 por página por padrão, até 100 com `per_page`). O CPF aparece sempre mascarado.
     */
    public function index(IndexTicketRequest $request, IndexTicketService $service): AnonymousResourceCollection
    {
        $tickets = $service->execute($request->user(), $request->validated(), $request->integer('per_page', 15));

        return TicketResource::collection($tickets);
    }

    /**
     * Ver ingresso
     *
     * O cliente vê só os próprios (o de outro cliente responde 404). O admin vê qualquer um.
     */
    public function show(Ticket $ticket): TicketResource
    {
        Gate::authorize('view', $ticket);

        return TicketResource::make($ticket->load('seat.sector'));
    }

    /**
     * QR code do ingresso
     *
     * Imagem SVG (`image/svg+xml`) do QR code. O conteúdo do QR é **só o código único do ingresso**, sem CPF
     * nem dados pessoais. Mesmas regras de acesso do ingresso.
     */
    public function qr(Ticket $ticket, GenerateTicketQrService $service): Response
    {
        Gate::authorize('view', $ticket);

        return response($service->execute($ticket), 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }
}

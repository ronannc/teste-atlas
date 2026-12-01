<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Organizer\IndexOrganizerRequest;
use App\Http\Requests\Api\V1\Organizer\StoreOrganizerRequest;
use App\Http\Requests\Api\V1\Organizer\UpdateOrganizerRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use App\Services\Organizer\DestroyOrganizerService;
use App\Services\Organizer\IndexOrganizerService;
use App\Services\Organizer\StoreOrganizerService;
use App\Services\Organizer\UpdateOrganizerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class OrganizerController extends Controller
{
    /**
     * Listar organizadores
     *
     * Apenas o admin. Paginada (15 por página por padrão, até 100 com `per_page`), com busca por nome ou
     * e-mail e ordenação. Não lista admins nem clientes.
     */
    public function index(IndexOrganizerRequest $request, IndexOrganizerService $service): AnonymousResourceCollection
    {
        $organizers = $service->execute($request->validated(), $request->integer('per_page', 15));

        return UserResource::collection($organizers);
    }

    /**
     * Cadastrar organizador
     *
     * Apenas o admin. O perfil é sempre `organizer`: qualquer `role` enviada é ignorada. O organizador
     * não tem dado próprio além de nome, e-mail e senha.
     */
    public function store(StoreOrganizerRequest $request, StoreOrganizerService $service): JsonResponse
    {
        $organizer = $service->execute($request->validated());

        return UserResource::make($organizer)->response()->setStatusCode(201);
    }

    /**
     * Ver organizador
     *
     * O admin vê qualquer organizador. O organizador vê apenas o próprio cadastro. Um id que não é de
     * organizador responde 404.
     */
    public function show(User $organizer): UserResource
    {
        Gate::authorize('organizers.view', $organizer);

        return UserResource::make($organizer);
    }

    /**
     * Atualizar organizador
     *
     * O admin edita qualquer organizador; o organizador edita só o próprio cadastro. Todos os campos são
     * opcionais, mas ao menos um deve vir. Quando o próprio organizador troca a senha, a senha atual
     * (`current_password`) é obrigatória. Trocar a senha revoga os outros tokens do organizador.
     */
    public function update(UpdateOrganizerRequest $request, User $organizer, UpdateOrganizerService $service): UserResource
    {
        $organizer = $service->execute($organizer, $request->validated(), $request->user());

        return UserResource::make($organizer);
    }

    /**
     * Remover organizador
     *
     * Apenas o admin. O organizador é anonimizado (nome, e-mail e tokens) e removido, preservando o
     * histórico de eventos. O e-mail original fica livre para um novo cadastro.
     */
    public function destroy(User $organizer, DestroyOrganizerService $service): Response
    {
        Gate::authorize('organizers.delete', $organizer);

        $service->execute($organizer);

        return response()->noContent();
    }
}

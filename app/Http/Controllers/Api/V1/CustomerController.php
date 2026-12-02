<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Customer\DestroyCustomerRequest;
use App\Http\Requests\Api\V1\Customer\IndexCustomerRequest;
use App\Http\Requests\Api\V1\Customer\UpdateCustomerRequest;
use App\Http\Resources\Api\V1\StatsResource;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\CustomerStats;
use App\Models\User;
use App\Services\Customer\DestroyCustomerService;
use App\Services\Customer\IndexCustomerService;
use App\Services\Customer\UpdateCustomerService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class CustomerController extends Controller
{
    /**
     * Listar clientes
     *
     * Apenas o admin. Paginada (15 por página por padrão, até 100 com `per_page`), com busca por nome ou
     * e-mail, filtro `has_cpf` e ordenação. O CPF vem sempre mascarado. Não existe cadastro por aqui:
     * o cliente se autocadastra em `POST /auth/register`.
     */
    public function index(IndexCustomerRequest $request, IndexCustomerService $service): AnonymousResourceCollection
    {
        $customers = $service->execute($request->validated(), $request->integer('per_page', 15));

        return UserResource::collection($customers);
    }

    /**
     * Ver cliente
     *
     * O admin vê qualquer cliente. O cliente vê apenas o próprio cadastro. Um id que não é de cliente
     * responde 404.
     */
    public function show(User $customer): UserResource
    {
        Gate::authorize('customers.view', $customer);

        return UserResource::make($customer);
    }

    /**
     * Atualizar cliente
     *
     * O admin edita qualquer cliente; o cliente edita só o próprio cadastro. Todos os campos são opcionais,
     * mas ao menos um deve vir. O CPF é validado e protegido (nunca devolvido por inteiro); `cpf: null`
     * remove o CPF. Quando o próprio cliente troca a senha, a senha atual (`current_password`) é obrigatória
     * e os outros tokens são revogados.
     */
    public function update(UpdateCustomerRequest $request, User $customer, UpdateCustomerService $service): UserResource
    {
        $customer = $service->execute($customer, $request->validated(), $request->user());

        return UserResource::make($customer);
    }

    /**
     * Remover cliente
     *
     * O admin remove qualquer cliente; o cliente remove só o próprio cadastro e, nesse caso, deve informar
     * a senha em `password`. Os dados pessoais (nome, e-mail, CPF) são anonimizados (LGPD) e os tokens
     * revogados. O e-mail original fica livre para um novo cadastro.
     */
    public function destroy(DestroyCustomerRequest $request, User $customer, DestroyCustomerService $service): Response
    {
        $service->execute($customer);

        return response()->noContent();
    }

    /**
     * Indicadores de reservas do cliente
     *
     * O próprio cliente e o admin. Traz as reservas criadas, confirmadas, canceladas e expiradas, mais as em
     * andamento. Os números são calculados pela rotina de conciliação (a cada poucos minutos), então têm um pequeno
     * atraso: `updated_at` informa quando foram calculados (`null` se ainda não houve cálculo).
     */
    public function stats(User $customer): StatsResource
    {
        Gate::authorize('customers.view', $customer);

        return StatsResource::make(CustomerStats::query()->find($customer->getKey()) ?? new CustomerStats);
    }
}

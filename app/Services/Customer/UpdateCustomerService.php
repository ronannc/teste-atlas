<?php

namespace App\Services\Customer;

use App\Models\User;
use App\Services\User\RevokeTokensService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdateCustomerService
{
    public function __construct(private readonly RevokeTokensService $revokeTokens) {}

    /**
     * Atualiza nome, e-mail, senha e/ou CPF. `cpf` com valor `null` remove o CPF e o hash.
     * Trocar a senha revoga os tokens do cliente; quando ele mesmo a troca, o token atual é mantido.
     *
     * @param  array{name?: string, email?: string, password?: string, cpf?: string|null}  $data
     */
    public function execute(User $customer, array $data, User $actor): User
    {
        return DB::transaction(function () use ($customer, $data, $actor): User {
            $customer->fill(Arr::only($data, ['name', 'email', 'password']));

            if (array_key_exists('cpf', $data)) {
                $customer->setCpf($data['cpf']);
            }

            $passwordChanged = $customer->isDirty('password');

            $customer->save();

            if ($passwordChanged) {
                $this->revokeTokens->execute(
                    $customer,
                    $actor->is($customer) ? $actor->currentAccessToken() : null,
                );
            }

            return $customer;
        });
    }
}

<?php

namespace App\Services\Customer;

use App\Models\User;
use App\Services\User\AnonymizeUserService;

class DestroyCustomerService
{
    public function __construct(private readonly AnonymizeUserService $anonymize) {}

    /**
     * Remove o cliente por anonimização + soft delete (zera nome, e-mail, CPF e hash).
     *
     * A trava "cliente com reserva ativa ou ingresso de evento futuro não pode ser removido" entra
     * junto com a spec `reserva-e-checkout`, quando existirem reservas e ingressos.
     */
    public function execute(User $customer): void
    {
        $this->anonymize->execute($customer);
    }
}

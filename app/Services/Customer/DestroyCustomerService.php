<?php

namespace App\Services\Customer;

use App\Models\User;
use App\Services\User\AnonymizeUserService;

class DestroyCustomerService
{
    public function __construct(private readonly AnonymizeUserService $anonymize) {}

    /**
     * Remove o cliente por anonimização + soft delete (zera nome, e-mail, CPF e hash do cadastro).
     *
     * Não há trava por compras: ingressos já emitidos continuam válidos com a própria cópia do CPF,
     * e as reservas temporárias em andamento passam a ser canceladas na spec `reserva-e-checkout`.
     */
    public function execute(User $customer): void
    {
        $this->anonymize->execute($customer);
    }
}

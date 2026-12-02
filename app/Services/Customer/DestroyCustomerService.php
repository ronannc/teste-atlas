<?php

namespace App\Services\Customer;

use App\Models\User;
use App\Services\Reservation\ReleasePendingReservationsService;
use App\Services\User\AnonymizeUserService;
use Illuminate\Support\Facades\DB;

class DestroyCustomerService
{
    public function __construct(
        private readonly AnonymizeUserService $anonymize,
        private readonly ReleasePendingReservationsService $releasePending,
    ) {}

    /**
     * Remove o cliente por anonimização + soft delete (zera nome, e-mail, CPF e hash do cadastro).
     *
     * Não há trava por compras. Compras confirmadas ficam como estão: o assento continua vendido e o ingresso
     * continua válido com a própria cópia do CPF. Só as reservas ainda não confirmadas são encerradas, e os
     * assentos que elas seguravam voltam a ficar livres.
     */
    public function execute(User $customer): void
    {
        DB::transaction(function () use ($customer): void {
            $this->releasePending->execute($customer);
            $this->anonymize->execute($customer);
        });
    }
}

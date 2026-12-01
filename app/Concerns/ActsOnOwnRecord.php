<?php

namespace App\Concerns;

/**
 * Para FormRequests de rotas `{recurso}`: diz se o usuário autenticado é o próprio registro da rota
 * (ex.: o organizador editando o próprio cadastro). Usado para exigir a senha atual só nesse caso.
 */
trait ActsOnOwnRecord
{
    protected function isOwnRecord(string $routeParameter): bool
    {
        return $this->user()?->is($this->route($routeParameter)) ?? false;
    }
}

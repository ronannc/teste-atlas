<?php

namespace App\Concerns;

use Illuminate\Validation\Validator;

/**
 * Para FormRequests de atualização parcial (PATCH): exige que ao menos um campo editável venha.
 */
trait RequiresAtLeastOneField
{
    /**
     * Use dentro de `after()`. Devolve `false` (e registra o erro no primeiro campo) quando nenhum veio.
     *
     * @param  non-empty-list<string>  $fields
     */
    protected function requireAtLeastOne(Validator $validator, array $fields): bool
    {
        if ($this->hasAny($fields)) {
            return true;
        }

        $validator->errors()->add($fields[0], 'Informe ao menos um campo para atualizar.');

        return false;
    }
}

<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Regra de negócio violada (ex.: evento travado depois da abertura da venda).
 * A API responde 422 com `message`.
 */
class BusinessRuleException extends Exception
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}

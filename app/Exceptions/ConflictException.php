<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * O estado atual do recurso não permite a operação (ex.: confirmar uma reserva vencida ou cancelada).
 * A API responde 409 com `message`.
 */
class ConflictException extends Exception
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }
}

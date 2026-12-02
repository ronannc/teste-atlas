<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Algum assento pedido já está reservado ou vendido (ou está sendo disputado agora).
 * A API responde 409 com `message` e os ids dos assentos ocupados em `seat_ids`.
 */
class SeatUnavailableException extends Exception
{
    /**
     * @param  list<int>  $seatIds
     */
    public function __construct(public readonly array $seatIds, string $message = 'Um ou mais assentos já estão reservados ou vendidos.')
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'seat_ids' => $this->seatIds], 409);
    }
}

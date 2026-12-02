<?php

namespace App\Http\Requests\Api\V1\Reservation;

use App\Models\Reservation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Reservation::class);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /**
             * Ids dos assentos a reservar, todos do mesmo evento. Não há limite de assentos por reserva.
             * Se algum estiver ocupado, nenhum é reservado (409).
             *
             * @example [101, 102]
             */
            'seat_ids' => ['required', 'array', 'min:1'],
            'seat_ids.*' => ['integer', 'distinct'],
        ];
    }
}

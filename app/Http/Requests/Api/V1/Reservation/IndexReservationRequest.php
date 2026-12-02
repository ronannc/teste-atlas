<?php

namespace App\Http\Requests\Api\V1\Reservation;

use App\Models\Reservation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class IndexReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', Reservation::class);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /** Filtra pelo estado: `pending`, `confirmed`, `cancelled` ou `expired`. */
            'state' => ['nullable', Rule::in(Reservation::STATES)],
            /** Filtra pelo evento. */
            'event_id' => ['nullable', 'integer'],
            /** Número da página. */
            'page' => ['nullable', 'integer', 'min:1'],
            /**
             * Itens por página (1 a 100). Padrão: 15.
             *
             * @example 15
             */
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}

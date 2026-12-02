<?php

namespace App\Http\Requests\Api\V1\Ticket;

use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class IndexTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', Ticket::class);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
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

<?php

namespace App\Http\Requests\Api\V1\Event;

use App\Models\Event;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class IndexEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', Event::class);
    }

    /**
     * Todos os filtros são opcionais e nenhum é aplicado por padrão.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /** Parte do nome ou do local do evento. */
            'search' => ['nullable', 'string', 'max:255'],
            /** Eventos que começam a partir desta data (início do dia, UTC). */
            'starts_from' => ['nullable', 'date'],
            /** Eventos que começam até esta data (fim do dia, UTC). */
            'starts_to' => ['nullable', 'date', 'after_or_equal:starts_from'],
            /** Filtra pelo organizador. Só tem efeito para o admin; para os demais é ignorado. */
            'organizer_id' => ['nullable', 'integer', 'min:1'],
            /** Coluna de ordenação. Padrão: `starts_at`. */
            'sort' => ['nullable', Rule::in(Event::SORTABLE)],
            /** Sentido da ordenação. Padrão: `asc`. */
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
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

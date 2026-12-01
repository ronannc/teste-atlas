<?php

namespace App\Http\Requests\Api\V1\Sector;

use App\Models\Sector;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class IndexSectorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('view', $this->route('event'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /** Coluna de ordenação. Padrão: `name`. */
            'sort' => ['nullable', Rule::in(Sector::SORTABLE)],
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

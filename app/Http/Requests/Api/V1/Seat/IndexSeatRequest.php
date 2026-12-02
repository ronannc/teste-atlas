<?php

namespace App\Http\Requests\Api\V1\Seat;

use App\Models\Seat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class IndexSeatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('view', $this->route('event'));
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('row'))) {
            $this->merge(['row' => strtoupper(trim($this->input('row')))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /** Filtra por setor (deve ser um setor deste evento). */
            'sector_id' => [
                'nullable', 'integer',
                Rule::exists('sectors', 'id')->where('event_id', $this->route('event')->getKey()),
            ],
            /**
             * Filtra por fileira (A, B, ..., AA...). Aceita minúsculas.
             *
             * @example A
             */
            'row' => ['nullable', 'string', 'max:4', 'alpha'],
            /** Filtra pela situação do assento: `available`, `reserved` ou `sold`. */
            'status' => ['nullable', Rule::in(Seat::STATUSES)],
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

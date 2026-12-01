<?php

namespace App\Http\Requests\Api\V1\Sector;

use App\Models\Sector;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreSectorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('event'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /** Nome do setor, único dentro do evento. */
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('sectors', 'name')->where('event_id', $this->route('event')->getKey()),
            ],
            /**
             * Preço de cada assento do setor, em **centavos de real** (0 é aceito, máximo 10.000.000).
             *
             * @example 15000
             */
            'price_cents' => ['required', 'integer', 'min:0', 'max:'.Sector::MAX_PRICE_CENTS],
            /**
             * Quantidade de fileiras (1 a 100), nomeadas A, B, ..., Z, AA, AB...
             *
             * @example 10
             */
            'rows' => ['required', 'integer', 'min:1', 'max:'.Sector::MAX_ROWS],
            /**
             * Assentos por fileira (1 a 100), numerados a partir de 1.
             *
             * @example 20
             */
            'seats_per_row' => ['required', 'integer', 'min:1', 'max:'.Sector::MAX_SEATS_PER_ROW],
        ];
    }
}

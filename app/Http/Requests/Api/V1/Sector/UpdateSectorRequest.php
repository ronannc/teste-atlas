<?php

namespace App\Http\Requests\Api\V1\Sector;

use App\Concerns\RequiresAtLeastOneField;
use App\Models\Sector;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateSectorRequest extends FormRequest
{
    use RequiresAtLeastOneField;

    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('event'));
    }

    /**
     * Só `name` e `price_cents` mudam. A geometria (`rows`, `seats_per_row`) é imutável: para mudá-la,
     * remova o setor e crie outro (antes da abertura da venda).
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /** Nome do setor, único dentro do evento (o próprio nome é aceito). */
            'name' => [
                'sometimes', 'required', 'string', 'max:100',
                Rule::unique('sectors', 'name')
                    ->where('event_id', $this->route('event')->getKey())
                    ->ignore($this->route('sector')),
            ],
            /**
             * Preço de cada assento do setor, em **centavos de real** (0 é aceito, máximo 10.000.000).
             *
             * @example 15000
             */
            'price_cents' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.Sector::MAX_PRICE_CENTS],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $this->requireAtLeastOne($validator, ['name', 'price_cents']);
            },
        ];
    }
}

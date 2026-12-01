<?php

namespace App\Http\Requests\Api\V1\Customer;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class IndexCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('customers.view-any');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /** Parte do nome ou do e-mail. */
            'search' => ['nullable', 'string', 'max:255'],
            /** Filtra por clientes com (`1`) ou sem (`0`) CPF cadastrado. */
            'has_cpf' => ['nullable', 'boolean'],
            /** Coluna de ordenação. Padrão: `created_at`. */
            'sort' => ['nullable', Rule::in(User::SORTABLE)],
            /** Sentido da ordenação. Padrão: `desc`. */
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

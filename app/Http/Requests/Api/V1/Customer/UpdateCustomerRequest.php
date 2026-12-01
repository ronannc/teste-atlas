<?php

namespace App\Http\Requests\Api\V1\Customer;

use App\Models\User;
use App\Rules\UniqueCpf;
use App\Rules\ValidCpf;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class UpdateCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('customers.update', $this->route('customer'));
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $customer = $this->route('customer');

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            /** Único no sistema (o próprio e-mail do cliente é aceito). Guardado em minúsculas. */
            'email' => ['sometimes', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')->ignore($customer)],
            /**
             * Nova senha, com no mínimo 8 caracteres. Exige também `password_confirmation` igual.
             * Trocar a senha revoga os outros tokens do cliente.
             */
            'password' => ['sometimes', 'string', 'confirmed', Password::min(8)],
            /** Senha atual. Obrigatória quando o PRÓPRIO cliente troca a senha. O admin não precisa informar. */
            'current_password' => $this->isSelf() ? ['required_with:password', 'string', 'current_password:sanctum'] : [],
            /**
             * CPF válido e único por conta, com ou sem pontuação. Envie `null` para remover o CPF.
             *
             * @example 529.982.247-25
             */
            'cpf' => ['sometimes', 'nullable', 'string', new ValidCpf, new UniqueCpf($customer?->getKey())],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->hasAny(['name', 'email', 'password', 'cpf'])) {
                    $validator->errors()->add('name', 'Informe ao menos um campo para atualizar.');
                }
            },
        ];
    }

    private function isSelf(): bool
    {
        return $this->user()?->is($this->route('customer')) ?? false;
    }
}

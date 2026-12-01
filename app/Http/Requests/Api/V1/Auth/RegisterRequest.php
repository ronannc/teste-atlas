<?php

namespace App\Http\Requests\Api\V1\Auth;

use App\Models\User;
use App\Rules\UniqueCpf;
use App\Rules\ValidCpf;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * `role` não é validada nem repassada: o perfil é sempre `customer`, definido no servidor.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            /** Único no sistema. É guardado em letras minúsculas. */
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')],
            /**
             * Mínimo de 8 caracteres. Exige também `password_confirmation` igual.
             *
             * @example senha-segura-1
             */
            'password' => ['required', 'string', 'confirmed', Password::min(8)],
            /**
             * Opcional no cadastro, obrigatório na compra. Com ou sem pontuação, deve ser um CPF válido e único por conta.
             *
             * @example 529.982.247-25
             */
            'cpf' => ['nullable', 'string', new ValidCpf, new UniqueCpf],
        ];
    }
}

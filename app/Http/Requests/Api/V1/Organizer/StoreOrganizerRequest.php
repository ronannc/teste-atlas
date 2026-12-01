<?php

namespace App\Http\Requests\Api\V1\Organizer;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreOrganizerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('organizers.create');
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * `role` não é validada nem repassada: o perfil é sempre `organizer`, definido no servidor.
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
             * Senha inicial, com no mínimo 8 caracteres. Exige também `password_confirmation` igual.
             * O organizador pode trocá-la depois.
             *
             * @example senha-inicial-1
             */
            'password' => ['required', 'string', 'confirmed', Password::min(8)],
        ];
    }
}

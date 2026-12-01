<?php

namespace App\Http\Requests\Api\V1\Organizer;

use App\Concerns\ActsOnOwnRecord;
use App\Concerns\NormalizesEmail;
use App\Concerns\RequiresAtLeastOneField;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class UpdateOrganizerRequest extends FormRequest
{
    use ActsOnOwnRecord, NormalizesEmail, RequiresAtLeastOneField;

    public function authorize(): bool
    {
        return Gate::allows('organizers.update', $this->route('organizer'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            /** Único no sistema (o próprio e-mail do organizador é aceito). Guardado em minúsculas. */
            'email' => ['sometimes', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')->ignore($this->route('organizer'))],
            /**
             * Nova senha, com no mínimo 8 caracteres. Exige também `password_confirmation` igual.
             * Trocar a senha revoga os outros tokens do organizador.
             */
            'password' => ['sometimes', 'string', 'confirmed', Password::min(8)],
            /** Senha atual. Obrigatória quando o PRÓPRIO organizador troca a senha. O admin não precisa informar. */
            'current_password' => $this->isOwnRecord('organizer') ? ['required_with:password', 'string', 'current_password:sanctum'] : [],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $this->requireAtLeastOne($validator, ['name', 'email', 'password']);
            },
        ];
    }
}

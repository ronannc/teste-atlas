<?php

namespace App\Http\Requests\Api\V1\Event;

use App\Enums\RoleName;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Event::class);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            /** Local do evento. */
            'venue' => ['required', 'string', 'max:255'],
            /**
             * Início do evento, no futuro. ISO 8601 (aceita fuso; é gravado em UTC).
             *
             * @example 2027-03-20T21:00:00-03:00
             */
            'starts_at' => ['required', 'date', 'after:now'],
            /**
             * Abertura da venda, anterior a `starts_at`. Pode estar no passado.
             *
             * @example 2027-02-01T12:00:00-03:00
             */
            'sales_open_at' => ['required', 'date'],
            /**
             * Dono do evento. **Obrigatório só para o admin** (usuário com a role `organizer`).
             * Quando o organizador cria, este campo é ignorado e vale o id dele.
             */
            'organizer_id' => [
                Rule::requiredIf(fn () => $this->user()?->hasRole(RoleName::Admin)),
                'nullable',
                'integer',
            ],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->user()?->hasRole(RoleName::Admin) || $validator->errors()->has('organizer_id')) {
                    return;
                }

                $isOrganizer = User::query()
                    ->role(RoleName::Organizer->value)
                    ->whereKey($this->input('organizer_id'))
                    ->exists();

                if (! $isOrganizer) {
                    $validator->errors()->add('organizer_id', 'O organizador informado não existe.');
                }
            },
        ];
    }
}

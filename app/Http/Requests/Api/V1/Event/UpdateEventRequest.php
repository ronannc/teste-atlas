<?php

namespace App\Http\Requests\Api\V1\Event;

use App\Concerns\RequiresAtLeastOneField;
use App\Models\Event;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class UpdateEventRequest extends FormRequest
{
    use RequiresAtLeastOneField;

    private const FIELDS = ['name', 'description', 'venue', 'starts_at', 'sales_open_at'];

    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('event'));
    }

    /**
     * Todos os campos são opcionais, mas ao menos um deve vir. Depois que a venda abre, só `name`,
     * `description` e `venue` podem mudar (`starts_at` e `sales_open_at` travam).
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            /** Local do evento. */
            'venue' => ['sometimes', 'required', 'string', 'max:255'],
            /**
             * Início do evento. Se for alterado, deve estar no futuro. ISO 8601 (gravado em UTC).
             *
             * @example 2027-03-20T21:00:00-03:00
             */
            'starts_at' => ['sometimes', 'required', 'date'],
            /**
             * Abertura da venda, sempre anterior ao início do evento.
             *
             * @example 2027-02-01T12:00:00-03:00
             */
            'sales_open_at' => ['sometimes', 'required', 'date'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->requireAtLeastOne($validator, self::FIELDS)) {
                    return;
                }

                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if (! $this->has('starts_at')) {
                    return;
                }

                /** @var Event $event */
                $event = $this->route('event');

                $startsAt = Carbon::parse($this->input('starts_at'))->utc();

                // Reenviar o início que já está gravado é aceito; mudá-lo exige uma data futura.
                if (! $startsAt->equalTo($event->starts_at) && $startsAt->lte(Carbon::now())) {
                    $validator->errors()->add('starts_at', 'O início do evento deve estar no futuro.');
                }
            },
        ];
    }
}

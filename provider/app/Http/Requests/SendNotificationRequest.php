<?php

namespace App\Http\Requests;

use App\Enums\NotificationType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SendNotificationRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'to' => ['required', 'email', 'max:255'],
            'type' => ['required', Rule::enum(NotificationType::class)],
            'data' => ['required', 'array'],
            'data.event_name' => ['required', 'string', 'max:255'],
            'data.venue' => ['nullable', 'string', 'max:255'],
            'data.starts_at' => ['nullable', 'date'],
            // Um e-mail por compra, com todos os ingressos dela. Só o tipo `ticket_issued` exige a lista.
            'data.tickets' => [
                Rule::requiredIf(fn () => $this->input('type') === NotificationType::TicketIssued->value),
                'array',
                'min:1',
            ],
            'data.tickets.*.code' => ['required', 'string', 'max:100'],
            'data.tickets.*.label' => ['nullable', 'string', 'max:50'],
            'data.tickets.*.sector_name' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function notificationType(): NotificationType
    {
        return NotificationType::from($this->validated('type'));
    }
}

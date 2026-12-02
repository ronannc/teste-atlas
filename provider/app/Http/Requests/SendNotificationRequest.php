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
            'data.ticket_code' => [
                Rule::requiredIf(fn () => $this->input('type') === NotificationType::TicketIssued->value),
                'nullable',
                'string',
                'max:100',
            ],
        ];
    }

    public function notificationType(): NotificationType
    {
        return NotificationType::from($this->validated('type'));
    }
}

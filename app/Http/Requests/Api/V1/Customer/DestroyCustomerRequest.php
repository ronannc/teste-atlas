<?php

namespace App\Http\Requests\Api\V1\Customer;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class DestroyCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('customers.delete', $this->route('customer'));
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            /** Senha atual. Obrigatória quando o PRÓPRIO cliente se remove. O admin não precisa informar. */
            'password' => $this->isSelf() ? ['required', 'string', 'current_password:sanctum'] : [],
        ];
    }

    private function isSelf(): bool
    {
        return $this->user()?->is($this->route('customer')) ?? false;
    }
}

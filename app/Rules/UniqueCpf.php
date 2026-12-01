<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Um CPF por conta: compara pelo hash, nunca pelo valor em claro. */
class UniqueCpf implements ValidationRule
{
    public function __construct(private readonly ?int $ignoreUserId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $digits = User::normalizeCpf(is_string($value) ? $value : null);

        if ($digits === null) {
            return;
        }

        $exists = User::query()
            ->where('cpf_hash', User::hashCpf($digits))
            ->when($this->ignoreUserId, fn ($query, $id) => $query->whereKeyNot($id))
            ->exists();

        if ($exists) {
            $fail('Este CPF já está em uso.');
        }
    }
}

<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidCpf implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::isValid(is_string($value) ? $value : null)) {
            $fail('O campo :attribute não é um CPF válido.');
        }
    }

    public static function isValid(?string $cpf): bool
    {
        $digits = User::normalizeCpf($cpf);

        if ($digits === null || strlen($digits) !== 11 || preg_match('/^(\d)\1{10}$/', $digits)) {
            return false;
        }

        for ($length = 9; $length <= 10; $length++) {
            $sum = 0;

            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $digits[$i] * ($length + 1 - $i);
            }

            if ((int) $digits[$length] !== (($sum * 10) % 11) % 10) {
                return false;
            }
        }

        return true;
    }
}

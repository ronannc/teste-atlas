<?php

namespace App\Concerns;

/**
 * CPF protegido (LGPD): guardado criptografado em `cpf` (cast `encrypted`) e acompanhado de
 * `cpf_hash`, que permite unicidade e busca sem expor o valor. Fora do banco, só circula mascarado.
 */
trait HasProtectedCpf
{
    /** Remove tudo que não é dígito. */
    public static function normalizeCpf(?string $cpf): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $cpf);

        return $digits === '' ? null : $digits;
    }

    /** HMAC-SHA256 do CPF normalizado, com a chave da aplicação. */
    public static function hashCpf(string $digits): string
    {
        return hash_hmac('sha256', $digits, (string) config('app.key'));
    }

    /** Define (ou remove, com null) o CPF, mantendo o hash em sincronia. */
    public function setCpf(?string $cpf): void
    {
        $digits = self::normalizeCpf($cpf);

        $this->cpf = $digits;
        $this->cpf_hash = $digits === null ? null : self::hashCpf($digits);
    }

    public function hasCpf(): bool
    {
        return $this->cpf_hash !== null;
    }

    /** Ex.: 12345678909 => ***.456.789-** */
    public function maskedCpf(): ?string
    {
        $digits = $this->hasCpf() ? self::normalizeCpf($this->cpf) : null;

        if ($digits === null) {
            return null;
        }

        return '***.'.substr($digits, 3, 3).'.'.substr($digits, 6, 3).'-**';
    }
}

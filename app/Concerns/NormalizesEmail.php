<?php

namespace App\Concerns;

/**
 * Para FormRequests: grava o e-mail em minúsculas e sem espaços nas pontas antes de validar,
 * então a unicidade e o login não dependem de como o cliente digitou.
 */
trait NormalizesEmail
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
    }
}

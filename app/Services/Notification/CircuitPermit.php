<?php

namespace App\Services\Notification;

/**
 * Licença para uma chamada ao provedor. `$probe` é a chamada de prova do circuito meio aberto.
 */
final readonly class CircuitPermit
{
    public function __construct(public bool $probe) {}
}

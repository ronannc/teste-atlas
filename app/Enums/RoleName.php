<?php

namespace App\Enums;

/**
 * Roles do sistema (Spatie laravel-permission). O valor é o nome gravado em `roles.name`.
 */
enum RoleName: string
{
    /** Perfil master: todas as permissões do sistema. */
    case Admin = 'admin';

    /** Cadastra e gerencia os próprios eventos e mapas de assentos. */
    case Organizer = 'organizer';

    /** Lista assentos, reserva, compra e vê só as próprias compras. */
    case Customer = 'customer';
}

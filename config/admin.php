<?php

// Credenciais do primeiro administrador (seeder e comando app:create-admin).
// Valores de desenvolvimento: troque-os em qualquer ambiente real.
return [
    'name' => env('ADMIN_NAME', 'Administrador'),
    'email' => env('ADMIN_EMAIL'),
    'password' => env('ADMIN_PASSWORD'),
];

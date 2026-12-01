<?php

// Sobrescreve apenas o que difere do padrão do Laravel Boost (o restante vem do pacote).
return [
    // Diretriz de deploy no Laravel Cloud: fora do escopo do teste.
    'guidelines' => [
        'exclude' => ['deployments'],
    ],

    // Skills que não servem a esta API (sem front-end e sem deploy no Laravel Cloud).
    // As skills próprias em .ai/skills nunca são excluídas.
    'skills' => [
        'exclude' => [
            'tailwindcss-development',
            'deploying-to-cloud',
        ],
    ],
];

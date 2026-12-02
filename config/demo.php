<?php

/* La autorización del seeder se pasa solo a su proceso de pruebas; nunca se conserva en config:cache. */
return [
    'contrasena' => env('SIGO_DEMO_CONTRASENA'),
    'seed_autorizado' => env('SIGO_DEMO_SEED_AUTORIZADO') === 'si',
];

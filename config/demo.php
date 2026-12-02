<?php

/*
 * Datos demostrativos (solo entornos locales o de pruebas; los seeders se niegan a ejecutarse en producción).
 * La contraseña de las cuentas demo nunca se versiona: se toma de la variable de proceso SIGO_DEMO_CONTRASENA o, si no
 * existe, el seeder genera una aleatoria y la escribe solo en storage/app/private/demo-credenciales.txt (ignorado).
 */
return [
    'contrasena' => env('SIGO_DEMO_CONTRASENA'),
];

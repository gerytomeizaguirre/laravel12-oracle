<?php

// Este arranque no carga Laravel ni el .env local. Fija valores del proceso de pruebas.
require __DIR__.'/../vendor/autoload.php';

$valores = [
    'APP_ENV' => 'testing',
    'APP_KEY' => 'base64:'.base64_encode(str_repeat('t', 32)),
    'APP_URL' => 'http://localhost',
    'APP_CONFIG_CACHE' => __DIR__.'/cache-no-utilizable.php',
    'APP_ROUTES_CACHE' => __DIR__.'/rutas-no-utilizables.php',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'DB_URL' => '',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'array',
    'BCRYPT_ROUNDS' => '4',
];

foreach (['APP_CONFIG_CACHE', 'APP_ROUTES_CACHE'] as $clave) {
    if (is_file($valores[$clave])) {
        throw new RuntimeException('El arranque de pruebas no admite configuración o rutas cacheadas.');
    }
}

foreach ($valores as $clave => $valor) {
    putenv($clave.'='.$valor);
    $_ENV[$clave] = $_SERVER[$clave] = $valor;
}

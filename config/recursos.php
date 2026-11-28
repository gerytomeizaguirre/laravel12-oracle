<?php

/*
 * M9 / E2.3B.2: concurrencia del alta de reservas (CrearReserva). Valores fijos, sin variables de entorno: cambiarlos
 * exige un cambio de código revisado y una nueva medición contra el motor de producción.
 *
 * - intentos_interbloqueo: intentos totales de la transacción ante un interbloqueo MySQL 1213 (SQLSTATE 40001)
 *   en el nivel superior. Una espera agotada 1205 nunca se repite.
 * - espera_bloqueo_segundos: innodb_lock_wait_timeout de la sesión solo mientras dura el alta, restaurado después.
 *   Laboratorio Percona 8.4 (E2.2C/E2.3A, 3120 esperas medidas): p99 395,6 ms y máximo 1,34 s con pausas
 *   artificiales de 250 ms; sin pausas, p99 163,9 ms y máximo 218,5 ms. 5 s deja casi 4 veces el peor caso medido.
 */
return [
    'reservas' => [
        'intentos_interbloqueo' => 3,
        'espera_bloqueo_segundos' => 5,
    ],
];

<?php

/*
 * M6.2: programación preventiva. Valores fijos, sin variables de entorno: activar la ejecución automática exige un
 * cambio de código revisado, no una variable olvidada en un servidor.
 *
 * - programacion_automatica: si es false, la tarea del Laravel Scheduler queda registrada pero no se ejecuta.
 *   El comando `sigo:programar-mantenimiento` siempre puede ejecutarse a mano. Además, ningún entorno tiene
 *   configurado `schedule:run` en cron.
 * - anticipacion_dias: ventana provisional (pendiente de ratificación con D-08) entre la generación de la orden
 *   en borrador y su fecha programada, para que haya tiempo de planificarla y autorizarla (M5.3).
 * - maximo_por_plan: tope de ocurrencias por plan en una ejecución (protección ante series diarias).
 */
return [
    'programacion_automatica' => false,
    'anticipacion_dias' => 14,
    'maximo_por_plan' => 31,
];

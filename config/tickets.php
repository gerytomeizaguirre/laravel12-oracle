<?php

/*
 * M7 / B-19 (D-07 §4.2): parámetros de tickets. Valores fijos, sin variables de entorno: cambiarlos exige un cambio de
 * código revisado.
 *
 * - reapertura_solicitante.dias: plazo durante el cual el solicitante puede pedir la reapertura de un ticket cerrado,
 *   contado en días de 24 horas continuas desde el cierre verificado (`cerrado_at`). D-07 lo declara configurable y
 *   propone 7 días; el valor es un parámetro institucional pendiente de ratificar por el asesor
 *   (CIERRE_FUNCIONAL_SIGO_1_1.md §4).
 */
return [
    'reapertura_solicitante' => [
        'dias' => 7,
    ],
];

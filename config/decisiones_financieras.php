<?php

/*
 * B-08 (D-20 a D-25): decisiones funcionales o institucionales todavía sin ratificar. Valores fijos, sin variables de
 * entorno: activar o cambiar un procedimiento exige un cambio de código revisado y la decisión registrada, no una
 * variable en un servidor. `null` significa «pendiente» y aplica siempre la opción más protectora.
 *
 * - d21_excluir_confirmador: ¿el conciliador que confirmó un cierre queda excluido de autorizar su reapertura?
 *   null (pendiente) o true: excluido; false: no excluido. Mientras esté pendiente se aplica la exclusión como medida
 *   protectora provisional; no equivale a ratificarla.
 * - d23_facultad_ajuste_poscierre: facultad económica que autoriza un ajuste posterior al cierre de una orden terminal.
 *   null (pendiente): el procedimiento queda bloqueado y no se solicita ni se autoriza ningún ajuste. Valores admitidos
 *   cuando se ratifique: 'conciliador' (recomendación de la matriz) o 'aprobador'. Ningún otro valor lo habilita.
 * - d25_cancelada_sin_registros: tratamiento de una orden cancelada sin registros económicos. null (pendiente): SIGO
 *   solo la detecta e informa; no concede una exención ni admite un «no aplica». No hay otro valor implementado.
 */
return [
    'd21_excluir_confirmador' => null,
    'd23_facultad_ajuste_poscierre' => null,
    'd25_cancelada_sin_registros' => null,
];

<?php

/*
 * Moneda que se propone en los formularios de operaciones nuevas (contratos, presupuestos de órdenes y presupuestos
 * anuales). Código ISO 4217 del catálogo «monedas».
 *
 * «simbolo_visible»: símbolo con el que se presentan todos los importes de la interfaz y de los informes, por decisión
 * del usuario (toda la información financiera en quetzales, «Q»). Es solo presentación: los registros conservan su
 * moneda e importes originales y no se convierte nada. Dejarlo en null para mostrar el símbolo de la moneda de cada
 * registro.
 */
return [
    'predeterminada' => 'GTQ',
    'simbolo_visible' => 'Q',
];

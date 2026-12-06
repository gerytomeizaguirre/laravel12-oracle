<?php

namespace App\Support;

/**
 * Zona horaria de calendario y presentación de SIGO. Los instantes se guardan en UTC; las fechas civiles se calculan
 * y muestran en America/Tegucigalpa.
 */
final class Zona
{
    public const ZONA = 'America/Tegucigalpa';

    /**
     * E2.3D (P4): límite inferior de una columna TIMESTAMP de MySQL/Percona, en UTC (el superior es
     * 2038-01-19 03:14:07 UTC). Los instantes que escribe el usuario se validan contra este límite: fuera de rango,
     * Percona rechaza la escritura aunque SQLite la acepte.
     */
    public const INSTANTE_MINIMO_UTC = '1970-01-01 00:00:01';

    /** Fecha civil de hoy (Y-m-d) en la zona de SIGO. */
    public static function hoy(): string
    {
        return now(self::ZONA)->toDateString();
    }
}

<?php

namespace App\Enums;

/**
 * D4: actos pendientes que una designación excepcional puede autorizar. Cada uno exige una facultad concreta y se
 * identifica por su fila (y, en el gasto, por la versión del borrador, porque editarlo crea un acto distinto).
 */
enum ActoDesignacion: string
{
    case SolicitudPresupuestaria = 'solicitud_presupuestaria';
    case ConfirmacionGasto = 'confirmacion_gasto';
    case SolicitudPago = 'solicitud_pago';

    public function facultad(): FacultadEconomica
    {
        return match ($this) {
            self::SolicitudPresupuestaria, self::SolicitudPago => FacultadEconomica::Aprobador,
            self::ConfirmacionGasto => FacultadEconomica::Conciliador,
        };
    }

    public function etiqueta(): string
    {
        return match ($this) {
            self::SolicitudPresupuestaria => 'Solicitud de autorización presupuestaria',
            self::ConfirmacionGasto => 'Confirmación de gasto',
            self::SolicitudPago => 'Solicitud de autorización de pago',
        };
    }
}

<?php

namespace App\Support\Presupuestos;

use App\Enums\FacultadEconomica;
use Illuminate\Validation\ValidationException;

/**
 * B-08: lectura única de las decisiones pendientes de config/decisiones_financieras.php. Un valor ausente o no admitido
 * cuenta como «pendiente» y produce el comportamiento más protector. Ningún formulario ni usuario puede cambiarlas.
 */
final class DecisionesFinancieras
{
    /** D-21: mientras esté pendiente (null) se excluye al confirmador del cierre, como medida protectora provisional. */
    public static function excluirConfirmadorEnReapertura(): bool
    {
        return config('decisiones_financieras.d21_excluir_confirmador') !== false;
    }

    public static function d21Pendiente(): bool
    {
        return ! is_bool(config('decisiones_financieras.d21_excluir_confirmador'));
    }

    /** D-23: facultad que autoriza los ajustes poscierre; null mientras no se ratifique (procedimiento bloqueado). */
    public static function facultadAjustePoscierre(): ?FacultadEconomica
    {
        return match (config('decisiones_financieras.d23_facultad_ajuste_poscierre')) {
            'conciliador' => FacultadEconomica::Conciliador,
            'aprobador' => FacultadEconomica::Aprobador,
            default => null,
        };
    }

    public static function exigirAjustesPoscierre(string $campo = 'ajuste'): FacultadEconomica
    {
        return self::facultadAjustePoscierre() ?? throw ValidationException::withMessages([$campo => self::MOTIVO_D23]);
    }

    /** D-25: sin valor implementado, la orden cancelada sin registros solo se detecta; no se exime ni se cierra. */
    public static function d25Pendiente(): bool
    {
        return true;
    }

    public const MOTIVO_D23 = 'Los ajustes económicos posteriores al cierre están bloqueados: falta ratificar quién los autoriza (D-23). '
        .'Hasta entonces la orden conserva el cierre certificado sin cambios y no se registra ningún ajuste.';

    public const MOTIVO_D25 = 'Orden cancelada sin registros económicos. El tratamiento de este caso (exención o «no aplica» justificado) '
        .'está pendiente de decisión institucional (D-25): SIGO no concede ninguna exención y no exige ni admite un cierre financiero.';
}

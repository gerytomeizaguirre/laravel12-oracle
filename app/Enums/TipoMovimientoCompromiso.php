<?php

namespace App\Enums;

/** M10.2: movimientos del historial de un compromiso; cada uno tiene su propio evento de auditoría. */
enum TipoMovimientoCompromiso: string
{
    case Creacion = 'creacion';
    case Activacion = 'activacion';
    case Incremento = 'incremento';
    case Reduccion = 'reduccion';
    case Liberacion = 'liberacion';
    case Cancelacion = 'cancelacion';
    case VinculoContrato = 'vinculo_contrato';
    // B-07: declaración de cumplimiento y liberación complementaria de un compromiso cumplido.
    case Cumplimiento = 'cumplimiento';
    case LiberacionComplementaria = 'liberacion_complementaria';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Creacion => 'Registro (propuesto)',
            self::Activacion => 'Activación',
            self::Incremento => 'Incremento',
            self::Reduccion => 'Reducción',
            self::Liberacion => 'Liberación',
            self::Cancelacion => 'Cancelación',
            self::VinculoContrato => 'Vínculo con contrato',
            self::Cumplimiento => 'Cumplimiento',
            self::LiberacionComplementaria => 'Liberación complementaria',
        };
    }

    public function evento(): string
    {
        return match ($this) {
            self::Creacion => 'compromiso.creado',
            self::Activacion => 'compromiso.activado',
            self::Incremento => 'compromiso.incrementado',
            self::Reduccion => 'compromiso.reducido',
            self::Liberacion => 'compromiso.liberado',
            self::Cancelacion => 'compromiso.cancelado',
            self::VinculoContrato => 'compromiso.contrato_vinculado',
            self::Cumplimiento => 'compromiso.cumplido',
            self::LiberacionComplementaria => 'compromiso.liberacion_complementaria',
        };
    }
}

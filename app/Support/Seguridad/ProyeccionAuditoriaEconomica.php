<?php

namespace App\Support\Seguridad;

use App\Enums\Rol;
use App\Enums\TipoAutorizacion;
use App\Models\User;

/** La bitácora original permanece íntegra; esta proyección limita su lectura administrativa. */
final class ProyeccionAuditoriaEconomica
{
    private const TIPOS = ['presupuesto', 'compromiso', 'gasto', 'pago', 'conciliacion', 'cierre_financiero', 'contrato'];

    public function para(User $lector, object $evento): object
    {
        if ($lector->rolDefinido() !== Rol::Administrador) {
            return $evento;
        }

        $valores = json_decode((string) ($evento->valores ?? ''), true) ?: [];
        $economico = in_array($evento->entidad_tipo ?? null, self::TIPOS, true)
            || str_starts_with((string) $evento->accion, 'usuario.designacion_economica_')
            || (($valores['reporte'] ?? null) === 'economico')
            || (($valores['solicitud_tipo'] ?? null) === TipoAutorizacion::Presupuestaria->value);
        if (! $economico) {
            return $evento;
        }

        $proyectado = clone $evento;
        $proyectado->accion = 'economia.actividad';
        $proyectado->campos = '[]';
        $proyectado->valores = null;

        return $proyectado;
    }
}

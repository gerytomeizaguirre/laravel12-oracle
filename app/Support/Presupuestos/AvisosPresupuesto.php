<?php

namespace App\Support\Presupuestos;

use App\Enums\Rol;
use App\Models\MovimientoPresupuesto;
use App\Models\PresupuestoAnual;
use App\Models\User;
use App\Notifications\AvisoInterno;

/**
 * Aviso de supervisión (campana) de cada compromiso, gasto o ingreso del presupuesto anual: llega a los
 * administradores y auditores activos, que consultan el presupuesto sin ejecutar actos operativos. Idempotente por
 * movimiento y destinatario. Se llama después de confirmar la transacción.
 */
class AvisosPresupuesto
{
    public function movimiento(MovimientoPresupuesto $movimiento): int
    {
        $movimiento->loadMissing(['infraestructura:id,codigo,nombre', 'presupuesto.moneda']);
        $presupuesto = $movimiento->presupuesto;
        $mensaje = $movimiento->referencia.' · '.$movimiento->tipo->etiqueta().' · '.$movimiento->descripcion.' · '
            .PresupuestoAnual::formato(PresupuestoAnual::centavos($movimiento->monto), $presupuesto->moneda)
            .' · '.($movimiento->infraestructura?->nombre ?? 'Institucional');
        $enviados = 0;
        $destinatarios = User::query()->where('activo', true)->whereIn('rol', [Rol::Administrador->value, Rol::Auditor->value])->get();
        foreach ($destinatarios as $usuario) {
            if (! $usuario->puedeAcceder()) {
                continue;
            }
            $usuario->notify(new AvisoInterno('presupuesto.movimiento', "presupuesto.movimiento:{$movimiento->id}:{$usuario->id}",
                'Movimiento del presupuesto '.$presupuesto->anio, mb_substr($mensaje, 0, 400), 'presupuesto_anual', $presupuesto->id));
            $enviados++;
        }

        return $enviados;
    }
}

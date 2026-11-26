<?php

namespace App\Queries\Proyectos;

use App\Actions\Proyectos\ValidarCoordinadorProyecto;
use App\Enums\EstadoActividad;
use App\Models\Actividad;
use App\Models\Proyecto;
use Illuminate\Support\Collection;

/**
 * M8.3: opciones dependientes del proyecto para entregables y asignaciones. Es una ayuda visual: GestionCronograma y
 * GestionAsignaciones revalidan todo sobre filas bloqueadas, de modo que un ID manipulado se rechaza igualmente.
 */
class OpcionesEjecutores
{
    /** Personal institucional apto (misma regla que el coordinador). */
    public function internos(Proyecto $proyecto): Collection
    {
        $orden = $proyecto->operacion;
        if ($orden->proceso_id === null) {
            return collect();
        }

        return $orden->proceso->usuarios()->wherePivot('activo', true)->orderBy('name')->get()
            ->filter(fn ($usuario) => ValidarCoordinadorProyecto::apto($usuario, $orden))->values();
    }

    /** Pares contrato–proveedor del proyecto que admiten asignaciones: contrato no terminado ni cancelado, proveedor activo. */
    public function externos(Proyecto $proyecto): Collection
    {
        return $proyecto->contratos()->with('proveedores')->orderBy('codigo')->get()
            ->filter(fn ($contrato) => $contrato->admiteAsignaciones())
            ->flatMap(fn ($contrato) => $contrato->proveedores->where('activo', true)->map(fn ($proveedor) => (object) [
                'valor' => $contrato->id.':'.$proveedor->id,
                'etiqueta' => "{$proveedor->razon_social} · {$contrato->codigo} ({$contrato->estado->etiqueta()}, "
                    .$contrato->fecha_inicio->format('d/m/Y').' – '.$contrato->fecha_vencimiento->format('d/m/Y').')',
            ]))->values();
    }

    /** Actividades M5 vigentes de la orden central que pueden vincularse a un entregable. */
    public function actividades(Proyecto $proyecto): Collection
    {
        return Actividad::query()->where('operacion_id', $proyecto->operacion_id)
            ->where('estado', '!=', EstadoActividad::Cancelada->value)->with('responsable:id,name')
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'responsable_id']);
    }
}

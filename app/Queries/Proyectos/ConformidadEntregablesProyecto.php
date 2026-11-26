<?php

namespace App\Queries\Proyectos;

use App\Contracts\Proyectos\ControlConformidadEntregables;
use App\Enums\EstadoPlanificacion;
use App\Enums\EstadoRecepcionEntregable;
use App\Enums\EstadoRequisito;
use App\Enums\ResultadoVerificacionEntregable;
use App\Models\EntregableProyecto;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Support\Operaciones\RequisitoCierre;
use Illuminate\Database\Eloquent\Collection;

/**
 * M8.4 (RF-069): estado de recepción de los entregables vigentes y requisito M8 de la recepción técnica global M5.
 *
 * - El estado de cada entregable se deriva de su última presentación: sin presentación → pendiente; sin decisión →
 *   presentado; devuelta → devuelto; conforme → conforme.
 * - La conformidad cuenta solo si se emitió sobre la versión y el criterio de aceptación vigentes del entregable. Las
 *   condiciones de vigencia se comprobaron y guardaron al verificar: no se reevalúan después (un contrato terminado o un
 *   proveedor desactivado tras la aceptación no la anulan), y tampoco se presume que sigan vigentes hoy.
 * - Sin hitos o con hitos sin entregables vigentes el requisito es «no verificable»; una colección vacía nunca cumple.
 * - Cumplido solo retira el bloqueo de M8: la recepción global sigue siendo una decisión M5 independiente.
 */
class ConformidadEntregablesProyecto implements ControlConformidadEntregables
{
    private const CLAVE = 'entregables_proyecto';

    private const ETIQUETA = 'Entregables conformes (M8.4)';

    public function requisito(Operacion $operacion): ?RequisitoCierre
    {
        $proyecto = $operacion->proyecto()->first();
        if ($proyecto === null) {
            return null;
        }
        $hitos = $proyecto->hitos()->where('estado', EstadoPlanificacion::Planificado->value)->pluck('id');
        $entregables = $this->vigentes($proyecto);
        if ($hitos->isEmpty()) {
            return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::NoVerificable,
                'el proyecto no tiene hitos vigentes: no puede verificarse la conformidad de sus entregables.');
        }
        if ($entregables->isEmpty() || $hitos->contains(fn ($id) => ! $entregables->contains('hito_id', $id))) {
            return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::NoVerificable,
                'hay hitos sin entregables vigentes: falta trabajo identificable con el que verificar la conformidad.');
        }
        $grupos = $entregables->groupBy(fn (EntregableProyecto $e) => $this->estado($e)->value);
        if ($grupos->keys()->all() === [EstadoRecepcionEntregable::Conforme->value]) {
            return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::Cumplido,
                "los {$entregables->count()} entregables vigentes tienen verificación independiente conforme sobre su versión y criterio vigentes. "
                .'La recepción técnica global de la orden sigue siendo una decisión M5 aparte.');
        }
        $partes = collect([EstadoRecepcionEntregable::Pendiente, EstadoRecepcionEntregable::Presentado, EstadoRecepcionEntregable::Devuelto])
            ->filter(fn ($estado) => $grupos->has($estado->value))
            ->map(fn ($estado) => mb_strtolower($estado->plural()).': '.$grupos[$estado->value]->pluck('codigo')->join(', '));

        return new RequisitoCierre(self::CLAVE, self::ETIQUETA, EstadoRequisito::Pendiente,
            'entregables sin conformidad vigente ('.$partes->join('; ').').');
    }

    public function huella(Operacion $operacion): ?array
    {
        $proyecto = $operacion->proyecto()->first();

        return $proyecto === null ? null : $this->vigentes($proyecto)->map(function (EntregableProyecto $e) {
            $ultima = $e->presentaciones->first();

            return [$e->id, $e->version, CondicionesEjecutorEntregable::huellaCriterio($e), $ultima?->id, $ultima?->decision?->id,
                $ultima?->decision?->decision?->value];
        })->values()->all();
    }

    /** Estado de recepción; requiere las presentaciones cargadas en orden descendente (ver vigentes()). */
    public function estado(EntregableProyecto $entregable): EstadoRecepcionEntregable
    {
        $ultima = $entregable->presentaciones->sortByDesc('numero')->first();
        if ($ultima === null) {
            return EstadoRecepcionEntregable::Pendiente;
        }
        $decision = $ultima->decision;
        if ($decision?->decision === ResultadoVerificacionEntregable::Conforme
            && ($decision->entregable_version !== $entregable->version || $decision->criterio_hash !== CondicionesEjecutorEntregable::huellaCriterio($entregable))) {
            // Conformidad emitida sobre otra versión o criterio: no se presume vigente.
            return EstadoRecepcionEntregable::Pendiente;
        }

        return $ultima->estadoRecepcion();
    }

    /** @return array<string, int> conteo por estado de recepción de los entregables vigentes (sin cifras financieras). */
    public function resumen(Proyecto $proyecto): array
    {
        $conteo = array_fill_keys(array_map(fn ($e) => $e->value, EstadoRecepcionEntregable::cases()), 0);
        foreach ($this->vigentes($proyecto) as $entregable) {
            $conteo[$this->estado($entregable)->value]++;
        }

        return $conteo;
    }

    /** @return Collection<int, EntregableProyecto> entregables vigentes de hitos vigentes, con su historial de presentaciones. */
    public function vigentes(Proyecto $proyecto): Collection
    {
        return EntregableProyecto::query()->where('proyecto_id', $proyecto->id)
            ->where('estado', EstadoPlanificacion::Planificado->value)
            ->whereHas('hito', fn ($h) => $h->where('estado', EstadoPlanificacion::Planificado->value))
            ->with(['presentaciones' => fn ($q) => $q->orderByDesc('numero')->with('decision')])
            ->orderBy('id')->get();
    }
}

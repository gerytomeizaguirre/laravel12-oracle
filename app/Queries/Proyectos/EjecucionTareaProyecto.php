<?php

namespace App\Queries\Proyectos;

use App\Enums\EstadoActividad;
use App\Enums\EstadoAutorizacion;
use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\TareaTrabajo;
use App\Queries\Operaciones\AutorizacionOrden;

/**
 * Etapa 3 de docs/RELACION_PROYECTOS_ORDENES_TAREAS.md (R1, R2, R4, R9): punto único de decisión sobre si una tarea de
 * proyecto puede ejecutarse ahora (iniciar, registrar avance o comentario, adjuntar evidencia o completar).
 *
 * Exige, a la vez: orden central no terminal y en ejecución, tarea no completada, actividad vinculada de esa misma orden
 * en ejecución, fecha prevista dentro del período vigente de la actividad y autorización técnica Aprobada sobre el
 * alcance vigente según AutorizacionOrden (sin recalcular ni modificar su huella). SinControl no exime (D3), como en
 * PresentarEntregable. Quién puede actuar lo deciden las Policies; esto decide si el trabajo puede ejecutarse.
 * Las tareas de mantenimiento no se evalúan aquí.
 */
class EjecucionTareaProyecto
{
    public function __construct(private AutorizacionOrden $autorizacion) {}

    /**
     * Motivo legible por el que la tarea no puede ejecutarse; null si puede. $orden y $actividad deben ser las filas
     * vigentes (bloqueadas dentro de una transacción al escribir); si se omiten se leen ahora de la base de datos.
     */
    public function impedimento(TareaTrabajo $tarea, ?Operacion $orden = null, ?Actividad $actividad = null, ?EstadoAutorizacion $autorizacion = null): ?string
    {
        if ($tarea->proyecto_id === null) {
            return null;
        }
        $orden ??= Operacion::query()->find(Proyecto::query()->whereKey($tarea->proyecto_id)->value('operacion_id'));
        if ($orden === null) {
            return 'La orden del proyecto no está disponible: la tarea solo puede consultarse.';
        }
        // Orden finalizada o cancelada y tarea completada (etapa 1).
        if ($motivo = $tarea->impedimentoEjecucionProyecto($orden)) {
            return $motivo;
        }
        if ($tarea->actividad_id === null) {
            return 'Esta tarea necesita vincularse a una actividad de la orden central para poder ejecutarse.';
        }
        if ($orden->estado !== EstadoOperacion::EnEjecucion) {
            return $orden->estado === EstadoOperacion::EnRevision
                ? 'La orden del proyecto está en revisión: no admite registrar trabajo. Para continuar, el supervisor debe devolverla a ejecución.'
                : 'La orden del proyecto todavía no está en ejecución. Los trabajos podrán registrarse cuando se autorice e inicie.';
        }
        if ($motivo = $this->motivoAutorizacion($autorizacion ?? $this->autorizacion->estado($orden))) {
            return $motivo;
        }
        $actividad ??= Actividad::query()->find($tarea->actividad_id);

        return $this->motivoActividad($tarea, $orden, $actividad);
    }

    /**
     * Motivos para mostrar en listados, sin consultas por tarea: la autorización se evalúa una vez por orden y la
     * actividad y la orden se toman de las relaciones cargadas (`proyecto.operacion` con `estado` y `actividad` con
     * `operacion_id`, `estado` y fechas). Solo informa a la interfaz: las escrituras vuelven a comprobar con filas bloqueadas.
     *
     * @param  iterable<TareaTrabajo>  $tareas
     * @return array<int, string> motivo por id de tarea de proyecto bloqueada
     */
    public function motivos(iterable $tareas): array
    {
        $porOrden = [];
        $motivos = [];
        foreach ($tareas as $tarea) {
            if ($tarea->proyecto_id === null || $tarea->trashed()) {
                continue;
            }
            $orden = $tarea->proyecto?->operacion;
            $estado = null;
            if ($orden !== null && array_key_exists('estado', $orden->getAttributes()) && $orden->estado === EstadoOperacion::EnEjecucion) {
                $estado = $porOrden[$orden->id] ??= $this->autorizacion->estado($orden);
            }
            $actividad = $tarea->relationLoaded('actividad') ? $tarea->actividad : null;
            if ($motivo = $this->impedimento($tarea, $orden, $actividad, $estado)) {
                $motivos[$tarea->id] = $motivo;
            }
        }

        return $motivos;
    }

    /** Relaciones que necesitan motivos() para no consultar por tarea. */
    public static function relaciones(): array
    {
        return ['actividad:id,codigo,nombre,operacion_id,estado,fecha_inicio,fecha_limite'];
    }

    private function motivoAutorizacion(EstadoAutorizacion $estado): ?string
    {
        return match ($estado) {
            EstadoAutorizacion::Aprobada => null,
            EstadoAutorizacion::Pendiente => 'La autorización técnica de la orden del proyecto está pendiente de decisión. Los trabajos podrán registrarse cuando sea aprobada.',
            EstadoAutorizacion::Desactualizada => 'La autorización técnica perdió vigencia porque el alcance cambió. Se requiere una nueva aprobación antes de continuar los trabajos.',
            EstadoAutorizacion::Devuelta => 'La autorización técnica fue devuelta para corregir la planificación. El supervisor del proyecto debe ajustarla y reenviarla.',
            EstadoAutorizacion::Rechazada => 'La autorización técnica fue rechazada: no se pueden registrar trabajos con el alcance actual.',
            EstadoAutorizacion::SinControl => 'La orden del proyecto no tiene una autorización técnica registrada. El supervisor del proyecto debe solicitarla para continuar los trabajos.',
            default => 'La orden del proyecto todavía no está autorizada para ejecución. El supervisor del proyecto debe enviarla a autorización.',
        };
    }

    private function motivoActividad(TareaTrabajo $tarea, Operacion $orden, ?Actividad $actividad): ?string
    {
        // Defensa: el vínculo se validó al guardarlo; un vínculo ajeno nunca habilita la ejecución.
        if ($actividad === null || (int) $actividad->operacion_id !== (int) $orden->id) {
            return 'Esta tarea necesita vincularse a una actividad de la orden central para poder ejecutarse.';
        }
        if ($actividad->estado === EstadoActividad::Pendiente) {
            return 'La actividad vinculada todavía no está en ejecución. Debe iniciarse antes de registrar avances en sus tareas.';
        }
        if ($actividad->estado !== EstadoActividad::EnEjecucion) {
            return 'La actividad vinculada ya no permite registrar avances ('.mb_strtolower($actividad->estado->etiqueta()).').';
        }
        $fecha = $tarea->fecha_prevista->format('Y-m-d');
        if ($fecha < $actividad->fecha_inicio->format('Y-m-d') || $fecha > $actividad->fecha_limite->format('Y-m-d')) {
            return 'La fecha prevista de la tarea quedó fuera del período de la actividad vinculada. Corrige la planificación antes de continuar.';
        }

        return null;
    }
}

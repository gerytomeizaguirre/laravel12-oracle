<?php

namespace App\Support\Mantenimientos;

use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Notifications\AvisoInterno;

/**
 * Avisos internos (campana) de tareas propias: las de hoy y las atrasadas. El Supervisor recibe además las tareas
 * atrasadas de los mantenimientos que supervisa. La clave de idempotencia evita duplicados: una tarea atrasada avisa
 * una sola vez a cada destinatario; una tarea de hoy, una vez por día. Sin push ni canales externos.
 */
class AvisosTareas
{
    public function sincronizar(User $usuario): int
    {
        if (! $usuario->puedeAcceder()) {
            return 0;
        }
        $hoy = now(Operacion::ZONA)->toDateString();
        $tareas = TareaTrabajo::query()->asignadaA($usuario->id)->where('estado', '!=', EstadoTareaTrabajo::Completada->value)
            ->whereDate('fecha_prevista', '<=', $hoy)->with(['mantenimiento:id,codigo', 'proyectoInfraestructura:id,codigo'])->limit(50)->get();
        $enviados = 0;
        foreach ($tareas as $tarea) {
            $atrasada = $tarea->fecha_prevista->toDateString() < $hoy;
            [$tipo, $clave, $titulo] = $atrasada
                ? ['tarea.atrasada', "tarea.atrasada:{$tarea->id}:{$usuario->id}", 'Tarea atrasada']
                : ['tarea.hoy', "tarea.hoy:{$tarea->id}:{$usuario->id}:{$hoy}", 'Tarea para hoy'];
            [$entidadTipo, $entidadId] = $tarea->mantenimiento_id ? ['mantenimiento', $tarea->mantenimiento_id] : ['proyecto_infraestructura', (int) $tarea->proyecto_infraestructura_id];
            $usuario->notify(new AvisoInterno($tipo, $clave, $titulo,
                mb_substr($tarea->descripcion, 0, 200).' · '.$tarea->contexto().' · prevista '.$tarea->fecha_prevista->format('d/m/Y'),
                $entidadTipo, $entidadId));
            $enviados++;
        }

        if ($usuario->rolDefinido() === Rol::Supervisor) {
            $supervisadas = TareaTrabajo::query()->where('estado', '!=', EstadoTareaTrabajo::Completada->value)
                ->whereDate('fecha_prevista', '<', $hoy)->where('responsable_id', '!=', $usuario->id)
                ->whereHas('mantenimiento', fn ($m) => $m->where('supervisor_id', $usuario->id))
                ->with(['mantenimiento:id,codigo', 'responsable:id,name'])->limit(50)->get();
            foreach ($supervisadas as $tarea) {
                $usuario->notify(new AvisoInterno('tarea.atrasada', "tarea.atrasada:{$tarea->id}:{$usuario->id}", 'Tarea atrasada en tu supervisión',
                    mb_substr($tarea->descripcion, 0, 160).' · '.$tarea->contexto().' · responsable '.($tarea->responsable?->name ?? 'sin asignar')
                    .' · prevista '.$tarea->fecha_prevista->format('d/m/Y'), 'mantenimiento', (int) $tarea->mantenimiento_id));
                $enviados++;
            }
        }

        return $enviados;
    }
}

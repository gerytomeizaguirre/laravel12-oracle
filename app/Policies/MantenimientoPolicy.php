<?php

namespace App\Policies;

use App\Enums\EstadoMantenimiento;
use App\Enums\Rol;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\RevisionAsesor;

/**
 * Mantenimientos sobre activos:
 * - consultan los tres roles según Mantenimiento::visiblePara (el Operador, los que tienen tareas suyas);
 * - programa, asigna, registra costos, elimina (lógicamente) y restaura un Supervisor de la infraestructura del activo
 *   (el Administrador consulta y cancela);
 * - el Operador con tareas inicia y registra la ejecución; cada tarea la avanza solo su operador asignado.
 */
class MantenimientoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('mantenimiento.consultar');
    }

    public function view(User $actor, Mantenimiento $mantenimiento): bool
    {
        return $this->viewAny($actor) && Mantenimiento::withTrashed()->visiblePara($actor)->whereKey($mantenimiento->id)->exists();
    }

    public function create(User $actor): bool
    {
        // El Supervisor necesita una infraestructura a cargo (el financiero y el Supervisor sin infraestructura no programan).
        return ($actor->tienePermiso('mantenimiento.gestionar') && $actor->rolDefinido() === Rol::Supervisor
                && app(AlcanceInfraestructura::class)->gestionadas($actor) !== [])
            || RevisionAsesor::administrador($actor, 'mantenimientos');
    }

    /** Facultad sobre un activo concreto (también para elegirlo en el formulario). */
    public function gestionaActivo(User $actor, Activo $activo): bool
    {
        if (RevisionAsesor::administrador($actor, 'mantenimientos')) {
            return $activo->infraestructura_id !== null && $activo->activo;
        }

        if (! $this->create($actor) || ! $activo->activo) {
            return false;
        }

        // Versión reducida: solo el Supervisor en funciones de la infraestructura del activo.
        return $activo->infraestructura_id !== null && app(AlcanceInfraestructura::class)->gestiona($actor, (int) $activo->infraestructura_id);
    }

    public function update(User $actor, Mantenimiento $mantenimiento): bool
    {
        return ! $mantenimiento->trashed() && $mantenimiento->activo !== null && $this->gestionaActivo($actor, $mantenimiento->activo);
    }

    /** Fase 2: editar la programación solo mientras no ha comenzado la ejecución. */
    public function editar(User $actor, Mantenimiento $mantenimiento): bool
    {
        return $mantenimiento->estado->sinIniciar() && $this->update($actor, $mantenimiento);
    }

    /** Ajuste del asesor: cancelar lo hace el jefe (Supervisor de la infraestructura o Administrador), nunca el Operador. */
    public function cancelar(User $actor, Mantenimiento $mantenimiento): bool
    {
        return ! $mantenimiento->trashed() && ! $mantenimiento->estado->cerrado()
            && ($this->update($actor, $mantenimiento) || ($actor->puedeAcceder() && $actor->rolDefinido() === Rol::Administrador));
    }

    /** Iniciar o enviar a revisión: el Supervisor que lo gestiona, el Operador responsable o un operador de sus tareas. */
    public function ejecutar(User $actor, Mantenimiento $mantenimiento): bool
    {
        if ($mantenimiento->trashed() || $mantenimiento->estado->cerrado()) {
            return false;
        }

        return $this->update($actor, $mantenimiento)
            || ($actor->puedeAcceder() && $actor->rolDefinido() === Rol::Operador && ((int) $mantenimiento->responsable_id === $actor->id
                || $mantenimiento->tareas()->asignadaA($actor->id)->exists()));
    }

    /**
     * Eliminación lógica: solo mantenimientos no ejecutados (planificados, aprobados o cancelados) y sin movimientos presupuestarios,
     * que deben conservar su trazabilidad.
     */
    public function delete(User $actor, Mantenimiento $mantenimiento): bool
    {
        return $this->update($actor, $mantenimiento)
            && ($mantenimiento->estado->sinIniciar() || $mantenimiento->estado === EstadoMantenimiento::Cancelado)
            && ! $mantenimiento->movimientos()->exists();
    }

    public function restore(User $actor, Mantenimiento $mantenimiento): bool
    {
        return $mantenimiento->trashed() && $mantenimiento->activo !== null && $this->gestionaActivo($actor, $mantenimiento->activo);
    }
}

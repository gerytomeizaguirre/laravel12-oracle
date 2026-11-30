<?php

namespace App\Actions\Usuarios;

use App\Actions\Areas\GestionarAprobadorArea;
use App\Actions\Presupuestos\RevocarDesignacionesEconomicas;
use App\Actions\Proyectos\RevocarDesignacionesContractuales;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\CausaRevocacionDesignacion;
use App\Enums\Rol;
use App\Models\Area;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Mantiene coherentes las relaciones con áreas cuando cambia el rol, el estado o el área
 * principal de una cuenta. Debe ejecutarse dentro de la transacción del cambio y antes de guardar.
 */
class AjustarResponsabilidadesDeArea
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private GestionarAprobadorArea $aprobadores,
        private RevocarDesignacionesEconomicas $designaciones,
        private RevocarDesignacionesContractuales $designacionesContractuales,
    ) {}

    public function aplicar(User $actor, User $usuario, string $rolNuevo, bool $activoNuevo, ?int $areaNueva, string $campo): void
    {
        if ($activoNuevo && $areaNueva !== null
            && ! Area::query()->whereKey($areaNueva)->where('activo', true)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages([
                ($areaNueva !== $usuario->area_id ? 'area_id' : $campo) => 'El área principal está inactiva. Asigna un área activa antes de activar la cuenta.',
            ]);
        }

        // Un operador responsable de actividades vigentes no cambia de rol, estado ni área hasta reasignarlas:
        // el responsable debe ser un operador activo del área de la operación.
        $eraOperadorActivo = $usuario->rol === Rol::Operador->value && $usuario->activo;
        $cambiaArea = $areaNueva !== ($usuario->area_id === null ? null : (int) $usuario->area_id);
        if ($eraOperadorActivo && ($rolNuevo !== Rol::Operador->value || ! $activoNuevo || $cambiaArea)) {
            $actividades = $usuario->actividadesAsignadas()->noTerminales()->lockForUpdate()->orderBy('codigo')->pluck('codigo');
            if ($actividades->isNotEmpty()) {
                $esArea = $cambiaArea && $rolNuevo === Rol::Operador->value && $activoNuevo;
                throw ValidationException::withMessages([
                    ($esArea ? 'area_id' : $campo) => 'Es responsable de las actividades vigentes '.$actividades->take(5)->implode(', ')
                        .($actividades->count() > 5 ? '…' : '').'. Reasígnalas antes de cambiar su '.($esArea ? 'área' : 'rol o estado').'.',
                ]);
            }
        }

        $eraSupervisorActivo = $usuario->rol === Rol::Supervisor->value && $usuario->activo;
        $seguiraSiendolo = $rolNuevo === Rol::Supervisor->value && $activoNuevo;

        if (! $eraSupervisorActivo || $seguiraSiendolo) {
            return;
        }

        $responsableDe = Area::query()->where('responsable_id', $usuario->id)->where('activo', true)
            ->lockForUpdate()->orderBy('codigo')->pluck('codigo');
        if ($responsableDe->isNotEmpty()) {
            throw ValidationException::withMessages([
                $campo => 'Es responsable de las áreas activas '.$responsableDe->implode(', ').'. Asigna otro responsable antes de cambiar su rol o estado.',
            ]);
        }

        // No dejar operaciones activas sin supervisor: deben reasignarse antes.
        $operaciones = $usuario->operacionesSupervisadas()->noTerminales()->lockForUpdate()->orderBy('codigo')->pluck('codigo');
        if ($operaciones->isNotEmpty()) {
            throw ValidationException::withMessages([
                $campo => 'Supervisa las operaciones activas '.$operaciones->implode(', ').'. Asígnales otro supervisor antes de cambiar su rol o estado.',
            ]);
        }

        // D11 (causas 1 y 2): sus designaciones económicas se revocan con causa explícita. Recuperar después el rol o la
        // cuenta no las reactiva: el Administrador debe registrar designaciones nuevas.
        $this->designaciones->porUsuario($actor, $usuario, $activoNuevo
            ? CausaRevocacionDesignacion::PerdidaRol : CausaRevocacionDesignacion::CuentaInactiva);
        $this->designacionesContractuales->porUsuario($actor, $usuario, $activoNuevo
            ? 'Pérdida del rol Supervisor.' : 'Cuenta desactivada.');

        // Solo supervisores activos supervisan áreas: se retiran sus asignaciones, con auditoría.
        foreach ($usuario->areasSupervisadas()->lockForUpdate()->get() as $area) {
            $antes = $area->supervisores()->orderBy('users.id')->pluck('users.id')->map(fn ($id) => (int) $id)->all();
            $area->supervisores()->detach($usuario->id);
            $this->aprobadores->revocarPorRetiro($actor, $area, [$usuario->id]);
            $despues = array_values(array_diff($antes, [$usuario->id]));
            $valores = ['supervisores' => ['antes' => $antes, 'despues' => $despues]];
            $campos = ['supervisores'];

            if ($area->responsable_id === $usuario->id) {
                // Solo puede ocurrir en áreas inactivas: queda sin responsable hasta reasignarlo.
                $area->forceFill(['responsable_id' => null])->save();
                $campos[] = 'responsable_id';
                $valores['responsable_id'] = ['antes' => $usuario->id, 'despues' => null];
            }

            $this->auditoria->registrarArea('area.supervisor_retirado', $area, $actor, $campos, $valores, $usuario);
        }
    }
}

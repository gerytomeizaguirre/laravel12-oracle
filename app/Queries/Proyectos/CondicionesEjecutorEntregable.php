<?php

namespace App\Queries\Proyectos;

use App\Actions\Proyectos\GestionAsignaciones;
use App\Actions\Proyectos\ValidarCoordinadorProyecto;
use App\Enums\EstadoActividad;
use App\Enums\EstadoContrato;
use App\Enums\TipoEjecucion;
use App\Models\AsignacionEjecutor;
use App\Models\EntregableProyecto;
use App\Models\Operacion;
use App\Models\User;

/**
 * M8.4: condiciones de vigencia del ejecutor de un entregable, evaluadas en un momento concreto y guardadas como
 * instantánea en la presentación y en la decisión (regla provisional, pendiente de ratificar):
 *
 * - Al presentar (interno): el usuario conserva aptitud (activo, Supervisor u Operador, proceso y área de la orden)
 *   y tiene una asignación interna activa del entregable o es responsable de su actividad M5 vigente.
 * - Al presentar (externo): asignación externa activa del entregable; proveedor activo y parte del contrato; contrato
 *   del proyecto, acreditado (M8.2: formalizado, documentado, vigente hoy, partes activas) y que cubre la participación.
 * - Al verificar: el ejecutor interno sigue apto con su asignación o actividad; el externo conserva la relación
 *   asignación–proveedor–contrato del proyecto, el contrato no está cancelado ni en borrador y cubre la participación.
 *   Que el contrato haya terminado o el proveedor se haya desactivado después de entregar se registra, pero no anula
 *   el trabajo ya entregado. Una conformidad emitida nunca se reevalúa ni se borra por cambios posteriores.
 */
class CondicionesEjecutorEntregable
{
    /**
     * @return array{impedimento: ?string, condiciones: array<string, mixed>}
     */
    public function evaluar(string $momento, EntregableProyecto $entregable, Operacion $orden, ?AsignacionEjecutor $asignacion,
        ?User $ejecutorInterno): array
    {
        $condiciones = ['momento' => $momento, 'fecha' => Operacion::hoy(), 'evaluado_en' => now()->toIso8601String(),
            'entregable_version' => $entregable->version, 'criterio_hash' => self::huellaCriterio($entregable),
            'tipo_ejecucion' => $entregable->tipo_ejecucion->value];

        return $entregable->tipo_ejecucion === TipoEjecucion::Interna
            ? $this->interna($entregable, $orden, $asignacion, $ejecutorInterno, $condiciones)
            : $this->externa($momento, $entregable, $asignacion, $condiciones);
    }

    public static function huellaCriterio(EntregableProyecto $entregable): string
    {
        return hash('sha256', $entregable->criterio_aceptacion);
    }

    private function interna(EntregableProyecto $entregable, Operacion $orden, ?AsignacionEjecutor $asignacion, ?User $ejecutor, array $c): array
    {
        $actividad = $entregable->actividad;
        $porActividad = $ejecutor !== null && $actividad !== null && $actividad->estado !== EstadoActividad::Cancelada
            && (int) $actividad->operacion_id === (int) $orden->id && (int) $actividad->responsable_id === (int) $ejecutor->id;
        $porAsignacion = $ejecutor !== null && $asignacion !== null && $asignacion->activa && $asignacion->tipo === TipoEjecucion::Interna
            && (int) $asignacion->entregable_id === (int) $entregable->id && (int) $asignacion->usuario_id === (int) $ejecutor->id;
        $apto = ValidarCoordinadorProyecto::apto($ejecutor, $orden);
        $c += ['via' => $porAsignacion ? 'asignacion' : ($porActividad ? 'actividad' : null), 'asignacion_id' => $asignacion?->id,
            'actividad_id' => $porActividad ? $actividad->id : null, 'ejecutor_usuario_id' => $ejecutor?->id, 'ejecutor_apto' => $apto];

        $impedimento = match (true) {
            $ejecutor === null || (! $porAsignacion && ! $porActividad) => 'El ejecutor interno no tiene una asignación activa de este entregable ni es responsable de su actividad M5 vigente.',
            ! $apto => 'El ejecutor interno ya no está activo o perdió el alcance del proceso o del área de la orden.',
            default => null,
        };

        return ['impedimento' => $impedimento, 'condiciones' => $c];
    }

    private function externa(string $momento, EntregableProyecto $entregable, ?AsignacionEjecutor $asignacion, array $c): array
    {
        $contrato = $asignacion?->contrato;
        $proveedor = $asignacion?->proveedor;
        $periodo = $asignacion === null ? null : GestionAsignaciones::periodo($entregable->hito, $entregable,
            $asignacion->getRawOriginal('fecha_inicio'), $asignacion->getRawOriginal('fecha_fin'));
        $esParte = $contrato !== null && $proveedor !== null && $contrato->proveedores()->whereKey($proveedor->id)->exists();
        $c += [
            'asignacion_id' => $asignacion?->id, 'asignacion_activa' => (bool) $asignacion?->activa,
            'proveedor' => $proveedor === null ? null : ['id' => $proveedor->id, 'activo' => (bool) $proveedor->activo],
            'contrato' => $contrato === null ? null : ['id' => $contrato->id, 'codigo' => $contrato->codigo, 'estado' => $contrato->estado->value,
                'version' => $contrato->version, 'fecha_inicio' => $contrato->fecha_inicio->toDateString(),
                'fecha_vencimiento' => $contrato->fecha_vencimiento->toDateString(), 'acreditado_hoy' => $contrato->acreditado()],
            'participacion' => $periodo, 'proveedor_parte' => $esParte,
        ];

        $impedimento = match (true) {
            $asignacion === null || ! $asignacion->activa || $asignacion->tipo !== TipoEjecucion::Externa
                || (int) $asignacion->entregable_id !== (int) $entregable->id => 'Selecciona una asignación externa activa de este entregable.',
            $contrato === null || $proveedor === null || (int) $contrato->proyecto_id !== (int) $entregable->proyecto_id || ! $esParte => 'El proveedor no es parte de un contrato de este proyecto.',
            $momento === 'presentacion' && ! $proveedor->activo => 'El proveedor está inactivo: no puede registrarse una entrega nueva a su nombre.',
            $momento === 'presentacion' && ! $contrato->acreditado() => "El contrato {$contrato->codigo} no está acreditado hoy (formalizado, documentado, vigente y con partes activas).",
            $momento === 'verificacion' && in_array($contrato->estado, [EstadoContrato::Borrador, EstadoContrato::Cancelado], true) => "El contrato {$contrato->codigo} está ".mb_strtolower($contrato->estado->etiqueta()).': no respalda la verificación.',
            ! $contrato->cubre(...$periodo) => "La vigencia del contrato {$contrato->codigo} no cubre la participación prevista.",
            default => null,
        };

        return ['impedimento' => $impedimento, 'condiciones' => $c];
    }
}

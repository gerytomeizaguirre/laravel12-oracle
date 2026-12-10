<?php

namespace App\Actions\Mantenimientos;

use App\Actions\Presupuestos\GastoContratacionMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Models\EventoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Support\ArchivosPrivados;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Tareas de mantenimientos y de proyectos de infraestructura: crear, avanzar (con comentario y evidencia), corregir,
 * reasignar, asignar operadores, eliminar y restaurar. Todo queda en el historial.
 */
class GestionTareasTrabajo
{
    public function __construct(private GestionMantenimientos $mantenimientos, private AlcanceInfraestructura $alcance,
        private GastoContratacionMantenimiento $gastoContratacion) {}

    public function crearEnMantenimiento(User $actor, Mantenimiento $mantenimiento, array $datos): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('gestionarEn', [TareaTrabajo::class, $mantenimiento]);

        return DB::transaction(function () use ($actor, $mantenimiento, $datos) {
            $actual = Mantenimiento::query()->with('activo')->lockForUpdate()->findOrFail($mantenimiento->id);
            if ($actual->estado->cerrado()) {
                throw ValidationException::withMessages(['descripcion' => 'El mantenimiento está cerrado; no admite tareas nuevas.']);
            }
            // Plan v4: personal interno (responsable opcional: «Sin asignar») o empresa externa con su monto de contratación.
            $ejecucion = $this->ejecucion($datos);
            $responsableId = null;
            if ($ejecucion['ejecutor'] === 'propio' && ! empty($datos['responsable_id'])) {
                $responsableId = $this->mantenimientos->operadorApto((int) $datos['responsable_id'], $actual->activo)->id;
            }

            return $this->mantenimientos->nuevaTarea($actor, $actual, ['responsable_id' => $responsableId] + $ejecucion + $datos);
        });
    }

    public function avanzar(User $actor, TareaTrabajo $tarea, string $estado, ?string $comentario, ?UploadedFile $evidencia): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('avanzar', $tarea);
        $archivo = $evidencia ? ArchivosPrivados::guardar($evidencia, 'tareas-trabajo', 'evidencia') : null;

        try {
            return DB::transaction(function () use ($actor, $tarea, $estado, $comentario, $archivo) {
                // Mantenimiento antes que la tarea (mismo orden que cambiarEstado y revisar).
                $mantenimientoId = TareaTrabajo::query()->whereKey($tarea->id)->value('mantenimiento_id');
                $mantenimiento = $mantenimientoId === null ? null : Mantenimiento::query()->lockForUpdate()->findOrFail($mantenimientoId);
                $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
                $nuevo = EstadoTareaTrabajo::from($estado);
                if ($nuevo === EstadoTareaTrabajo::Reabierta && $actual->estado !== EstadoTareaTrabajo::Reabierta) {
                    throw ValidationException::withMessages(['estado' => 'Una tarea se reabre solo con la revisión de calidad del Supervisor.']);
                }
                // C-1: una vez completada no vuelve a cambiar de estado por avance; solo la revisión no conforme la reabre.
                if ($actual->estado === EstadoTareaTrabajo::Completada && $nuevo !== EstadoTareaTrabajo::Completada) {
                    throw ValidationException::withMessages(['estado' => 'La tarea ya está completada: su estado no cambia. Solo la revisión de calidad del Supervisor la reabre.']);
                }
                // El avance de una tarea de mantenimiento exige el mantenimiento aprobado o en ejecución; el primer
                // avance de uno aprobado lo pone en ejecución.
                if ($mantenimiento !== null) {
                    if (! $mantenimiento->estado->admiteAvance()) {
                        throw ValidationException::withMessages(['estado' => 'El mantenimiento '.$mantenimiento->codigo.' está «'.$mantenimiento->estado->etiqueta()
                            .'»: el avance se registra cuando está aprobado o en ejecución.']);
                    }
                    if ($nuevo !== EstadoTareaTrabajo::Pendiente && $nuevo !== $actual->estado) {
                        $this->mantenimientos->iniciarPorAvance($actor, $mantenimiento);
                    }
                }
                $cambios = ['estado' => $nuevo, 'completada_at' => $nuevo === EstadoTareaTrabajo::Completada ? ($actual->completada_at ?? now()) : null];
                if ($comentario !== null && trim($comentario) !== '') {
                    $cambios['comentario'] = trim($comentario);
                }
                if ($archivo) {
                    $cambios['evidencia_ruta'] = $archivo['ruta'];
                    $cambios['evidencia_nombre'] = mb_substr($archivo['nombre_original'], 0, 255);
                }
                if ($actual->estado === $nuevo && ! isset($cambios['comentario']) && ! $archivo) {
                    return $actual;
                }
                $actual->forceFill($cambios)->save();
                EventoMantenimiento::registrar($actor, 'tarea.'.$nuevo->value, trim($actual->descripcion.($comentario ? ' — '.$comentario : '')),
                    $this->contexto($actual));
                // Empresa externa en un mantenimiento: al completarse, su monto se registra como gasto del presupuesto.
                $this->gastoContratacion->sincronizar($actor, $actual);

                return $actual;
            });
        } catch (\Throwable $e) {
            ArchivosPrivados::eliminar($archivo ? [$archivo['ruta']] : []);
            throw $e;
        }
    }

    /**
     * Corrige el nombre, la fecha prevista y (plan v4) quién la ejecuta, la empresa, el monto de contratación y el
     * período; el responsable se cambia con reasignar().
     */
    public function actualizar(User $actor, TareaTrabajo $tarea, array $datos): TareaTrabajo
    {
        return DB::transaction(function () use ($actor, $tarea, $datos) {
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            Gate::forUser($actor)->authorize('update', $actual);
            $propuestos = ['descripcion' => trim($datos['descripcion']), 'fecha_prevista' => $datos['fecha_prevista']];
            if ($actual->mantenimiento_id !== null && array_key_exists('ejecutor', $datos) && $datos['ejecutor'] !== null) {
                $propuestos += $this->ejecucion($datos, $actual);
            } elseif ($actual->ejecutor === 'contratista' && array_key_exists('costo_contratacion', $datos)) {
                // En proyectos la modalidad fija quién ejecuta; solo se corrige el monto de la empresa.
                $propuestos['costo_contratacion'] = ($datos['costo_contratacion'] ?? '') !== '' ? self::monto((string) $datos['costo_contratacion']) : null;
            }
            if (array_key_exists('periodo_texto', $datos)) {
                $propuestos['periodo_texto'] = ($datos['periodo_texto'] ?? '') !== '' ? $datos['periodo_texto'] : null;
            }
            $cambios = array_filter($propuestos,
                fn ($valor, $campo) => match ($campo) {
                    'fecha_prevista' => $actual->fecha_prevista->format('Y-m-d') !== $valor,
                    'costo_contratacion' => $actual->costo_contratacion !== $valor,
                    'contratista_id' => (int) $actual->contratista_id !== (int) $valor,
                    default => $actual->{$campo} !== $valor,
                },
                ARRAY_FILTER_USE_BOTH);
            if ($cambios === []) {
                return $actual;
            }
            if (isset($cambios['fecha_prevista'])) {
                GestionMantenimientos::exigirFechaFutura($cambios['fecha_prevista'], 'fecha_prevista');
            }
            $antes = $actual->descripcion;
            $actual->forceFill($cambios)->save();
            EventoMantenimiento::registrar($actor, 'tarea.actualizada', $antes.' → '.$actual->descripcion.' ('.$actual->fecha_prevista->format('d/m/Y').')',
                $this->contexto($actual));
            $this->gastoContratacion->sincronizar($actor, $actual);

            return $actual;
        });
    }

    /**
     * Cambia el operador responsable. En una tarea de mantenimiento, si se elige «Personal interno» ($comoPersonalInterno)
     * deja de ser de empresa externa. En proyectos la modalidad fija quién ejecuta y solo cambia el responsable.
     */
    public function reasignar(User $actor, TareaTrabajo $tarea, int $responsableId, bool $comoPersonalInterno = false): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('gestionar', $tarea);

        return DB::transaction(function () use ($actor, $tarea, $responsableId, $comoPersonalInterno) {
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            $responsable = $this->apto($actual, $responsableId);
            $cambios = ['responsable_id' => $responsable->id];
            if ($comoPersonalInterno && $actual->mantenimiento_id !== null) {
                $cambios += ['ejecutor' => 'propio', 'contratista_id' => null, 'costo_contratacion' => null];
            }
            $actual->forceFill($cambios)->save();
            EventoMantenimiento::registrar($actor, 'tarea.reasignada', $actual->descripcion.' → '.$responsable->name, $this->contexto($actual));
            // Si deja de ser de empresa externa, su gasto en el presupuesto se revierte.
            $this->gastoContratacion->sincronizar($actor, $actual);

            return $actual;
        });
    }

    /**
     * Asigna una tarea de mantenimiento a una empresa externa (contratista activo) con su monto opcional. Deja de tener
     * operador responsable y operadores adicionales: la ejecuta la empresa. Sirve también para las tareas importadas.
     */
    public function asignarEmpresa(User $actor, TareaTrabajo $tarea, array $datos): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('gestionar', $tarea);

        return DB::transaction(function () use ($actor, $tarea, $datos) {
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            if ($actual->mantenimiento_id === null) {
                throw ValidationException::withMessages(['ejecutor' => 'En un proyecto, quién ejecuta la tarea lo fija la modalidad del proyecto.']);
            }
            $actual->forceFill($this->ejecucion(['ejecutor' => 'contratista'] + $datos, $actual) + ['responsable_id' => null])->save();
            $actual->operadores()->detach();
            EventoMantenimiento::registrar($actor, 'tarea.reasignada', $actual->descripcion.' → '.$actual->load('contratista')->quienEjecuta(), $this->contexto($actual));
            $this->gastoContratacion->sincronizar($actor, $actual);

            return $actual;
        });
    }

    /**
     * Operadores adicionales de la tarea (además del responsable), con la misma regla de aptitud que el responsable.
     *
     * @param  list<int>  $ids
     */
    public function asignarOperadores(User $actor, TareaTrabajo $tarea, array $ids): TareaTrabajo
    {
        Gate::forUser($actor)->authorize('gestionar', $tarea);

        return DB::transaction(function () use ($actor, $tarea, $ids) {
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            $ids = array_values(array_diff(array_unique(array_map('intval', $ids)), [(int) $actual->responsable_id]));
            $operadores = collect($ids)->map(fn (int $id) => $this->apto($actual, $id));
            $antes = $actual->operadores()->pluck('users.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $actual->operadores()->sync($operadores->mapWithKeys(fn (User $u) => [$u->id => ['asignado_por_id' => $actor->id]])->all());
            if ($antes !== $operadores->pluck('id')->sort()->values()->all()) {
                EventoMantenimiento::registrar($actor, 'tarea.operadores', $actual->descripcion.' → '
                    .($operadores->isEmpty() ? 'solo el responsable' : $operadores->pluck('name')->implode(', ')), $this->contexto($actual));
            }

            return $actual;
        });
    }

    public function eliminar(User $actor, TareaTrabajo $tarea, string $motivo): void
    {
        DB::transaction(function () use ($actor, $tarea, $motivo) {
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            Gate::forUser($actor)->authorize('delete', $actual);
            $actual->forceFill(['eliminado_por_id' => $actor->id, 'motivo_eliminacion' => $motivo])->save();
            $actual->delete();
            EventoMantenimiento::registrar($actor, 'tarea.eliminada', $actual->descripcion.' — '.$motivo, $this->contexto($actual));
        });
    }

    public function restaurar(User $actor, TareaTrabajo $tarea): void
    {
        DB::transaction(function () use ($actor, $tarea) {
            $actual = TareaTrabajo::withTrashed()->lockForUpdate()->findOrFail($tarea->id);
            Gate::forUser($actor)->authorize('restore', $actual);
            $actual->restore();
            $actual->forceFill(['eliminado_por_id' => null, 'motivo_eliminacion' => null])->save();
            EventoMantenimiento::registrar($actor, 'tarea.restaurada', $actual->descripcion, $this->contexto($actual));
        });
    }

    /** Responsable u operador apto: en mantenimientos, operadorApto; en proyectos, operador de la infraestructura o su Supervisor. */
    private function apto(TareaTrabajo $tarea, int $usuarioId): User
    {
        if ($tarea->mantenimiento_id !== null) {
            return $this->mantenimientos->operadorApto($usuarioId, $tarea->mantenimiento()->withTrashed()->first()->activo);
        }
        $proyecto = ProyectoInfraestructura::query()->findOrFail($tarea->proyecto_infraestructura_id);
        $usuario = User::query()->where('activo', true)->where('rol', Rol::Operador->value)->find($usuarioId);
        $valido = $usuario && ($proyecto->esNueva() || in_array((int) $proyecto->infraestructura_id, $this->alcance->deTrabajo($usuario), true));
        if (! $valido) {
            throw ValidationException::withMessages(['responsable_id' => 'El responsable debe ser un operador de la infraestructura del proyecto.']);
        }

        return $usuario;
    }

    /**
     * Plan v4: monto de contratación de una tarea de empresa externa, al registrar su avance (por ejemplo, al recibir la
     * factura). Solo quien gestiona la tarea y solo en tareas de contratista.
     */
    public function fijarCostoContratacion(User $actor, TareaTrabajo $tarea, string $monto): TareaTrabajo
    {
        return DB::transaction(function () use ($actor, $tarea, $monto) {
            $actual = TareaTrabajo::query()->lockForUpdate()->findOrFail($tarea->id);
            if ($actual->ejecutor !== 'contratista' || ! Gate::forUser($actor)->allows('gestionar', $actual)) {
                throw ValidationException::withMessages(['costo_contratacion' => 'Solo quien gestiona una tarea de empresa externa registra su monto.']);
            }
            $valor = self::monto($monto);
            if ($actual->costo_contratacion !== $valor) {
                $actual->forceFill(['costo_contratacion' => $valor])->save();
                EventoMantenimiento::registrar($actor, 'tarea.contratacion', $actual->descripcion, $this->contexto($actual));
                // Si ya estaba completada, el presupuesto recibe la diferencia.
                $this->gastoContratacion->sincronizar($actor, $actual);
            }

            return $actual;
        });
    }

    /**
     * Quién ejecuta la tarea: personal interno o una empresa externa activa de clase contratista (con monto opcional).
     *
     * @return array{ejecutor: string, contratista_id: ?int, costo_contratacion: ?string}
     */
    private function ejecucion(array $datos, ?TareaTrabajo $actual = null): array
    {
        $ejecutor = ($datos['ejecutor'] ?? 'propio') === 'contratista' ? 'contratista' : 'propio';
        if ($ejecutor === 'propio') {
            return ['ejecutor' => 'propio', 'contratista_id' => null, 'costo_contratacion' => null];
        }
        // En proyectos, la empresa debe ser uno de los contratistas del proyecto (regla de GestionProyectosInfraestructura).
        $contratista = Proveedor::query()->contratistas()->where('activo', true)->find((int) ($datos['contratista_id'] ?? 0));
        if ($contratista === null || ($actual?->proyecto_infraestructura_id !== null
            && ! ProyectoInfraestructura::query()->findOrFail($actual->proyecto_infraestructura_id)->contratistas()->whereKey($contratista->id)->exists())) {
            throw ValidationException::withMessages(['contratista_id' => 'Selecciona una empresa externa activa registrada como contratista.']);
        }

        return ['ejecutor' => 'contratista', 'contratista_id' => $contratista->id,
            'costo_contratacion' => isset($datos['costo_contratacion']) && $datos['costo_contratacion'] !== '' ? self::monto((string) $datos['costo_contratacion']) : null];
    }

    /** Importe con 2 decimales (≥ 0), como se guarda en decimal(14,2). */
    public static function monto(string $valor): string
    {
        $limpio = str_replace([',', ' '], '', trim($valor));
        if (! is_numeric($limpio) || (float) $limpio < 0 || (float) $limpio > 9999999999.99) {
            throw ValidationException::withMessages(['costo_contratacion' => 'El monto de contratación debe ser un número mayor o igual a 0.']);
        }

        return number_format((float) $limpio, 2, '.', '');
    }

    /** @return array<string, int|null> */
    private function contexto(TareaTrabajo $tarea): array
    {
        return ['mantenimiento_id' => $tarea->mantenimiento_id, 'tarea_trabajo_id' => $tarea->id];
    }
}

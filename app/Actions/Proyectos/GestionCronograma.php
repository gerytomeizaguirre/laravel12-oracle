<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\EstadoActividad;
use App\Enums\EstadoPlanificacion;
use App\Enums\TipoEjecucion;
use App\Models\Actividad;
use App\Models\AsignacionEjecutor;
use App\Models\EntregableProyecto;
use App\Models\HitoProyecto;
use App\Models\Proyecto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M8.3: hitos y entregables de un proyecto, solo mientras la orden central está en borrador (ProyectoPolicy::planificar
 * reevaluada sobre filas bloqueadas). Altas idempotentes por token; ediciones con versión (formularios obsoletos se
 * rechazan) y cada cambio guarda una instantánea en el historial. No crea actividades M5 ni declara conformidad.
 *
 * - Fechas: el hito dentro del período de la orden central; la fecha comprometida del entregable dentro de su hito.
 * - Tipo de ejecución de cada entregable compatible con la modalidad (interna, externa o ambas en mixta).
 * - Actividad M5 vinculada opcional: de la misma orden central, no cancelada y sin otro entregable vigente que la use.
 * - Retirar exige motivo y no deja nada colgando: un hito con entregables vigentes, o un entregable con asignaciones
 *   activas, no se retira hasta retirar primero lo que depende de él.
 */
class GestionCronograma
{
    public const OBSOLETO = 'El registro cambió desde que abriste el formulario. Vuelve a cargarlo antes de guardar.';

    public function __construct(private RegistrarCambioCronograma $cambios, private RegistrarEnvioUnico $envio) {}

    public function crearHito(User $actor, Proyecto $proyecto, array $datos): HitoProyecto
    {
        $hito = $this->envio->ejecutar(HitoProyecto::class, $actor, $datos['token_envio'], fn () => DB::transaction(function () use ($actor, $proyecto, $datos) {
            $proyecto = $this->cambios->bloquear($actor, $proyecto->id);
            $this->validarFechasHito($proyecto, $datos['fecha_inicio'], $datos['fecha_fin']);
            $this->nombreLibre(HitoProyecto::query()->where('proyecto_id', $proyecto->id), $datos['nombre']);
            $secuencia = (int) HitoProyecto::query()->where('proyecto_id', $proyecto->id)->max('secuencia') + 1;
            $hito = new HitoProyecto;
            $hito->forceFill($this->atributosHito($datos) + [
                'proyecto_id' => $proyecto->id, 'token_envio' => $datos['token_envio'], 'secuencia' => $secuencia,
                'codigo' => sprintf('H%02d', $secuencia), 'orden' => $datos['orden'] ?? $secuencia,
                'estado' => EstadoPlanificacion::Planificado, 'version' => 1, 'creado_por_id' => $actor->id,
            ])->save();
            $this->cambios->registrar('hito.creado', $hito, $actor, 1, null, ['codigo', 'nombre', 'fecha_inicio', 'fecha_fin', 'estado', 'version']);

            return $hito;
        }));
        $this->mismoPadre($hito->proyecto_id, $proyecto->id);

        return $hito;
    }

    public function actualizarHito(User $actor, HitoProyecto $hito, array $datos): HitoProyecto
    {
        return DB::transaction(function () use ($actor, $hito, $datos) {
            $proyecto = $this->cambios->bloquear($actor, $hito->proyecto_id);
            $hito = $this->hitoVigente($hito->id, $proyecto, (int) $datos['version']);
            $this->validarFechasHito($proyecto, $datos['fecha_inicio'], $datos['fecha_fin']);
            $this->nombreLibre(HitoProyecto::query()->where('proyecto_id', $proyecto->id)->whereKeyNot($hito->id), $datos['nombre']);
            $hito->forceFill($this->atributosHito($datos) + ['orden' => $datos['orden'] ?? $hito->orden]);
            $campos = array_keys(array_diff_key($hito->getDirty(), ['nombre_vigente' => true]));
            if ($campos === []) {
                return $hito;
            }
            if (array_intersect($campos, ['fecha_inicio', 'fecha_fin']) !== []) {
                $this->dependientesDentroDelHito($hito);
            }
            $hito->version++;
            $hito->save();
            $this->cambios->registrar('hito.actualizado', $hito, $actor, $hito->version, $datos['motivo'] ?? null, [...$campos, 'version']);

            return $hito;
        });
    }

    public function retirarHito(User $actor, HitoProyecto $hito, int $version, string $motivo): HitoProyecto
    {
        return DB::transaction(function () use ($actor, $hito, $version, $motivo) {
            $proyecto = $this->cambios->bloquear($actor, $hito->proyecto_id);
            $hito = $this->hitoVigente($hito->id, $proyecto, $version);
            if ($hito->entregables()->where('estado', EstadoPlanificacion::Planificado->value)->exists()) {
                throw ValidationException::withMessages(['hito' => 'Retira primero los entregables vigentes del hito.']);
            }
            $hito->forceFill(['estado' => EstadoPlanificacion::Retirado, 'nombre_vigente' => null, 'version' => $hito->version + 1])->save();
            $this->cambios->registrar('hito.retirado', $hito, $actor, $hito->version, $motivo, ['estado', 'motivo', 'version']);

            return $hito;
        });
    }

    public function crearEntregable(User $actor, HitoProyecto $hito, array $datos): EntregableProyecto
    {
        $entregable = $this->envio->ejecutar(EntregableProyecto::class, $actor, $datos['token_envio'], fn () => DB::transaction(function () use ($actor, $hito, $datos) {
            $proyecto = $this->cambios->bloquear($actor, $hito->proyecto_id);
            $hito = $this->hitoVigente($hito->id, $proyecto, null);
            $tipo = TipoEjecucion::from($datos['tipo_ejecucion']);
            $this->validarEntregable($proyecto, $hito, $tipo, $datos, null);
            $this->nombreLibre(EntregableProyecto::query()->where('hito_id', $hito->id), $datos['nombre']);
            $secuencia = (int) EntregableProyecto::query()->where('hito_id', $hito->id)->max('secuencia') + 1;
            $entregable = new EntregableProyecto;
            $entregable->forceFill($this->atributosEntregable($datos) + [
                'proyecto_id' => $proyecto->id, 'hito_id' => $hito->id, 'token_envio' => $datos['token_envio'],
                'secuencia' => $secuencia, 'codigo' => sprintf('%s-E%02d', $hito->codigo, $secuencia),
                'estado' => EstadoPlanificacion::Planificado, 'version' => 1, 'creado_por_id' => $actor->id,
            ])->save();
            $this->cambios->registrar('entregable.creado', $entregable, $actor, 1, null,
                ['codigo', 'hito_id', 'nombre', 'fecha_comprometida', 'tipo_ejecucion', 'actividad_id', 'estado', 'version']);

            return $entregable;
        }));
        $this->mismoPadre($entregable->hito_id, $hito->id);

        return $entregable;
    }

    public function actualizarEntregable(User $actor, EntregableProyecto $entregable, array $datos): EntregableProyecto
    {
        return DB::transaction(function () use ($actor, $entregable, $datos) {
            $proyecto = $this->cambios->bloquear($actor, $entregable->proyecto_id);
            $hito = $this->hitoVigente($entregable->hito_id, $proyecto, null);
            $entregable = $this->entregableVigente($entregable->id, $proyecto, (int) $datos['version']);
            $tipo = TipoEjecucion::from($datos['tipo_ejecucion']);
            $this->validarEntregable($proyecto, $hito, $tipo, $datos, $entregable);
            $this->nombreLibre(EntregableProyecto::query()->where('hito_id', $hito->id)->whereKeyNot($entregable->id), $datos['nombre']);
            $entregable->forceFill($this->atributosEntregable($datos));
            $campos = array_keys(array_diff_key($entregable->getDirty(), ['nombre_vigente' => true]));
            if ($campos === []) {
                return $entregable;
            }
            if (in_array('tipo_ejecucion', $campos, true) && $entregable->asignaciones()->where('activa', true)->exists()) {
                throw ValidationException::withMessages(['tipo_ejecucion' => 'Retira primero las asignaciones activas para cambiar la parte que ejecuta el entregable.']);
            }
            $entregable->version++;
            $entregable->save();
            $this->cambios->registrar('entregable.actualizado', $entregable, $actor, $entregable->version, $datos['motivo'] ?? null, [...$campos, 'version']);

            return $entregable;
        });
    }

    public function retirarEntregable(User $actor, EntregableProyecto $entregable, int $version, string $motivo): EntregableProyecto
    {
        return DB::transaction(function () use ($actor, $entregable, $version, $motivo) {
            $proyecto = $this->cambios->bloquear($actor, $entregable->proyecto_id);
            $entregable = $this->entregableVigente($entregable->id, $proyecto, $version);
            if ($entregable->asignaciones()->where('activa', true)->exists()) {
                throw ValidationException::withMessages(['entregable' => 'Retira primero las asignaciones activas del entregable.']);
            }
            $entregable->forceFill(['estado' => EstadoPlanificacion::Retirado, 'nombre_vigente' => null, 'version' => $entregable->version + 1])->save();
            $this->cambios->registrar('entregable.retirado', $entregable, $actor, $entregable->version, $motivo, ['estado', 'motivo', 'version']);

            return $entregable;
        });
    }

    private function hitoVigente(int $id, Proyecto $proyecto, ?int $version): HitoProyecto
    {
        $hito = HitoProyecto::query()->where('proyecto_id', $proyecto->id)->lockForUpdate()->findOrFail($id);
        if ($version !== null && $hito->version !== $version) {
            throw ValidationException::withMessages(['version' => self::OBSOLETO]);
        }
        if (! $hito->vigente()) {
            throw ValidationException::withMessages(['hito' => 'El hito está retirado: no admite cambios ni entregables nuevos.']);
        }

        return $hito;
    }

    private function entregableVigente(int $id, Proyecto $proyecto, int $version): EntregableProyecto
    {
        $entregable = EntregableProyecto::query()->where('proyecto_id', $proyecto->id)->lockForUpdate()->findOrFail($id);
        if ($entregable->version !== $version) {
            throw ValidationException::withMessages(['version' => self::OBSOLETO]);
        }
        if (! $entregable->vigente()) {
            throw ValidationException::withMessages(['entregable' => 'El entregable está retirado: no admite cambios.']);
        }

        return $entregable;
    }

    private function validarFechasHito(Proyecto $proyecto, string $inicio, string $fin): void
    {
        $orden = $proyecto->operacion;
        $desde = $orden->getRawOriginal('fecha_inicio');
        $hasta = $orden->getRawOriginal('fecha_limite');
        $errores = [];
        if ($inicio < $desde || $inicio > $hasta) {
            $errores['fecha_inicio'] = "El inicio del hito debe estar dentro del período de la orden central ({$this->fecha($desde)} – {$this->fecha($hasta)}).";
        }
        if ($fin < $desde || $fin > $hasta) {
            $errores['fecha_fin'] = "La finalización del hito debe estar dentro del período de la orden central ({$this->fecha($desde)} – {$this->fecha($hasta)}).";
        }
        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
    }

    /** Al mover un hito, sus entregables y las fechas explícitas de sus asignaciones activas deben seguir dentro. */
    private function dependientesDentroDelHito(HitoProyecto $hito): void
    {
        $inicio = $hito->getAttributes()['fecha_inicio'];
        $fin = $hito->getAttributes()['fecha_fin'];
        $fuera = $hito->entregables()->where('estado', EstadoPlanificacion::Planificado->value)
            ->where(fn ($q) => $q->where('fecha_comprometida', '<', $inicio)->orWhere('fecha_comprometida', '>', $fin))->pluck('codigo');
        $asignaciones = AsignacionEjecutor::query()->where('activa', true)
            ->whereIn('entregable_id', $hito->entregables()->select('id'))
            ->where(fn ($q) => $q->where('fecha_inicio', '<', $inicio)->orWhere('fecha_fin', '>', $fin))->exists();
        if ($fuera->isNotEmpty() || $asignaciones) {
            throw ValidationException::withMessages(['fecha_inicio' => 'Las nuevas fechas dejarían fuera del hito '
                .($fuera->isNotEmpty() ? 'los entregables '.$fuera->join(', ') : 'fechas de participación de asignaciones activas')
                .'. Ajústalos primero.']);
        }
    }

    private function validarEntregable(Proyecto $proyecto, HitoProyecto $hito, TipoEjecucion $tipo, array $datos, ?EntregableProyecto $actual): void
    {
        if (! in_array($tipo, TipoEjecucion::paraModalidad($proyecto->modalidad), true)) {
            throw ValidationException::withMessages(['tipo_ejecucion' => 'La modalidad '.mb_strtolower($proyecto->modalidad->etiqueta())
                .' del proyecto no admite entregables de '.mb_strtolower($tipo->etiqueta()).'.']);
        }
        $fecha = $datos['fecha_comprometida'];
        if ($fecha < $hito->getAttributes()['fecha_inicio'] || $fecha > $hito->getAttributes()['fecha_fin']) {
            throw ValidationException::withMessages(['fecha_comprometida' => "La fecha comprometida debe estar dentro del hito {$hito->codigo} ("
                .$hito->fecha_inicio->format('d/m/Y').' – '.$hito->fecha_fin->format('d/m/Y').').']);
        }
        if ($actual !== null && AsignacionEjecutor::query()->where('entregable_id', $actual->id)->where('activa', true)
            ->where('fecha_fin', '>', $fecha)->exists()) {
            throw ValidationException::withMessages(['fecha_comprometida' => 'Hay asignaciones activas cuya participación termina después de la nueva fecha comprometida.']);
        }
        $actividadId = $datos['actividad_id'] ?? null;
        if ($actividadId !== null) {
            $actividad = Actividad::query()->lockForUpdate()->find($actividadId);
            if ($actividad === null || (int) $actividad->operacion_id !== (int) $proyecto->operacion_id || $actividad->estado === EstadoActividad::Cancelada) {
                throw ValidationException::withMessages(['actividad_id' => 'Selecciona una actividad vigente de la orden central de este proyecto.']);
            }
            $ocupada = EntregableProyecto::query()->where('actividad_id', $actividadId)->where('estado', EstadoPlanificacion::Planificado->value)
                ->when($actual, fn ($q) => $q->whereKeyNot($actual->id))->exists();
            if ($ocupada) {
                throw ValidationException::withMessages(['actividad_id' => 'Esa actividad ya está vinculada a otro entregable vigente.']);
            }
        }
    }

    private function nombreLibre($consulta, string $nombre): void
    {
        if ($consulta->where('nombre_vigente', GestionProveedores::clave($nombre))->exists()) {
            throw ValidationException::withMessages(['nombre' => 'Ya existe un registro vigente con ese nombre en este nivel del cronograma.']);
        }
    }

    private function mismoPadre(int $registrado, int $esperado): void
    {
        if ($registrado !== $esperado) {
            throw ValidationException::withMessages(['token_envio' => 'El formulario corresponde a otro registro. Vuelve a abrirlo.']);
        }
    }

    private function atributosHito(array $datos): array
    {
        return [
            'nombre' => trim($datos['nombre']), 'nombre_vigente' => GestionProveedores::clave($datos['nombre']),
            'descripcion' => ($datos['descripcion'] ?? null) ? trim($datos['descripcion']) : null,
            'resultado_esperado' => trim($datos['resultado_esperado']),
            'fecha_inicio' => $datos['fecha_inicio'], 'fecha_fin' => $datos['fecha_fin'],
        ];
    }

    private function atributosEntregable(array $datos): array
    {
        return [
            'nombre' => trim($datos['nombre']), 'nombre_vigente' => GestionProveedores::clave($datos['nombre']),
            'descripcion' => trim($datos['descripcion']), 'criterio_aceptacion' => trim($datos['criterio_aceptacion']),
            'fecha_comprometida' => $datos['fecha_comprometida'], 'tipo_ejecucion' => TipoEjecucion::from($datos['tipo_ejecucion']),
            'actividad_id' => $datos['actividad_id'] ?? null,
        ];
    }

    private function fecha(string $fecha): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $fecha)->format('d/m/Y');
    }
}

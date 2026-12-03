<?php

namespace App\Actions\Proyectos;

use App\Actions\Operaciones\CrearOperacion;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\User;
use App\Models\VersionProyecto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * M8.1 (RF-062, RF-063): registra un proyecto y su orden central de M5 en una sola transacción (o nada):
 * 1. Orden M5 en borrador mediante CrearOperacion: reglas de área a cargo, supervisor del área y del proceso, y
 *    contexto proceso → subárea → activo (ResolverContextoOperacion). El área es la del proceso.
 * 2. Ficha del proyecto (alcance, modalidad declarada, coordinador opcional) con código público PRY-AAAA-NNNNN.
 * 3. Versión 1 inmutable y auditoría de la ficha (la orden se audita como operación).
 *
 * No planifica, no solicita ni concede autorizaciones, no inicia ejecución y no crea contratistas ni contratos.
 * Un reenvío del mismo formulario (token_envio) devuelve el proyecto ya creado sin duplicar la orden ni la ficha.
 */
class CrearProyecto
{
    public function __construct(
        private CrearOperacion $crearOperacion,
        private ValidarCoordinadorProyecto $coordinador,
        private RegistrarAuditoria $auditoria,
        private RegistrarEnvioUnico $envio,
    ) {}

    /**
     * @param  array{nombre: string, objetivo: string, alcance: string, modalidad: string, justificacion_mixta?: ?string, proceso_id: int, subarea_id: ?int, activo_id: ?int, supervisor_id: int, coordinador_id: ?int, prioridad: string, fecha_inicio: string, fecha_limite: string}  $datos
     */
    public function ejecutar(User $actor, array $datos, ?string $token): Proyecto
    {
        return $this->envio->ejecutar(Proyecto::class, $actor, $token, fn () => DB::transaction(fn () => $this->registrar($actor, $datos, $token)));
    }

    private function registrar(User $actor, array $datos, ?string $token): Proyecto
    {
        Gate::forUser($actor)->authorize('create', Proyecto::class);

        // Proceso activo con asignación explícita y con área responsable (la de la orden). ResolverContextoOperacion
        // vuelve a validar proceso, subárea y activo con filas bloqueadas.
        $proceso = Proceso::query()->find($datos['proceso_id'], ['id', 'area_id', 'activo']);
        if ($proceso === null || ! Proceso::query()->seleccionablesPara($actor)->whereKey($proceso->id)->exists()) {
            throw ValidationException::withMessages(['proceso_id' => 'Selecciona uno de los procesos activos a los que tienes acceso.']);
        }
        if ($proceso->area_id === null) {
            throw ValidationException::withMessages(['proceso_id' => 'El proceso no tiene un área responsable: asígnala antes de registrar proyectos.']);
        }

        $operacion = $this->crearOperacion->ejecutar($actor, [
            'nombre' => $datos['nombre'],
            'objetivo' => $datos['objetivo'],
            'descripcion' => null,
            'area_id' => (int) $proceso->area_id,
            'supervisor_id' => $datos['supervisor_id'],
            'prioridad' => $datos['prioridad'],
            'fecha_inicio' => $datos['fecha_inicio'],
            'fecha_limite' => $datos['fecha_limite'],
            'proceso_id' => $datos['proceso_id'],
            'subarea_id' => $datos['subarea_id'],
            'activo_id' => $datos['activo_id'],
        ], false, $token);

        // Una orden ya existente (reenvío) o de mantenimiento nunca se convierte en orden de proyecto.
        if (! $operacion->wasRecentlyCreated || $operacion->estado !== EstadoOperacion::Borrador
            || $operacion->ordenCorrectiva()->exists() || $operacion->ocurrenciaPreventiva()->exists() || $operacion->proyecto()->exists()) {
            throw new LogicException('La orden central de un proyecto debe crearse con él, en borrador y sin otro origen.');
        }

        $coordinadorId = $datos['coordinador_id'];
        if ($coordinadorId !== null) {
            $this->coordinador->exigir($coordinadorId, $operacion);
        }

        $proyecto = (new Proyecto)->forceFill([
            'token_envio' => $token,
            'operacion_id' => $operacion->id,
            'alcance' => $datos['alcance'],
            'modalidad' => $datos['modalidad'],
            'justificacion_mixta' => $datos['justificacion_mixta'] ?? null,
            'coordinador_id' => $coordinadorId,
            'creado_por_id' => $actor->id,
            'version' => 1,
        ]);
        $proyecto->save();
        // Código derivado del identificador: único sin contar registros ni depender de la concurrencia.
        $proyecto->forceFill(['codigo' => sprintf('PRY-%d-%05d', now(Operacion::ZONA)->year, $proyecto->id)])->save();

        (new VersionProyecto)->forceFill([
            'proyecto_id' => $proyecto->id,
            'version' => 1,
            'nombre' => $operacion->nombre,
            'objetivo' => $operacion->objetivo,
            'alcance' => $proyecto->alcance,
            'modalidad' => $proyecto->modalidad,
            'justificacion_mixta' => $proyecto->justificacion_mixta,
            'coordinador_id' => $coordinadorId,
            'fecha_inicio' => $operacion->getRawOriginal('fecha_inicio'),
            'fecha_limite' => $operacion->getRawOriginal('fecha_limite'),
            'motivo' => null,
            'registrada_por_id' => $actor->id,
        ])->save();

        $valores = [];
        foreach (['codigo' => $proyecto->codigo, 'operacion_id' => $operacion->id, 'modalidad' => $proyecto->modalidad->value,
            'coordinador_id' => $coordinadorId, 'version' => 1] as $campo => $valor) {
            $valores[$campo] = ['antes' => null, 'despues' => $valor];
        }
        $this->auditoria->registrarProyecto('proyecto.creado', $proyecto, $actor,
            ['codigo', 'operacion_id', 'nombre', 'objetivo', 'alcance', 'modalidad',
                ...($proyecto->justificacion_mixta !== null ? ['justificacion_mixta'] : []), 'coordinador_id', 'version'], $valores);

        return $proyecto->setRelation('operacion', $operacion);
    }
}

<?php

namespace App\Actions\Activos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoInfraestructura;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Alta/edición atómica de un activo individual.
 *
 * Bloqueos (orden global de M3): activo → proceso(s) por id → [reglas, órdenes y recursos que lo referencian]
 * → subárea → tipo → relación proceso–tipo → responsable. CambiarAplicabilidad usa el mismo orden (proceso → tipo → relación), así que crear un
 * activo y retirar la aplicabilidad de su combinación se serializan en la fila del proceso. Las
 * reglas de vigencia se aplican solo a lo que cambia: una referencia que ya tenía el activo puede
 * conservarse aunque luego se haya desactivado (historia), pero nunca asignarse de nuevo.
 */
class GuardarActivo
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, array $datos, ?Activo $actual = null): Activo
    {
        try {
            return DB::transaction(fn () => $this->guardar($actor, $datos, $actual));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => 'El código ya está registrado en el inventario de activos.']);
        }
    }

    private function guardar(User $actor, array $datos, ?Activo $actual): Activo
    {
        Gate::forUser($actor)->authorize('create', Activo::class);
        if ($actual) {
            $actual = Activo::query()->lockForUpdate()->findOrFail($actual->id);
            Gate::forUser($actor)->authorize('update', $actual);
        }
        $normalizados = ValidarActivo::normalizar($datos);
        $v = Validator::make($normalizados, ValidarActivo::reglasActivo($actual, $normalizados), ValidarActivo::mensajes())->validate();

        $procesoId = (int) $v['proceso_id'];
        $subareaId = isset($v['subarea_id']) ? (int) $v['subarea_id'] : null;
        $tipoId = (int) $v['tipo_activo_id'];
        // Comparaciones con (int): no depender de cómo devuelve enteros el driver (SQLite/MySQL).
        $mismoProceso = $actual && (int) $actual->proceso_id === $procesoId;

        $ids = collect([$procesoId, $actual?->proceso_id])->filter()->unique()->sort()->values();
        $procesos = Proceso::query()->whereKey($ids->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $proceso = $procesos->get($procesoId);
        if (! $proceso || (! $mismoProceso && ! $proceso->activo)) {
            throw ValidationException::withMessages(['proceso_id' => 'Selecciona un proceso activo.']);
        }
        if ($actual && ! $mismoProceso) {
            // F1.3: las reglas del catálogo para este activo pertenecen a su proceso actual; moverlo las dejaría
            // incoherentes. Se bloquean al final del orden (después del activo y los procesos).
            $reglas = DB::table('aplicaciones_catalogo')->where('activo_id', $actual->id)->where('activo', true)
                ->lockForUpdate()->pluck('id')->count();
            if ($reglas > 0) {
                throw ValidationException::withMessages(['proceso_id' => "Este activo tiene {$reglas} ".($reglas === 1 ? 'regla' : 'reglas')
                    .' del catálogo de actividades en su proceso actual. Retíralas antes de moverlo a otro proceso.']);
            }
            // M5.1: las órdenes de trabajo registran el activo dentro de su proceso (clave compuesta en la base);
            // moverlo alteraría ese historial.
            $ordenes = DB::table('operaciones')->where('activo_id', $actual->id)->lockForUpdate()->pluck('id')->count();
            if ($ordenes > 0) {
                throw ValidationException::withMessages(['proceso_id' => "Este activo está asociado a {$ordenes} "
                    .($ordenes === 1 ? 'orden de trabajo' : 'órdenes de trabajo').' en su proceso actual y no puede moverse a otro proceso.']);
            }
        }

        $cambiaSubarea = $actual && ($actual->subarea_id === null ? null : (int) $actual->subarea_id) !== $subareaId;
        if ($actual && (! $mismoProceso || $cambiaSubarea)) {
            // M9.1: un recurso (M9) que representa este activo guarda su proceso (clave compuesta) y su subárea.
            // Moverlo dejaría el recurso fuera de contexto. Bloqueo después del activo y los procesos; ActualizarRecurso
            // también bloquea el activo antes que el recurso, de modo que ambos se serializan en la fila del activo.
            $representado = DB::table('recursos')->where('activo_id', $actual->id)->lockForUpdate()->exists();
            if ($representado) {
                throw ValidationException::withMessages([$mismoProceso ? 'subarea_id' : 'proceso_id' => 'Este activo está representado por un recurso del catálogo de recursos (M9). '
                    .'Desvincúlalo del recurso antes de cambiarlo de proceso o subárea.']);
            }
        }

        if ($subareaId !== null) {
            $subarea = Subarea::query()->lockForUpdate()->find($subareaId);
            // Una subárea de otro proceso se rechaza siempre, también si el ID se manipuló.
            if (! $subarea || (int) $subarea->proceso_id !== (int) $proceso->id) {
                throw ValidationException::withMessages(['subarea_id' => 'La subárea seleccionada no pertenece al proceso elegido.']);
            }
            $conserva = $mismoProceso && (int) $actual->subarea_id === $subareaId;
            if (! $conserva && (! $subarea->activo || ! $proceso->activo)) {
                throw ValidationException::withMessages(['subarea_id' => 'Selecciona una subárea activa de un proceso activo, o deja el activo sin subárea.']);
            }
        }

        $tipo = TipoActivo::query()->lockForUpdate()->find($tipoId);
        $conservaTipo = $mismoProceso && (int) $actual->tipo_activo_id === $tipoId;
        if (! $tipo) {
            throw ValidationException::withMessages(['tipo_activo_id' => 'Selecciona un tipo de activo válido.']);
        }
        if (! $conservaTipo) {
            if (! $tipo->activo) {
                throw ValidationException::withMessages(['tipo_activo_id' => 'Selecciona un tipo de activo activo.']);
            }
            // Lectura con bloqueo: con REPEATABLE READ una lectura normal podría usar la instantánea tomada
            // antes de esperar el bloqueo del proceso y no ver un retiro recién confirmado.
            $aplicable = (bool) DB::table('proceso_tipo_activo')->where('proceso_id', $proceso->id)
                ->where('tipo_activo_id', $tipo->id)->lockForUpdate()->value('activo');
            if (! $aplicable) {
                throw ValidationException::withMessages(['tipo_activo_id' => "El tipo {$tipo->codigo} no está habilitado para el proceso {$proceso->codigo}. El administrador puede habilitarlo desde la ficha del tipo."]);
            }
        }

        if (isset($v['responsable_id'])) {
            User::query()->whereKey($v['responsable_id'])->lockForUpdate()->first();
        }

        // Infraestructura crítica: debe pertenecer al área del proceso y, si tiene subárea, coincidir con ella.
        // Fase 1 (Organización → Área → Subárea → Infraestructura → Activo): es obligatoria para los activos nuevos de un
        // proceso con área y no se retira de un activo que ya la tiene. Los históricos sin infraestructura (o de procesos
        // sin área, que no admiten infraestructura) conservan su vínculo; el proceso sigue siendo el control de acceso.
        $infraestructuraId = isset($v['infraestructura_id']) ? (int) $v['infraestructura_id'] : null;
        if ($infraestructuraId === null && (($actual === null && $proceso->area_id !== null) || $actual?->infraestructura_id !== null)) {
            throw ValidationException::withMessages(['infraestructura_id' => 'Selecciona la infraestructura crítica a la que pertenece el activo.']);
        }
        if ($infraestructuraId !== null) {
            $infraestructura = InfraestructuraCritica::query()->lockForUpdate()->find($infraestructuraId);
            if (! $infraestructura || $proceso->area_id === null || (int) $infraestructura->area_id !== (int) $proceso->area_id) {
                throw ValidationException::withMessages(['infraestructura_id' => 'La infraestructura seleccionada no pertenece al área del proceso elegido.']);
            }
            if ($infraestructura->estado === EstadoInfraestructura::DadaDeBaja && (int) $actual?->infraestructura_id !== $infraestructura->id) {
                throw ValidationException::withMessages(['infraestructura_id' => 'La infraestructura está dada de baja y no admite activos nuevos.']);
            }
            if ($infraestructura->subarea_id !== null) {
                $subInfra = Subarea::query()->find($infraestructura->subarea_id);
                if (($subareaId !== null && $subareaId !== (int) $infraestructura->subarea_id)
                    || ! $subInfra || (int) $subInfra->proceso_id !== (int) $proceso->id) {
                    throw ValidationException::withMessages(['infraestructura_id' => 'La infraestructura pertenece a otra subárea o a otro proceso.']);
                }
                $subareaId = (int) $infraestructura->subarea_id;
            }
        }

        $activo = $actual ?? new Activo;
        $antes = $activo->getAttributes();
        $activo->forceFill([
            'nombre' => $v['nombre'], 'tipo_activo_id' => $tipo->id, 'proceso_id' => $proceso->id, 'subarea_id' => $subareaId,
            'infraestructura_id' => $infraestructuraId,
            'ubicacion' => $v['ubicacion'] ?? null, 'marca' => $v['marca'] ?? null, 'modelo' => $v['modelo'] ?? null,
            'numero_serie' => $v['numero_serie'] ?? null, 'descripcion' => $v['descripcion'] ?? null,
            'especificaciones' => $v['especificaciones'] ?? null, 'estado_tecnico' => $v['estado_tecnico'],
            'fecha_puesta_servicio' => $v['fecha_puesta_servicio'] ?? null,
            'responsable_id' => isset($v['responsable_id']) ? (int) $v['responsable_id'] : null,
            'responsable_nombre' => $v['responsable_nombre'] ?? null,
        ]);
        if (! $actual) {
            $activo->forceFill(['codigo' => $v['codigo'], 'activo' => (bool) $v['activo'], 'creado_por_id' => $actor->id]);
        }
        $cambios = array_keys($activo->getDirty());
        $activo->save();

        if ($cambios !== []) {
            $valores = [];
            foreach (array_intersect($cambios, ['codigo', 'activo', 'tipo_activo_id', 'proceso_id', 'subarea_id', 'estado_tecnico', 'fecha_puesta_servicio', 'responsable_id']) as $campo) {
                $despues = $activo->getAttributes()[$campo] ?? null;
                $valores[$campo] = ['antes' => $antes[$campo] ?? null, 'despues' => $despues];
            }
            $accion = ! $actual ? 'activo.creado'
                : (in_array('estado_tecnico', $cambios, true) ? 'activo.estado_tecnico' : 'activo.actualizado');
            $this->auditoria->registrarActivos($accion, $activo, $actor, $cambios, $valores);
        }

        return $activo;
    }
}

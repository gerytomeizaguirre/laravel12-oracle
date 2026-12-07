<?php

namespace App\Actions\Activos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoInfraestructura;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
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
 * Bloquea el activo, la infraestructura y el tipo antes de comprobar su vigencia.
 * Las referencias históricas pueden conservarse al editar, pero no asignarse de nuevo.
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

        $tipoId = (int) $v['tipo_activo_id'];
        $tipo = TipoActivo::query()->lockForUpdate()->find($tipoId);
        $conservaTipo = $actual && (int) $actual->tipo_activo_id === $tipoId;
        if (! $tipo) {
            throw ValidationException::withMessages(['tipo_activo_id' => 'Selecciona un tipo de activo válido.']);
        }
        if (! $conservaTipo) {
            if (! $tipo->activo) {
                throw ValidationException::withMessages(['tipo_activo_id' => 'Selecciona un tipo de activo activo.']);
            }
        }

        if (isset($v['responsable_id'])) {
            User::query()->whereKey($v['responsable_id'])->lockForUpdate()->first();
        }

        $infraestructuraId = (int) $v['infraestructura_id'];
        $infraestructura = InfraestructuraCritica::query()->visiblePara($actor)->lockForUpdate()->find($infraestructuraId);
        if (! $infraestructura) {
            throw ValidationException::withMessages(['infraestructura_id' => 'Selecciona una infraestructura autorizada.']);
        }
        if ($infraestructura->estado === EstadoInfraestructura::DadaDeBaja && (int) $actual?->infraestructura_id !== $infraestructuraId) {
            throw ValidationException::withMessages(['infraestructura_id' => 'La infraestructura está dada de baja y no admite activos nuevos.']);
        }

        $activo = $actual ?? new Activo;
        $antes = $activo->getAttributes();
        $activo->forceFill([
            'nombre' => $v['nombre'], 'tipo_activo_id' => $tipo->id,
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
            foreach (array_intersect($cambios, ['codigo', 'activo', 'tipo_activo_id', 'infraestructura_id', 'estado_tecnico', 'fecha_puesta_servicio', 'responsable_id']) as $campo) {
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

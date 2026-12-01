<?php

namespace App\Actions\Procesos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Area;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Alta/edición atómica del catálogo organizacional, sin cambiar estado, código ni padre al editar. */
class GuardarFicha
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function proceso(User $actor, array $datos, ?Proceso $proceso = null): Proceso
    {
        return $this->guardar($actor, $datos, $proceso, null);
    }

    public function subarea(User $actor, Proceso $proceso, array $datos, ?Subarea $subarea = null): Subarea
    {
        return $this->guardar($actor, $datos, $subarea, $proceso);
    }

    private function guardar(User $actor, array $datos, Proceso|Subarea|null $actual, ?Proceso $padre): Proceso|Subarea
    {
        try {
            return DB::transaction(function () use ($actor, $datos, $actual, $padre) {
                Gate::forUser($actor)->authorize('create', Proceso::class);
                if ($padre) {
                    $padre = Proceso::query()->lockForUpdate()->findOrFail($padre->id);
                }
                if ($actual) {
                    $actual = $actual->newQuery()->lockForUpdate()->findOrFail($actual->id);
                    abort_if($padre && $actual->proceso_id !== $padre->id, 404);
                    Gate::forUser($actor)->authorize('update', $actual);
                } elseif ($padre && (! $padre->activo || ($padre->area_id !== null
                    && ! Area::query()->whereKey($padre->area_id)->where('activo', true)->exists()))) {
                    throw ValidationException::withMessages(['estado' => 'Activa el proceso y su área antes de crear subáreas.']);
                }

                // Bloquear referencias antes de revalidar su vigencia, incluso en llamadas a la acción.
                if (isset($datos['area_id']) && is_numeric($datos['area_id'])) {
                    Area::query()->whereKey($datos['area_id'])->lockForUpdate()->first();
                }
                if (isset($datos['responsable_id']) && is_numeric($datos['responsable_id'])) {
                    User::query()->whereKey($datos['responsable_id'])->lockForUpdate()->first();
                }
                $validados = Validator::make(ValidarFicha::normalizar($datos), ValidarFicha::reglas($actual, $padre), ValidarFicha::mensajes())->validate();
                $ficha = $actual ?? ($padre ? new Subarea : new Proceso);
                $antes = $ficha->getAttributes();
                $campos = ['nombre' => $validados['nombre'], 'descripcion' => $validados['descripcion'] ?? null,
                    'responsable_id' => isset($validados['responsable_id']) ? (int) $validados['responsable_id'] : null];
                if (! $padre) {
                    $campos['area_id'] = isset($validados['area_id']) ? (int) $validados['area_id'] : null;
                }
                if (! $actual) {
                    $campos += ['codigo' => $validados['codigo'], 'activo' => (bool) $validados['activo'], 'creado_por_id' => $actor->id];
                    if ($padre) {
                        $campos['proceso_id'] = $padre->id;
                    }
                }
                $ficha->forceFill($campos);
                $cambios = array_keys($ficha->getDirty());
                $ficha->save();
                if ($cambios !== []) {
                    $valores = [];
                    foreach (array_intersect($cambios, ['codigo', 'activo', 'area_id', 'proceso_id', 'responsable_id']) as $campo) {
                        $valores[$campo] = ['antes' => $antes[$campo] ?? null, 'despues' => $ficha->$campo];
                    }
                    $tipo = $padre ? 'subarea' : 'proceso';
                    $this->auditoria->registrarOrganizacion($tipo.($actual ? '.actualizado' : '.creado'), $ficha, $actor, $cambios, $valores);
                }

                return $ficha;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => 'El código ya está registrado en este catálogo.']);
        }
    }
}

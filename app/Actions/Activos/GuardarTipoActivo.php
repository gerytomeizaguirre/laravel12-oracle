<?php

namespace App\Actions\Activos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Alta/edición del catálogo de tipos. Código y estado no cambian al editar. */
class GuardarTipoActivo
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, array $datos, ?TipoActivo $actual = null): TipoActivo
    {
        try {
            return DB::transaction(function () use ($actor, $datos, $actual) {
                Gate::forUser($actor)->authorize('create', TipoActivo::class);
                if ($actual) {
                    $actual = TipoActivo::query()->lockForUpdate()->findOrFail($actual->id);
                }
                $validados = Validator::make(ValidarActivo::normalizar($datos), ValidarActivo::reglasTipo($actual), ValidarActivo::mensajes())->validate();
                $tipo = $actual ?? new TipoActivo;
                $antes = $tipo->getAttributes();
                $tipo->forceFill(['nombre' => $validados['nombre'], 'descripcion' => $validados['descripcion'] ?? null]);
                if (! $actual) {
                    $tipo->forceFill(['codigo' => $validados['codigo'], 'activo' => (bool) $validados['activo'], 'creado_por_id' => $actor->id]);
                }
                $cambios = array_keys($tipo->getDirty());
                $tipo->save();
                if ($cambios !== []) {
                    $valores = [];
                    foreach (array_intersect($cambios, ['codigo', 'activo']) as $campo) {
                        $valores[$campo] = ['antes' => $antes[$campo] ?? null, 'despues' => $tipo->$campo];
                    }
                    $this->auditoria->registrarActivos($actual ? 'tipo_activo.actualizado' : 'tipo_activo.creado', $tipo, $actor, $cambios, $valores);
                }

                return $tipo;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => 'El código ya está registrado en el catálogo de tipos.']);
        }
    }
}

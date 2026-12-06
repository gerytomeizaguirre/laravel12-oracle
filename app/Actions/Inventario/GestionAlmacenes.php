<?php

namespace App\Actions\Inventario;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoInfraestructura;
use App\Models\Almacen;
use App\Models\InfraestructuraCritica;
use App\Models\Material;
use App\Models\User;
use App\Policies\MaterialPolicy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Inventario: alta, edición e inactivación de almacenes. El código y la infraestructura son permanentes. */
class GestionAlmacenes
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array<string, mixed>  $datos  codigo, nombre, infraestructura_id, ubicacion, token_envio */
    public function crear(User $actor, array $datos): Almacen
    {
        Gate::forUser($actor)->authorize('create', Almacen::class);
        $token = is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
        $codigo = is_string($datos['codigo'] ?? null) ? mb_strtoupper(trim($datos['codigo'])) : '';
        if (! preg_match(GuardarMaterial::PATRON_CODIGO, $codigo)) {
            throw ValidationException::withMessages(['codigo' => 'El código debe tener de 1 a 20 letras mayúsculas, cifras o guiones, sin empezar ni terminar en guion.']);
        }
        [$nombre, $ubicacion] = $this->textos($datos);
        $infraestructuraId = is_string($datos['infraestructura_id'] ?? null) && ctype_digit($datos['infraestructura_id']) ? (int) $datos['infraestructura_id']
            : (is_int($datos['infraestructura_id'] ?? null) ? $datos['infraestructura_id'] : 0);

        try {
            return DB::transaction(function () use ($actor, $token, $codigo, $nombre, $ubicacion, $infraestructuraId) {
                $previo = Almacen::query()->where('token_envio', $token)->first();
                if ($previo !== null) {
                    return (int) $previo->creado_por_id === $actor->id ? $previo
                        : throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página e inténtalo de nuevo.']);
                }
                $infraestructura = InfraestructuraCritica::query()->whereKey($infraestructuraId)
                    ->where('estado', '!=', EstadoInfraestructura::DadaDeBaja->value)->first();
                if ($infraestructura === null || ! MaterialPolicy::gestionaInfraestructura($actor, (int) $infraestructura->id)) {
                    throw ValidationException::withMessages(['infraestructura_id' => 'Selecciona una infraestructura vigente que tengas a cargo.']);
                }
                if (Almacen::query()->where('codigo', $codigo)->exists()) {
                    throw ValidationException::withMessages(['codigo' => 'Ya existe un almacén con ese código.']);
                }
                $almacen = (new Almacen)->forceFill(['codigo' => $codigo, 'nombre' => $nombre, 'infraestructura_id' => $infraestructura->id, 'ubicacion' => $ubicacion,
                    'activo' => true, 'version' => 1, 'token_envio' => $token, 'creado_por_id' => $actor->id]);
                $almacen->save();
                $this->auditoria->registrarInventario('almacen.creado', $almacen, $actor, ['codigo', 'nombre', 'infraestructura_id', 'ubicacion'], [
                    'codigo' => ['antes' => null, 'despues' => $codigo], 'infraestructura_id' => ['antes' => null, 'despues' => $infraestructura->id],
                ]);

                return $almacen;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => 'Ya existe un almacén con ese código.']);
        }
    }

    /** @param  array<string, mixed>  $datos  nombre, ubicacion, version */
    public function actualizar(User $actor, Almacen $almacen, array $datos): Almacen
    {
        [$nombre, $ubicacion] = $this->textos($datos);

        return DB::transaction(function () use ($actor, $almacen, $datos, $nombre, $ubicacion) {
            $almacen = Almacen::query()->lockForUpdate()->findOrFail($almacen->id);
            Gate::forUser($actor)->authorize('update', $almacen);
            if ((string) ($datos['version'] ?? '') !== (string) $almacen->version) {
                throw ValidationException::withMessages(['version' => 'Otra persona modificó este almacén. Revisa los datos actuales.']);
            }
            $almacen->forceFill(['nombre' => $nombre, 'ubicacion' => $ubicacion, 'version' => $almacen->version + 1])->save();
            $this->auditoria->registrarInventario('almacen.actualizado', $almacen, $actor, ['nombre', 'ubicacion', 'version'], [
                'version' => ['antes' => $almacen->version - 1, 'despues' => $almacen->version],
            ]);

            return $almacen;
        });
    }

    /** Inactivar solo sin materiales activos asignados (se trasladan o se desasignan antes); reactivar siempre. */
    public function cambiarEstado(User $actor, Almacen $almacen, bool $activo): Almacen
    {
        return DB::transaction(function () use ($actor, $almacen, $activo) {
            $almacen = Almacen::query()->lockForUpdate()->findOrFail($almacen->id);
            Gate::forUser($actor)->authorize('update', $almacen);
            if ($almacen->activo === $activo) {
                return $almacen;
            }
            if (! $activo && Material::query()->where('almacen_id', $almacen->id)->where('activo', true)->exists()) {
                throw ValidationException::withMessages(['activo' => 'El almacén tiene materiales activos: reasígnalos o inactívalos antes.']);
            }
            $almacen->forceFill(['activo' => $activo, 'version' => $almacen->version + 1])->save();
            $this->auditoria->registrarInventario($activo ? 'almacen.reactivado' : 'almacen.inactivado', $almacen, $actor, ['activo'], [
                'activo' => ['antes' => ! $activo, 'despues' => $activo],
            ]);

            return $almacen;
        });
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array{0: string, 1: ?string}
     */
    private function textos(array $datos): array
    {
        $nombre = is_string($datos['nombre'] ?? null) ? trim($datos['nombre']) : '';
        if (mb_strlen($nombre) < 3 || mb_strlen($nombre) > 150) {
            throw ValidationException::withMessages(['nombre' => 'Indica el nombre del almacén (de 3 a 150 caracteres).']);
        }
        $ubicacion = is_string($datos['ubicacion'] ?? null) && trim($datos['ubicacion']) !== '' ? trim($datos['ubicacion']) : null;
        if ($ubicacion !== null && mb_strlen($ubicacion) > 150) {
            throw ValidationException::withMessages(['ubicacion' => 'Máximo 150 caracteres.']);
        }

        return [$nombre, $ubicacion];
    }
}

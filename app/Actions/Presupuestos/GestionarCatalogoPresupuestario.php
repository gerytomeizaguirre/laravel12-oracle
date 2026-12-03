<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\CategoriaPresupuestaria;
use App\Models\Moneda;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M10.1: alta y activación de monedas y categorías presupuestarias (solo Administrador). Los códigos son
 * permanentes; desactivar impide usarlas en nuevos presupuestos o partidas y conserva las existentes.
 */
class GestionarCatalogoPresupuestario
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array{codigo: string, nombre: string, descripcion?: ?string}  $datos */
    public function crear(User $actor, string $tipo, array $datos): Moneda|CategoriaPresupuestaria
    {
        Gate::forUser($actor)->authorize('presupuestos.administrar');
        $ficha = $tipo === 'moneda' ? new Moneda : new CategoriaPresupuestaria;
        $valores = ['codigo' => $datos['codigo'], 'nombre' => $datos['nombre']];
        if ($ficha instanceof CategoriaPresupuestaria) {
            $valores['descripcion'] = $datos['descripcion'] ?? null;
        }

        try {
            return DB::transaction(function () use ($actor, $ficha, $valores) {
                $ficha->forceFill($valores + ['activo' => true, 'creado_por_id' => $actor->id])->save();
                $this->auditoria->registrarCatalogoPresupuestario('catalogo_presupuestario.creado', $ficha, $actor, array_keys($valores), [
                    'codigo' => $ficha->codigo, 'activo' => true,
                ]);

                return $ficha;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => 'Ya existe un registro con ese código.']);
        }
    }

    /** Corrige el nombre (y la descripción de una categoría). El código no cambia: lo usan presupuestos y partidas. */
    public function editar(User $actor, Moneda|CategoriaPresupuestaria $ficha, string $nombre, ?string $descripcion = null): void
    {
        Gate::forUser($actor)->authorize('presupuestos.administrar');
        DB::transaction(function () use ($actor, $ficha, $nombre, $descripcion) {
            $ficha = $ficha->newQuery()->lockForUpdate()->findOrFail($ficha->getKey());
            $valores = ['nombre' => $nombre];
            if ($ficha instanceof CategoriaPresupuestaria) {
                $valores['descripcion'] = $descripcion;
            }
            $ficha->forceFill($valores);
            if (! $ficha->isDirty()) {
                return;
            }
            $campos = array_keys($ficha->getDirty());
            $ficha->save();
            $this->auditoria->registrarCatalogoPresupuestario('catalogo_presupuestario.editado', $ficha, $actor, $campos, ['codigo' => $ficha->codigo]);
        });
    }

    public function cambiarEstado(User $actor, Moneda|CategoriaPresupuestaria $ficha, bool $activo): void
    {
        Gate::forUser($actor)->authorize('presupuestos.administrar');
        DB::transaction(function () use ($actor, $ficha, $activo) {
            $ficha = $ficha->newQuery()->lockForUpdate()->findOrFail($ficha->getKey());
            if ($ficha->activo === $activo) {
                return;
            }
            $ficha->forceFill(['activo' => $activo])->save();
            $this->auditoria->registrarCatalogoPresupuestario($activo ? 'catalogo_presupuestario.activado' : 'catalogo_presupuestario.desactivado',
                $ficha, $actor, ['activo'], ['codigo' => $ficha->codigo, 'activo' => $activo]);
        });
    }
}

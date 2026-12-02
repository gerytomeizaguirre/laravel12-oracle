<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\FacultadContractual;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\User;
use App\Queries\Proyectos\FacultadesContractuales;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class GestionProveedores
{
    public static function clave(string $texto): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($texto)));
    }

    public function crear(User $actor, array $datos): Proveedor
    {
        Gate::forUser($actor)->authorize('create', Proveedor::class);

        return app(RegistrarEnvioUnico::class)->ejecutar(Proveedor::class, $actor, $datos['token_envio'], function () use ($actor, $datos) {
            return DB::transaction(function () use ($actor, $datos) {
                $proceso = Proceso::query()->lockForUpdate()->findOrFail($datos['proceso_id']);
                if (! $proceso->activo || (int) $proceso->area_id !== (int) $datos['area_id']
                    || ! app(FacultadesContractuales::class)->tiene($actor, (int) $datos['area_id'],
                        (int) $proceso->id, FacultadContractual::Gestor)) {
                    throw ValidationException::withMessages(['proceso_id' => 'El proceso no corresponde a una designación contractual vigente.']);
                }
                $clave = self::clave($datos['razon_social']);
                if (Proveedor::query()->where('razon_clave', $clave)->exists()) {
                    throw ValidationException::withMessages(['razon_social' => 'La razón social ya está registrada.']);
                }
                $proveedor = new Proveedor;
                $proveedor->forceFill($this->atributos($datos) + [
                    'razon_clave' => $clave, 'token_envio' => $datos['token_envio'], 'creado_por_id' => $actor->id,
                    'activo' => true, 'version' => 1, 'tipo' => $datos['tipo'],
                    'area_id' => $proceso->area_id, 'proceso_id' => $proceso->id,
                ])->save();
                $proveedor->codigo = sprintf('PRV-%06d', $proveedor->id);
                $proveedor->save();
                $this->version($proveedor, $actor, null);
                app(RegistrarAuditoria::class)->registrarProveedor('proveedor.creado', $proveedor, $actor, ['codigo', 'activo', 'tipo'],
                    ['codigo' => $proveedor->codigo, 'activo' => true, 'tipo' => $proveedor->tipo?->value]);

                return $proveedor;
            });
        });
    }

    public function actualizar(User $actor, Proveedor $proveedor, array $datos): Proveedor
    {
        Gate::forUser($actor)->authorize('update', $proveedor);

        return DB::transaction(function () use ($actor, $proveedor, $datos) {
            $actual = Proveedor::query()->whereKey($proveedor->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $actual);
            if ($actual->version !== (int) $datos['version']) {
                throw ValidationException::withMessages(['version' => 'El proveedor cambió desde que abriste el formulario. Recarga la ficha.']);
            }
            $nuevos = $this->atributos($datos) + ['razon_clave' => self::clave($datos['razon_social'])];
            if (Proveedor::query()->where('razon_clave', $nuevos['razon_clave'])->whereKeyNot($actual->id)->exists()) {
                throw ValidationException::withMessages(['razon_social' => 'La razón social ya está registrada.']);
            }
            // El tipo (B-31) se compara por su valor estable, no por el objeto enum.
            $escalar = fn ($valor) => $valor instanceof \BackedEnum ? $valor->value : $valor;
            $campos = array_keys(array_filter($nuevos, fn ($valor, $campo) => (string) $escalar($actual->{$campo}) !== (string) $valor, ARRAY_FILTER_USE_BOTH));
            if ($campos !== []) {
                $tipoAnterior = $actual->tipo?->value;
                $actual->forceFill($nuevos + ['version' => $actual->version + 1])->save();
                $this->version($actual, $actor, $datos['motivo']);
                app(RegistrarAuditoria::class)->registrarProveedor('proveedor.actualizado', $actual, $actor, $campos,
                    in_array('tipo', $campos, true) ? ['tipo' => ['antes' => $tipoAnterior, 'despues' => $actual->tipo?->value]] : []);
            }

            return $actual;
        });
    }

    public function desactivar(User $actor, Proveedor $proveedor, int $version, string $motivo): Proveedor
    {
        Gate::forUser($actor)->authorize('update', $proveedor);

        return DB::transaction(function () use ($actor, $proveedor, $version, $motivo) {
            $actual = Proveedor::query()->whereKey($proveedor->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $actual);
            if ($actual->version !== $version || ! $actual->activo) {
                throw ValidationException::withMessages(['version' => 'El estado del proveedor cambió. Recarga la ficha.']);
            }
            $actual->forceFill(['activo' => false, 'version' => $actual->version + 1])->save();
            $this->version($actual, $actor, $motivo);
            app(RegistrarAuditoria::class)->registrarProveedor('proveedor.desactivado', $actual, $actor, ['activo'], ['activo' => false]);

            return $actual;
        });
    }

    private function atributos(array $datos): array
    {
        return [
            'razon_social' => trim($datos['razon_social']), 'nombre_comercial' => $datos['nombre_comercial'] ?? null,
            'identificador_registral' => isset($datos['identificador_registral']) ? mb_strtoupper(trim($datos['identificador_registral'])) : null,
            'contacto_comercial' => $datos['contacto_comercial'], 'correo' => mb_strtolower($datos['correo']),
            'telefono' => $datos['telefono'], 'direccion' => $datos['direccion'] ?? null,
            'tipo' => $datos['tipo'] ?? null,
        ];
    }

    /** Instantánea inmutable de la versión vigente (también la usa RegularizarAlcanceProveedor, B-31). */
    public function version(Proveedor $proveedor, User $actor, ?string $motivo): void
    {
        $proveedor->versiones()->forceCreate([
            'version' => $proveedor->version, 'datos' => $proveedor->only([
                'codigo', 'razon_social', 'nombre_comercial', 'identificador_registral', 'contacto_comercial', 'correo', 'telefono', 'direccion', 'activo', 'tipo', 'area_id', 'proceso_id',
            ]), 'motivo' => $motivo, 'registrada_por_id' => $actor->id, 'created_at' => now(),
        ]);
    }
}

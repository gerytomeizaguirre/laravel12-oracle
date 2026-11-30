<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoContrato;
use App\Models\CompromisoPresupuestario;
use App\Models\Contrato;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\User;
use App\Support\Presupuestos\Dinero;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class GestionContratos
{
    public function crear(User $actor, Proyecto $proyecto, array $datos): Contrato
    {
        Gate::forUser($actor)->authorize('create', [Contrato::class, $proyecto]);

        $contrato = app(RegistrarEnvioUnico::class)->ejecutar(Contrato::class, $actor, $datos['token_envio'], function () use ($actor, $proyecto, $datos) {
            return DB::transaction(function () use ($actor, $proyecto, $datos) {
                $proyecto = Proyecto::query()->whereKey($proyecto->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('create', [Contrato::class, $proyecto]);
                $proveedores = $this->proveedoresActivos($datos['proveedor_ids']);
                $clave = GestionProveedores::clave($datos['referencia']);
                if (Contrato::query()->where('proyecto_id', $proyecto->id)->where('referencia_clave', $clave)->exists()) {
                    throw ValidationException::withMessages(['referencia' => 'La referencia ya existe en este proyecto.']);
                }
                $contrato = new Contrato;
                $contrato->forceFill($this->atributos($datos) + [
                    'proyecto_id' => $proyecto->id, 'referencia_clave' => $clave,
                    'token_envio' => $datos['token_envio'], 'creado_por_id' => $actor->id,
                    'estado' => EstadoContrato::Borrador, 'version' => 1,
                ])->save();
                $contrato->codigo = sprintf('CTR-%06d', $contrato->id);
                $contrato->save();
                $contrato->proveedores()->attach($proveedores->modelKeys(), ['created_at' => now()]);
                $this->version($contrato, $actor, null);
                app(RegistrarAuditoria::class)->registrarContrato('contrato.creado', $contrato, $actor,
                    ['codigo', 'proyecto_id', 'estado', 'version'], ['codigo' => $contrato->codigo, 'proyecto_id' => $proyecto->id, 'estado' => 'borrador', 'version' => 1]);

                return $contrato;
            });
        });
        if ($contrato->proyecto_id !== $proyecto->id) {
            throw ValidationException::withMessages(['token_envio' => 'El formulario corresponde a otro proyecto. Vuelve a abrirlo.']);
        }

        return $contrato;
    }

    public function actualizar(User $actor, Contrato $contrato, array $datos): Contrato
    {
        Gate::forUser($actor)->authorize('update', $contrato);

        return DB::transaction(function () use ($actor, $contrato, $datos) {
            $actual = Contrato::query()->whereKey($contrato->id)->lockForUpdate()->firstOrFail();
            $actual->load('proyecto.operacion');
            Gate::forUser($actor)->authorize('update', $actual);
            $this->verificarVersion($actual, (int) $datos['version']);
            $proveedores = $this->proveedoresActivos($datos['proveedor_ids']);
            $nuevos = $this->atributos($datos) + ['referencia_clave' => GestionProveedores::clave($datos['referencia'])];
            if (Contrato::query()->where('proyecto_id', $actual->proyecto_id)->where('referencia_clave', $nuevos['referencia_clave'])
                ->whereKeyNot($actual->id)->exists()) {
                throw ValidationException::withMessages(['referencia' => 'La referencia ya existe en este proyecto.']);
            }
            $this->verificarCompromisos($actual, $nuevos);
            $anteriores = $actual->proveedores()->pluck('proveedores.id')->sort()->values()->all();
            $partes = $proveedores->modelKeys();
            sort($partes);
            $campos = array_keys(array_filter($nuevos, fn ($valor, $campo) => (string) $actual->{$campo} !== (string) $valor, ARRAY_FILTER_USE_BOTH));
            if ($anteriores !== $partes) {
                $campos[] = 'proveedores';
            }
            if ($campos === []) {
                return $actual;
            }
            $actual->forceFill($nuevos + ['version' => $actual->version + 1,
                'estado' => EstadoContrato::Borrador, 'formalizado_por_id' => null, 'formalizado_at' => null,
                'fecha_formalizacion' => null])->save();
            $actual->proveedores()->syncWithPivotValues($partes, ['created_at' => now()]);
            $this->version($actual, $actor, $datos['motivo']);
            app(RegistrarAuditoria::class)->registrarContrato('contrato.actualizado', $actual, $actor,
                [...$campos, 'estado', 'version'], ['estado' => 'borrador', 'version' => $actual->version]);

            return $actual;
        });
    }

    public function cambiarEstado(User $actor, Contrato $contrato, int $version, EstadoContrato $destino, string $motivo, ?string $fecha): Contrato
    {
        Gate::forUser($actor)->authorize('update', $contrato);

        return DB::transaction(function () use ($actor, $contrato, $version, $destino, $motivo, $fecha) {
            // M10.2: operación → presupuesto → contrato, mismo orden que la activación económica.
            $operacionId = $contrato->proyecto()->value('operacion_id');
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacionId);
            $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->id)->lockForUpdate()->first();
            $actual = Contrato::query()->whereKey($contrato->id)->lockForUpdate()->firstOrFail();
            $actual->load('proyecto.operacion');
            if ((int) $actual->proyecto->operacion_id !== (int) $operacion->id) {
                throw ValidationException::withMessages(['estado' => 'El proyecto del contrato cambió. Recarga la ficha.']);
            }
            Gate::forUser($actor)->authorize('update', $actual);
            $this->verificarVersion($actual, $version);
            if ($destino === EstadoContrato::Formalizado) {
                if ($actual->estado !== EstadoContrato::Borrador || ! $actual->documentos()->where('version_contrato', $actual->version)
                    ->where('tipo', 'contrato')->exists() || $actual->proveedores()->where('activo', false)->exists()
                    || $actual->fecha_vencimiento->toDateString() < Operacion::hoy()) {
                    throw ValidationException::withMessages(['estado' => 'Para formalizar se requiere contrato vigente, partes activas y documento contractual de la versión actual.']);
                }
                if ($presupuesto !== null) {
                    $cubierto = Dinero::sumar(CompromisoPresupuestario::query()->where('contrato_id', $actual->id)
                        ->where('presupuesto_id', $presupuesto->id)->where('estado', EstadoCompromiso::Activo->value)
                        ->orderBy('id')->lockForUpdate()->toBase()->pluck('importe_vigente'));
                    if (! Dinero::iguales($cubierto, (string) $actual->valor)) {
                        throw ValidationException::withMessages(['estado' => 'El contrato no puede formalizarse: su valor debe quedar cubierto por compromisos activos de un presupuesto autorizado.']);
                    }
                }
                $actual->forceFill(['fecha_formalizacion' => $fecha, 'formalizado_por_id' => $actor->id, 'formalizado_at' => now()]);
            } elseif ($actual->estado !== EstadoContrato::Formalizado || ! in_array($destino, [EstadoContrato::Terminado, EstadoContrato::Cancelado], true)) {
                throw ValidationException::withMessages(['estado' => 'Esta transición contractual no está permitida.']);
            }
            $actual->estado = $destino;
            $actual->version++;
            $actual->save();
            $this->version($actual, $actor, $motivo);
            app(RegistrarAuditoria::class)->registrarContrato('contrato.estado', $actual, $actor,
                ['estado', 'version'], ['estado' => $destino->value, 'version' => $actual->version]);

            return $actual;
        });
    }

    /**
     * M10.2/D-05: con compromisos propuestos, activos o cumplidos vinculados, el contrato no cambia de moneda ni baja su valor por
     * debajo de lo asignado (orden de bloqueo: contrato → compromisos, el mismo que usan los compromisos).
     */
    private function verificarCompromisos(Contrato $actual, array $nuevos): void
    {
        $asignado = Dinero::sumar(CompromisoPresupuestario::query()->where('contrato_id', $actual->id)
            ->whereIn('estado', [EstadoCompromiso::Propuesto->value, EstadoCompromiso::Activo->value,
                EstadoCompromiso::Cumplido->value])->lockForUpdate()->toBase()->pluck('importe_vigente'));
        if (! Dinero::esPositivo($asignado)) {
            return;
        }
        if (strtoupper((string) $nuevos['moneda']) !== strtoupper((string) $actual->moneda)) {
            throw ValidationException::withMessages(['moneda' => 'El contrato tiene compromisos económicos vinculados: su moneda no puede cambiar.']);
        }
        if (Dinero::mayorQue($asignado, (string) $nuevos['valor'])) {
            throw ValidationException::withMessages(['valor' => 'El valor no puede ser menor que los compromisos económicos vinculados ('.Dinero::formatear($asignado).'). Reduce o libera primero esos compromisos.']);
        }
    }

    private function verificarVersion(Contrato $contrato, int $version): void
    {
        if ($contrato->version !== $version) {
            throw ValidationException::withMessages(['version' => 'El contrato cambió desde que abriste el formulario. Recarga la ficha.']);
        }
    }

    private function proveedoresActivos(array $ids)
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $proveedores = Proveedor::query()->whereIn('id', $ids)->where('activo', true)->lockForUpdate()->get();
        if ($ids === [] || $proveedores->count() !== count($ids)) {
            throw ValidationException::withMessages(['proveedor_ids' => 'Selecciona únicamente proveedores activos.']);
        }

        return $proveedores;
    }

    private function atributos(array $datos): array
    {
        return [
            'referencia' => trim($datos['referencia']), 'objeto' => trim($datos['objeto']), 'alcance' => trim($datos['alcance']),
            'valor' => $datos['valor'], 'moneda' => strtoupper($datos['moneda']),
            'fecha_inicio' => $datos['fecha_inicio'], 'fecha_vencimiento' => $datos['fecha_vencimiento'],
        ];
    }

    private function version(Contrato $contrato, User $actor, ?string $motivo): void
    {
        $contrato->versiones()->forceCreate([
            'version' => $contrato->version, 'datos' => $contrato->only([
                'codigo', 'proyecto_id', 'referencia', 'objeto', 'alcance', 'valor', 'moneda', 'fecha_formalizacion',
                'fecha_inicio', 'fecha_vencimiento', 'estado', 'formalizado_por_id', 'formalizado_at',
            ]) + ['proveedor_ids' => $contrato->proveedores()->pluck('proveedores.id')->all()],
            'motivo' => $motivo, 'registrada_por_id' => $actor->id, 'created_at' => now(),
        ]);
    }
}

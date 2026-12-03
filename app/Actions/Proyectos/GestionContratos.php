<?php

namespace App\Actions\Proyectos;

use App\Actions\Presupuestos\BloquearPresupuesto;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoContrato;
use App\Enums\FacultadContractual;
use App\Models\CompromisoPresupuestario;
use App\Models\Contrato;
use App\Models\DocumentoContrato;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\User;
use App\Models\VerificacionFirmaContrato;
use App\Queries\Proyectos\FacultadesContractuales;
use App\Support\Presupuestos\Dinero;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class GestionContratos
{
    public function crear(User $actor, Proyecto $proyecto, array $datos): Contrato
    {
        Gate::forUser($actor)->authorize('create', [Contrato::class, $proyecto]);

        $contrato = app(RegistrarEnvioUnico::class)->ejecutar(Contrato::class, $actor, $datos['token_envio'], function () use ($actor, $proyecto, $datos) {
            return DB::transaction(function () use ($actor, $proyecto, $datos) {
                $operacionId = $proyecto->operacion_id;
                $operacion = Operacion::query()->whereKey($operacionId)->lockForUpdate()->firstOrFail();
                BloquearPresupuesto::exigirSinCierreConfirmado($operacion);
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
            $operacionId = $contrato->proyecto()->value('operacion_id');
            $operacion = Operacion::query()->whereKey($operacionId)->lockForUpdate()->firstOrFail();
            BloquearPresupuesto::exigirSinCierreConfirmado($operacion);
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

    public function cambiarEstado(User $actor, Contrato $contrato, int $version, EstadoContrato $destino, string $motivo, ?string $fecha,
        ?int $documentoId = null, ?string $observacionesFirma = null, bool $firmasVerificadas = false): Contrato
    {
        Gate::forUser($actor)->authorize('decidir', $contrato);

        return DB::transaction(function () use ($actor, $contrato, $version, $destino, $motivo, $fecha, $documentoId, $observacionesFirma, $firmasVerificadas) {
            // M10.2: operación → presupuesto → contrato, mismo orden que la activación económica.
            $operacionId = $contrato->proyecto()->value('operacion_id');
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacionId);
            BloquearPresupuesto::exigirSinCierreConfirmado($operacion);
            $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->id)->lockForUpdate()->first();
            $actual = Contrato::query()->whereKey($contrato->id)->lockForUpdate()->firstOrFail();
            $actual->load('proyecto.operacion');
            if ((int) $actual->proyecto->operacion_id !== (int) $operacion->id) {
                throw ValidationException::withMessages(['estado' => 'El proyecto del contrato cambió. Recarga la ficha.']);
            }
            Gate::forUser($actor)->authorize('decidir', $actual);
            if ($destino === EstadoContrato::Formalizado && $actual->estado === EstadoContrato::Formalizado
                && $actual->verificacionesFirma()->where('version_contrato', $version)
                    ->where('documento_contrato_id', $documentoId)->where('verificada_por_id', $actor->id)->exists()) {
                return $actual;
            }
            $this->verificarVersion($actual, $version);
            if ($destino === EstadoContrato::Formalizado) {
                if ($actual->estado !== EstadoContrato::Borrador || $actual->proveedores()->where('activo', false)->exists()
                    || $actual->fecha_vencimiento->toDateString() < Operacion::hoy()) {
                    throw ValidationException::withMessages(['estado' => 'Para formalizar se requiere contrato vigente, partes activas y documento contractual de la versión actual.']);
                }
                $preparador = (int) $actual->versiones()->where('version', $version)->value('registrada_por_id');
                if ($preparador === (int) $actor->id || (int) $actual->creado_por_id === (int) $actor->id) {
                    throw ValidationException::withMessages(['estado' => 'Quien preparó o modificó esta versión no puede formalizarla.']);
                }
                $orden = $actual->proyecto->operacion;
                if (! app(FacultadesContractuales::class)->tiene($actor, (int) $orden->area_id,
                    (int) $orden->proceso_id, FacultadContractual::Responsable)) {
                    throw ValidationException::withMessages(['estado' => 'La designación contractual ya no está vigente.']);
                }
                foreach ($actual->proveedores()->orderBy('proveedores.id')->lockForUpdate()->get() as $proveedor) {
                    if (! GestionHomologaciones::homologadoPara($proveedor, (int) $orden->area_id, (int) $orden->proceso_id)) {
                        throw ValidationException::withMessages(['estado' => 'Una parte no está homologada para el proceso de la orden.']);
                    }
                }
                if (! $firmasVerificadas || $documentoId === null || mb_strlen(trim((string) $observacionesFirma)) < 10) {
                    throw ValidationException::withMessages(['documento_id' => 'Verifica las firmas y documenta la revisión de la versión actual.']);
                }
                $documento = DocumentoContrato::query()->whereKey($documentoId)->where('contrato_id', $actual->id)
                    ->where('version_contrato', $version)->where('tipo', 'contrato')->lockForUpdate()->first();
                if (! $documento) {
                    throw ValidationException::withMessages(['documento_id' => 'Selecciona el documento contractual de esta versión.']);
                }
                if ((int) $documento->registrado_por_id === (int) $actor->id) {
                    throw ValidationException::withMessages(['documento_id' => 'Quien incorporó el documento no puede verificar su firma.']);
                }
                $stream = Storage::disk(DocumentoContrato::DISCO)->readStream($documento->ruta);
                if (! is_resource($stream)) {
                    throw ValidationException::withMessages(['documento_id' => 'No se pudo verificar la integridad del documento privado.']);
                }
                try {
                    $hash = hash_init('sha256');
                    hash_update_stream($hash, $stream);
                    $sha256 = hash_final($hash);
                } finally {
                    fclose($stream);
                }
                if ($actual->requiere_garantia && ! $actual->garantias()->where('version_contrato', $version)
                    ->where('fecha_inicio', '<=', Operacion::hoy())->where('fecha_vencimiento', '>=', Operacion::hoy())
                    ->where('creada_por_id', '!=', $actor->id)
                    ->whereDoesntHave('versiones', fn ($q) => $q->where('registrada_por_id', $actor->id))
                    ->whereHas('documentos', fn ($q) => $q->where('registrado_por_id', '!=', $actor->id)
                        ->whereColumn('documentos_garantia.version_garantia', 'garantias_contrato.version'))
                    ->exists()) {
                    throw ValidationException::withMessages(['estado' => 'Falta una garantía documentada y vigente de esta versión, preparada por otra persona.']);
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
                (new VerificacionFirmaContrato)->forceFill([
                    'contrato_id' => $actual->id, 'version_contrato' => $version,
                    'documento_contrato_id' => $documento->id, 'verificada_por_id' => $actor->id,
                    'verificada_at' => now(), 'sha256' => $sha256, 'resultado' => 'verificada',
                    'observaciones' => trim($observacionesFirma),
                ])->save();
            } elseif (! ($actual->estado === EstadoContrato::Formalizado && in_array($destino, [EstadoContrato::Terminado, EstadoContrato::Cancelado], true))
                // Un borrador que no llegará a formalizarse se cancela con motivo; conserva su historial y sus versiones.
                && ! ($actual->estado === EstadoContrato::Borrador && $destino === EstadoContrato::Cancelado)) {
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
            'requiere_garantia' => (bool) ($datos['requiere_garantia'] ?? false),
        ];
    }

    private function version(Contrato $contrato, User $actor, ?string $motivo): void
    {
        $contrato->versiones()->forceCreate([
            'version' => $contrato->version, 'datos' => $contrato->only([
                'codigo', 'proyecto_id', 'referencia', 'objeto', 'alcance', 'valor', 'moneda', 'fecha_formalizacion',
                'fecha_inicio', 'fecha_vencimiento', 'requiere_garantia', 'estado', 'formalizado_por_id', 'formalizado_at',
            ]) + ['proveedor_ids' => $contrato->proveedores()->pluck('proveedores.id')->all()],
            'motivo' => $motivo, 'registrada_por_id' => $actor->id, 'created_at' => now(),
        ]);
    }
}

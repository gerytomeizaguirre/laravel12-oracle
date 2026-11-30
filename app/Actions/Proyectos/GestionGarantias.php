<?php

namespace App\Actions\Proyectos;

use App\Actions\Presupuestos\BloquearPresupuesto;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Contrato;
use App\Models\DocumentoGarantia;
use App\Models\GarantiaContrato;
use App\Models\Operacion;
use App\Models\User;
use App\Support\ArchivosPrivados;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * M8.4 (RF-070): registro documental de garantías de un contrato M8.2.
 *
 * - Alta idempotente por token (revalidando permisos); código GAR-###### asignado desde el id, nunca count() + 1.
 * - Edición con versión y motivo: publica la versión N+1 con una instantánea; sin cambios reales no crea versión.
 * - Documentos privados ligados a la versión vigente; archivos escritos antes de la transacción y borrados si falla.
 * - Nada de esto crea pagos, gastos, retenciones ni obligaciones de M10.
 */
class GestionGarantias
{
    private const CAMPOS = ['tipo', 'cobertura', 'condiciones', 'fecha_inicio', 'fecha_vencimiento'];

    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function crear(User $actor, Contrato $contrato, array $datos): GarantiaContrato
    {
        Gate::forUser($actor)->authorize('create', [GarantiaContrato::class, $contrato]);
        if ($previa = $this->previa($actor, $contrato, $datos['token_envio'])) {
            return $previa;
        }
        $this->fechas($datos);
        try {
            return DB::transaction(function () use ($actor, $contrato, $datos) {
                $operacion = Operacion::query()->whereKey($contrato->proyecto()->value('operacion_id'))->lockForUpdate()->firstOrFail();
                BloquearPresupuesto::exigirSinCierreConfirmado($operacion);
                $contrato = Contrato::query()->lockForUpdate()->findOrFail($contrato->id);
                Gate::forUser($actor)->authorize('create', [GarantiaContrato::class, $contrato]);
                $garantia = new GarantiaContrato;
                $garantia->forceFill($this->atributos($datos) + ['contrato_id' => $contrato->id, 'token_envio' => $datos['token_envio'],
                    'version' => 1, 'version_contrato' => $contrato->version, 'creada_por_id' => $actor->id])->save();
                $garantia->forceFill(['codigo' => sprintf('GAR-%06d', $garantia->id)])->save();
                $this->version($garantia, $actor, null);
                $this->auditoria->registrarGarantia('garantia.creada', $garantia, $actor, ['codigo', 'contrato_id', ...self::CAMPOS, 'version'],
                    ['contrato_id' => $contrato->id, 'version' => 1]);

                return $garantia;
            });
        } catch (UniqueConstraintViolationException $error) {
            if ($previa = $this->previa($actor, $contrato, $datos['token_envio'])) {
                return $previa;
            }
            throw $error;
        }
    }

    /** @return bool si publicó una versión nueva */
    public function actualizar(User $actor, GarantiaContrato $garantia, array $datos): bool
    {
        Gate::forUser($actor)->authorize('update', $garantia);
        $this->fechas($datos);

        return DB::transaction(function () use ($actor, $garantia, $datos) {
            $operacionId = $garantia->contrato->proyecto()->value('operacion_id');
            $operacion = Operacion::query()->whereKey($operacionId)->lockForUpdate()->firstOrFail();
            BloquearPresupuesto::exigirSinCierreConfirmado($operacion);
            Contrato::query()->lockForUpdate()->findOrFail($garantia->contrato_id);
            $actual = GarantiaContrato::query()->where('contrato_id', $garantia->contrato_id)->lockForUpdate()->findOrFail($garantia->id);
            Gate::forUser($actor)->authorize('update', $actual);
            if ($actual->version !== (int) $datos['version']) {
                throw ValidationException::withMessages(['version' => 'La garantía cambió desde que abriste el formulario. Vuelve a cargarlo.']);
            }
            $nuevos = $this->atributos($datos);
            $campos = array_values(array_filter(self::CAMPOS, fn (string $campo) => (string) $this->valor($actual, $campo) !== (string) $nuevos[$campo]));
            if ($campos === []) {
                return false;
            }
            $actual->forceFill($nuevos + ['version' => $actual->version + 1])->save();
            $this->version($actual, $actor, trim($datos['motivo']));
            $this->auditoria->registrarGarantia('garantia.actualizada', $actual, $actor, [...$campos, 'motivo', 'version'],
                ['contrato_id' => $actual->contrato_id, 'version' => $actual->version]);

            return true;
        });
    }

    /** @return array{0: DocumentoGarantia, 1: bool} documento y si se creó ahora (false en un reenvío) */
    public function documentar(User $actor, GarantiaContrato $garantia, array $datos, UploadedFile $archivo): array
    {
        Gate::forUser($actor)->authorize('documentar', $garantia);
        if ($previo = $this->documentoPrevio($actor, $garantia, $datos['token_envio'])) {
            return [$previo, false];
        }
        $guardado = ArchivosPrivados::guardar($archivo, 'garantias/'.$garantia->id, 'archivo');
        try {
            return [DB::transaction(function () use ($actor, $garantia, $datos, $guardado) {
                $operacionId = $garantia->contrato->proyecto()->value('operacion_id');
                $operacion = Operacion::query()->whereKey($operacionId)->lockForUpdate()->firstOrFail();
                BloquearPresupuesto::exigirSinCierreConfirmado($operacion);
                $actual = GarantiaContrato::query()->where('contrato_id', $garantia->contrato_id)->lockForUpdate()->findOrFail($garantia->id);
                Gate::forUser($actor)->authorize('documentar', $actual);
                if ($actual->version !== (int) $datos['version']) {
                    throw ValidationException::withMessages(['version' => 'La garantía cambió. Vuelve a cargar la ficha antes de adjuntar.']);
                }
                $documento = new DocumentoGarantia;
                $documento->forceFill($guardado + ['garantia_id' => $actual->id, 'version_garantia' => $actual->version,
                    'token_envio' => $datos['token_envio'], 'registrado_por_id' => $actor->id, 'created_at' => now()])->save();
                $this->auditoria->registrarGarantia('garantia.documentada', $actual, $actor, ['documento'],
                    ['contrato_id' => $actual->contrato_id, 'documento_id' => $documento->id]);

                return $documento;
            }), true];
        } catch (Throwable $error) {
            ArchivosPrivados::eliminar([$guardado['ruta']]);
            if ($error instanceof UniqueConstraintViolationException && ($previo = $this->documentoPrevio($actor, $garantia, $datos['token_envio']))) {
                return [$previo, false];
            }
            throw $error;
        }
    }

    private function fechas(array $datos): void
    {
        if ($datos['fecha_vencimiento'] < $datos['fecha_inicio']) {
            throw ValidationException::withMessages(['fecha_vencimiento' => 'El vencimiento no puede ser anterior al inicio.']);
        }
    }

    private function previa(User $actor, Contrato $contrato, string $token): ?GarantiaContrato
    {
        $previa = GarantiaContrato::query()->where('token_envio', $token)->first();
        if ($previa === null) {
            return null;
        }
        if ((int) $previa->contrato_id !== (int) $contrato->id || (int) $previa->creada_por_id !== $actor->id) {
            throw ValidationException::withMessages(['token_envio' => 'El formulario corresponde a otro contrato o a otra persona. Vuelve a abrirlo.']);
        }
        $previa->wasRecentlyCreated = false;

        return $previa;
    }

    private function documentoPrevio(User $actor, GarantiaContrato $garantia, string $token): ?DocumentoGarantia
    {
        $previo = DocumentoGarantia::query()->where('token_envio', $token)->first();
        if ($previo !== null && ((int) $previo->garantia_id !== (int) $garantia->id || (int) $previo->registrado_por_id !== $actor->id)) {
            throw ValidationException::withMessages(['token_envio' => 'El formulario corresponde a otra garantía o a otra persona. Vuelve a abrirlo.']);
        }

        return $previo;
    }

    private function atributos(array $datos): array
    {
        return ['tipo' => trim($datos['tipo']), 'cobertura' => trim($datos['cobertura']),
            'condiciones' => filled($datos['condiciones'] ?? null) ? trim($datos['condiciones']) : null,
            'fecha_inicio' => $datos['fecha_inicio'], 'fecha_vencimiento' => $datos['fecha_vencimiento']];
    }

    private function valor(GarantiaContrato $garantia, string $campo): ?string
    {
        return in_array($campo, ['fecha_inicio', 'fecha_vencimiento'], true) ? $garantia->{$campo}?->toDateString() : $garantia->{$campo};
    }

    private function version(GarantiaContrato $garantia, User $actor, ?string $motivo): void
    {
        $datos = ['codigo' => $garantia->codigo];
        foreach (self::CAMPOS as $campo) {
            $datos[$campo] = $this->valor($garantia, $campo);
        }
        $garantia->versiones()->forceCreate(['version' => $garantia->version, 'datos' => $datos, 'motivo' => $motivo,
            'registrada_por_id' => $actor->id, 'created_at' => now()]);
    }
}

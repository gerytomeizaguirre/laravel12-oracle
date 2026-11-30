<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\FacultadContractual;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\SolicitudHomologacion;
use App\Models\User;
use App\Queries\Proyectos\FacultadesContractuales;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class GestionHomologaciones
{
    public function __construct(private FacultadesContractuales $facultades, private RegistrarAuditoria $auditoria) {}

    public function solicitar(User $actor, Proveedor $proveedor, array $datos): SolicitudHomologacion
    {
        $v = Validator::make($datos, [
            'token_envio' => ['required', 'uuid'],
            'version' => ['required', 'integer', 'min:1'],
            'procesos' => ['required', 'array', 'min:1', 'max:20'],
            'procesos.*' => ['required', 'integer', 'distinct', 'min:1'],
            'motivo' => ['required', 'string', 'min:10', 'max:1000'],
        ])->validate();
        Gate::forUser($actor)->authorize('solicitarHomologacion', $proveedor);

        return DB::transaction(function () use ($actor, $proveedor, $v) {
            $actual = Proveedor::query()->whereKey($proveedor->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('solicitarHomologacion', $actual);
            $anterior = SolicitudHomologacion::query()->where('token_envio', $v['token_envio'])->first();
            if ($anterior) {
                if ((int) $anterior->proveedor_id !== (int) $actual->id
                    || (int) $anterior->solicitada_por_id !== (int) $actor->id
                    || (int) $anterior->version_proveedor !== (int) $v['version']
                    || $anterior->alcances()->orderBy('proceso_id')->pluck('proceso_id')->map(fn ($id) => (int) $id)->all()
                        !== collect($v['procesos'])->map(fn ($id) => (int) $id)->sort()->values()->all()
                    || $anterior->motivo !== trim($v['motivo'])) {
                    throw ValidationException::withMessages(['token_envio' => 'El token corresponde a otra solicitud.']);
                }

                return $anterior;
            }
            if ((int) $actual->version !== (int) $v['version'] || ! $actual->activo || $actual->tipo === null) {
                throw ValidationException::withMessages(['version' => 'El expediente cambió o requiere clasificación.']);
            }
            $ids = collect($v['procesos'])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $procesos = Proceso::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($procesos->count() !== count($ids) || $procesos->contains(fn (Proceso $p) => ! $p->activo)) {
                throw ValidationException::withMessages(['procesos' => 'Los procesos deben existir y estar activos.']);
            }
            // La ampliación se solicita expresamente; la decisión exige competencia en cada proceso.
            $solicitud = (new SolicitudHomologacion)->forceFill([
                'token_envio' => $v['token_envio'], 'proveedor_id' => $actual->id,
                'version_proveedor' => $actual->version, 'solicitada_por_id' => $actor->id,
                'estado' => 'pendiente', 'motivo' => trim($v['motivo']),
            ]);
            $solicitud->save();
            foreach ($procesos as $proceso) {
                $solicitud->alcances()->forceCreate(['area_id' => $proceso->area_id, 'proceso_id' => $proceso->id]);
            }
            $this->auditoria->registrarProveedor('proveedor.homologacion_solicitada', $actual, $actor,
                ['version'], ['solicitud_id' => $solicitud->id, 'procesos' => $ids]);

            return $solicitud;
        });
    }

    public function decidir(User $actor, SolicitudHomologacion $solicitud, array $datos): SolicitudHomologacion
    {
        $v = Validator::make($datos, [
            'resultado' => ['required', 'in:aprobada,rechazada'],
            'motivo' => ['required', 'string', 'min:10', 'max:1000'],
        ])->validate();

        return DB::transaction(function () use ($actor, $solicitud, $v) {
            $actual = Proveedor::query()->whereKey($solicitud->proveedor_id)->lockForUpdate()->firstOrFail();
            $pendiente = SolicitudHomologacion::query()->whereKey($solicitud->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('decidirHomologacion', $actual);
            if ($pendiente->estado !== 'pendiente') {
                if ((int) $pendiente->decidida_por_id === (int) $actor->id
                    && $pendiente->estado === $v['resultado'] && $pendiente->motivo_decision === trim($v['motivo'])) {
                    return $pendiente;
                }
                throw ValidationException::withMessages(['resultado' => 'La solicitud ya fue decidida.']);
            }
            if ((int) $actual->version !== (int) $pendiente->version_proveedor || ! $actual->activo) {
                throw ValidationException::withMessages(['version' => 'El expediente cambió; prepara una nueva solicitud.']);
            }
            if ($v['resultado'] === 'aprobada' && ! $actual->documentos()
                ->where('version_proveedor', $actual->version)->exists()) {
                throw ValidationException::withMessages(['resultado' => 'El expediente actual no contiene evidencia documental privada.']);
            }
            $preparadores = $actual->versiones()->pluck('registrada_por_id')->map(fn ($id) => (int) $id)->all();
            if ((int) $pendiente->solicitada_por_id === (int) $actor->id
                || in_array((int) $actor->id, $preparadores, true)) {
                throw ValidationException::withMessages(['resultado' => 'Una persona que preparó el expediente no puede homologarlo.']);
            }
            $alcances = $pendiente->alcances()->orderBy('proceso_id')->get();
            if ($alcances->isEmpty()) {
                throw ValidationException::withMessages(['resultado' => 'La solicitud no tiene ámbito verificable.']);
            }
            foreach ($alcances as $alcance) {
                $proceso = Proceso::query()->lockForUpdate()->findOrFail($alcance->proceso_id);
                if (! $proceso->activo || (int) $proceso->area_id !== (int) $alcance->area_id
                    || ! $this->facultades->tiene($actor, (int) $alcance->area_id,
                        (int) $alcance->proceso_id, FacultadContractual::Responsable)) {
                    throw ValidationException::withMessages(['resultado' => 'Falta designación vigente para uno de los procesos solicitados.']);
                }
            }
            $pendiente->forceFill(['estado' => $v['resultado'], 'motivo_decision' => trim($v['motivo']),
                'decidida_por_id' => $actor->id, 'decidida_at' => now()])->save();
            $this->auditoria->registrarProveedor('proveedor.homologacion_decidida', $actual, $actor,
                ['version'], ['solicitud_id' => $pendiente->id, 'resultado' => $v['resultado']]);

            return $pendiente;
        });
    }

    public static function homologadoPara(Proveedor $proveedor, int $areaId, int $procesoId): bool
    {
        return $proveedor->activo && $proveedor->tipo !== null && $procesoId > 0
            && SolicitudHomologacion::query()->where('proveedor_id', $proveedor->id)
                ->where('version_proveedor', $proveedor->version)->where('estado', 'aprobada')
                ->whereHas('alcances', fn ($q) => $q->where('area_id', $areaId)->where('proceso_id', $procesoId))->exists();
    }
}

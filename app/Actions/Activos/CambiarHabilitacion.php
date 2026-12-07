<?php

namespace App\Actions\Activos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoInfraestructura;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Activa o desactiva administrativamente un tipo o un activo. Nunca borra: los activos conservan su
 * tipo e infraestructura. No modifica el estado técnico.
 */
class CambiarHabilitacion
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, TipoActivo|Activo $ficha, bool $activo): void
    {
        DB::transaction(function () use ($actor, $ficha, $activo) {
            Gate::forUser($actor)->authorize('update', $ficha);
            $ficha = $ficha->newQuery()->lockForUpdate()->findOrFail($ficha->id);
            if ($activo && $ficha instanceof Activo) {
                $infraestructura = InfraestructuraCritica::query()->lockForUpdate()->findOrFail($ficha->infraestructura_id);
                if ($infraestructura->estado === EstadoInfraestructura::DadaDeBaja) {
                    throw ValidationException::withMessages(['estado' => 'Reactiva primero la infraestructura del activo.']);
                }
            }
            if ($ficha->activo === $activo) {
                return;
            }
            $ficha->forceFill(['activo' => $activo])->save();
            $tipo = $ficha instanceof TipoActivo ? 'tipo_activo' : 'activo';
            $this->auditoria->registrarActivos($tipo.($activo ? '.activado' : '.desactivado'), $ficha, $actor,
                ['activo'], ['activo' => ['antes' => ! $activo, 'despues' => $activo]]);
        });
    }
}

<?php

namespace App\Actions\Procesos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoInfraestructura;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CambiarEstado
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Proceso|Subarea $ficha, bool $activo, ?string $motivo = null): void
    {
        DB::transaction(function () use ($actor, $ficha, $activo, $motivo) {
            Gate::forUser($actor)->authorize('update', $ficha);
            $padre = $ficha instanceof Subarea ? Proceso::query()->lockForUpdate()->findOrFail($ficha->proceso_id) : null;
            $ficha = $ficha->newQuery()->lockForUpdate()->findOrFail($ficha->id);
            if ($activo && $padre && ! $padre->activo) {
                throw ValidationException::withMessages(['estado' => 'Activa primero el proceso.']);
            }
            $proceso = $padre ?? $ficha;
            if ($activo && $proceso->area_id !== null
                && ! Area::query()->whereKey($proceso->area_id)->where('activo', true)->exists()) {
                throw ValidationException::withMessages(['estado' => 'Activa primero el área administrativa del proceso.']);
            }
            if ($ficha->activo === $activo) {
                return;
            }
            if (! $activo && $ficha instanceof Subarea) {
                $vigentes = InfraestructuraCritica::query()->where('subarea_id', $ficha->id)
                    ->where('estado', '!=', EstadoInfraestructura::DadaDeBaja->value)->count();
                if ($vigentes > 0) {
                    throw ValidationException::withMessages(['estado' => "La subárea tiene {$vigentes} infraestructura(s) crítica(s) vigente(s). Cámbialas de subárea o dalas de baja antes de desactivarla."]);
                }
            }
            $motivo = trim((string) $motivo);
            if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
                throw ValidationException::withMessages(['motivo' => 'Explica el cambio de estado en 10 a 1,000 caracteres.']);
            }
            $ficha->forceFill(['activo' => $activo])->save();
            $tipo = $ficha instanceof Proceso ? 'proceso' : 'subarea';
            $this->auditoria->registrarOrganizacion($tipo.($activo ? '.activado' : '.desactivado'), $ficha, $actor,
                ['activo', 'motivo'], ['activo' => ['antes' => ! $activo, 'despues' => $activo], 'motivo' => $motivo]);
        });
    }
}

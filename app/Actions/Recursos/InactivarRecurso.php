<?php

namespace App\Actions\Recursos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoRecurso;
use App\Models\Recurso;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M9.1: inactivación administrativa con motivo, actor y fecha. No borra el recurso ni sus reservas: las
 * históricas siguen consultables. Con reservas vigentes del M5 preliminar (pendientes o en uso) se rechaza:
 * primero se cancelan con motivo o se liberan. La ausencia de tablas futuras (M9.2–M9.3) no se interpreta
 * como ausencia de compromisos: solo se comprueban los datos reales existentes.
 *
 * Bloqueo: recurso → reservas, como ActualizarRecurso.
 */
class InactivarRecurso
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Recurso $recurso, int $version, string $motivo): Recurso
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
            throw ValidationException::withMessages(['motivo' => 'Explica el motivo de la inactivación (de 10 a 1000 caracteres).'])->errorBag('inactivacion');
        }

        return DB::transaction(function () use ($actor, $recurso, $version, $motivo) {
            $recurso = Recurso::query()->lockForUpdate()->findOrFail($recurso->getKey());
            if ($recurso->inactivo() && (int) $recurso->inactivado_por_id === (int) $actor->id && $recurso->motivo_inactivacion === $motivo) {
                return $recurso;
            }
            Gate::forUser($actor)->authorize('inactivar', $recurso);
            if ((int) $recurso->version !== $version) {
                throw ValidationException::withMessages(['version' => 'Otra persona modificó el recurso después de que abriste la ficha. Revisa los datos actuales y vuelve a intentarlo.'])->errorBag('inactivacion');
            }
            $vigentes = $recurso->reservas()->vigentes()->lockForUpdate()->orderBy('inicio')->get(['id', 'codigo', 'estado']);
            if ($vigentes->isNotEmpty()) {
                throw ValidationException::withMessages(['motivo' => 'No se puede inactivar: el recurso tiene reservas vigentes ('
                    .$vigentes->take(5)->pluck('codigo')->implode(', ').($vigentes->count() > 5 ? '…' : '')
                    .'). Cancela con motivo las pendientes y libera las unidades en uso antes de inactivarlo.'])->errorBag('inactivacion');
            }

            $anterior = $recurso->getRawOriginal('estado');
            $recurso->forceFill([
                'estado' => EstadoRecurso::Inactivo, 'inactivado_por_id' => $actor->id, 'inactivado_at' => now(),
                'motivo_inactivacion' => $motivo, 'version' => (int) $recurso->version + 1,
            ])->save();
            $this->auditoria->registrarRecurso('recurso.inactivado', $recurso, $actor, ['estado', 'motivo', 'version'], [
                'estado' => ['antes' => $anterior, 'despues' => EstadoRecurso::Inactivo->value],
                'version' => ['antes' => $version, 'despues' => $version + 1],
            ]);

            return $recurso;
        });
    }
}

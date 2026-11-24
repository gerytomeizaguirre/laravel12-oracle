<?php

namespace App\Actions\Activos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Activo;
use App\Models\Proceso;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Habilita o retira un tipo para un proceso (proceso_tipo_activo). Retirar desactiva la relación sin
 * borrarla, y solo se permite si ningún activo (activo o inactivo) usa esa combinación proceso–tipo.
 *
 * Concurrencia: bloqueos proceso → tipo → relación, el mismo orden que GuardarActivo (que antes bloquea
 * el activo editado). Ambas acciones se serializan en la fila del proceso, y las comprobaciones cruzadas
 * (relación vigente al crear, activos dependientes al retirar) son lecturas con bloqueo: en InnoDB
 * REPEATABLE READ devuelven la última versión confirmada, no la instantánea de la transacción.
 */
class CambiarAplicabilidad
{
    public const MENSAJE_DEPENDIENTES = 'No se puede retirar este tipo del proceso porque existen activos registrados que dependen de esta relación';

    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, TipoActivo $tipo, Proceso $proceso, bool $aplicable): void
    {
        DB::transaction(function () use ($actor, $tipo, $proceso, $aplicable) {
            Gate::forUser($actor)->authorize('update', $tipo);
            $proceso = Proceso::query()->lockForUpdate()->findOrFail($proceso->id);
            $tipo = TipoActivo::query()->lockForUpdate()->findOrFail($tipo->id);
            if ($aplicable && ! $tipo->activo) {
                throw ValidationException::withMessages(['estado' => 'Activa el tipo antes de habilitarlo en un proceso.']);
            }
            $anterior = DB::table('proceso_tipo_activo')->where('proceso_id', $proceso->id)
                ->where('tipo_activo_id', $tipo->id)->lockForUpdate()->first();
            abort_if(! $aplicable && ! $anterior, 404);
            if ($anterior && (bool) $anterior->activo === $aplicable) {
                return;
            }
            if (! $aplicable) {
                // Cuenta activos habilitados e inactivos; ninguno se modifica.
                $dependientes = Activo::query()->where('proceso_id', $proceso->id)->where('tipo_activo_id', $tipo->id)
                    ->lockForUpdate()->pluck('id')->count();
                if ($dependientes > 0) {
                    throw ValidationException::withMessages([
                        'estado' => self::MENSAJE_DEPENDIENTES." ({$dependientes} en {$proceso->codigo}). Cambia antes su tipo o su proceso.",
                    ]);
                }
                // F1.3: tampoco si hay reglas vigentes del catálogo de actividades para esta combinación.
                $reglas = DB::table('aplicaciones_catalogo')->where('nivel', 'tipo_activo')->where('proceso_id', $proceso->id)
                    ->where('tipo_activo_id', $tipo->id)->where('activo', true)->lockForUpdate()->pluck('id')->count();
                if ($reglas > 0) {
                    throw ValidationException::withMessages([
                        'estado' => "No se puede retirar este tipo del proceso porque hay {$reglas} ".($reglas === 1 ? 'regla vigente' : 'reglas vigentes')
                            .' del catálogo de actividades para esta combinación. Retíralas antes desde cada plantilla.',
                    ]);
                }
            }
            $tipo->procesos()->syncWithoutDetaching([$proceso->id => ['activo' => $aplicable]]);
            $this->auditoria->registrarActivos($aplicable ? 'tipo_activo.aplicado' : 'tipo_activo.retirado', $tipo, $actor, ['aplicabilidad'], [
                'proceso_id' => ['antes' => null, 'despues' => $proceso->id],
                'aplicable' => ['antes' => $anterior ? (bool) $anterior->activo : null, 'despues' => $aplicable],
            ]);
        });
    }
}

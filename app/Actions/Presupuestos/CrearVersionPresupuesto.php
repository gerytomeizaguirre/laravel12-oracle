<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoVersionPresupuesto;
use App\Models\Operacion;
use App\Models\User;
use App\Models\VersionPresupuesto;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M10.1 (RF-080): crea la versión N+1 en borrador copiando las partidas de la última versión decidida (devuelta,
 * rechazada o aprobada). La versión base se conserva intacta; la versión aprobada sigue siendo la autorizada
 * hasta que la nueva se apruebe. Solo puede haber una versión abierta (borrador o presentada).
 */
class CrearVersionPresupuesto
{
    public function __construct(private BloquearPresupuesto $bloquear, private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Operacion $operacion, string $token): VersionPresupuesto
    {
        try {
            return DB::transaction(function () use ($actor, $operacion, $token) {
                $operacion = $this->bloquear->orden($actor, $operacion);
                $presupuesto = $this->bloquear->presupuesto($operacion);

                $previa = VersionPresupuesto::query()->where('token_envio', $token)->first();
                if ($previa !== null) {
                    if ((int) $previa->presupuesto_id !== (int) $presupuesto->id || (int) $previa->creada_por_id !== $actor->id) {
                        throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado. Actualiza la página.']);
                    }

                    return $previa;
                }

                $base = VersionPresupuesto::query()->where('presupuesto_id', $presupuesto->id)->orderByDesc('numero')->lockForUpdate()->firstOrFail();
                if ($base->estado->abierta()) {
                    throw ValidationException::withMessages(['version' => "La versión {$base->numero} sigue «{$base->estado->etiqueta()}»: complétala o espera su decisión antes de crear otra."]);
                }

                $version = $presupuesto->versiones()->forceCreate([
                    'numero' => $base->numero + 1, 'estado' => EstadoVersionPresupuesto::Borrador, 'total_estimado' => '0.00',
                    'justificacion' => $base->justificacion, 'version_base_id' => $base->id, 'token_envio' => $token, 'creada_por_id' => $actor->id,
                ]);
                foreach ($base->partidas()->get() as $partida) {
                    $version->partidas()->forceCreate($partida->only(['categoria_presupuestaria_id', 'concepto', 'cantidad', 'unidad', 'precio_unitario', 'importe', 'orden']));
                }
                $total = $this->bloquear->recalcular($version);

                $this->auditoria->registrarPresupuesto('presupuesto.version_creada', $presupuesto, $actor, ['version', 'estado'], [
                    'version_id' => $version->id, 'version_numero' => $version->numero, 'version_base_id' => $base->id,
                    'version_estado' => EstadoVersionPresupuesto::Borrador->value, 'total_estimado' => $total,
                ]);

                return $version;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['version' => 'Otra persona creó una versión al mismo tiempo. Actualiza la página.']);
        }
    }
}

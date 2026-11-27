<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Operacion;
use App\Models\User;
use App\Models\VersionPresupuesto;
use Illuminate\Support\Facades\DB;

/** M10.1: edita la justificación de la versión en borrador. La moneda del presupuesto no cambia (evita totales mezclados). */
class EditarBorrador
{
    public function __construct(private BloquearPresupuesto $bloquear, private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Operacion $operacion, int $versionId, ?string $justificacion): VersionPresupuesto
    {
        return DB::transaction(function () use ($actor, $operacion, $versionId, $justificacion) {
            $operacion = $this->bloquear->orden($actor, $operacion);
            $presupuesto = $this->bloquear->presupuesto($operacion);
            $version = $this->bloquear->version($presupuesto, $versionId);
            $this->bloquear->exigirBorrador($version);

            $justificacion = ($j = trim((string) $justificacion)) === '' ? null : $j;
            if ($version->justificacion !== $justificacion) {
                $version->forceFill(['justificacion' => $justificacion])->save();
                $this->auditoria->registrarPresupuesto('presupuesto.borrador_editado', $presupuesto, $actor, ['justificacion'], [
                    'version_id' => $version->id, 'version_numero' => $version->numero,
                ]);
            }

            return $version;
        });
    }
}

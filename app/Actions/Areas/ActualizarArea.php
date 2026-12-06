<?php

namespace App\Actions\Areas;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ActualizarArea
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private VerificarSupervisores $supervisores,
        private GestionarAprobadorArea $aprobadores) {}

    /** @param  array{nombre: string, descripcion: ?string, responsable_id: ?int, supervisores: list<int>}  $datos */
    public function ejecutar(User $actor, Area $area, array $datos): Area
    {
        return DB::transaction(function () use ($actor, $area, $datos) {
            $area = Area::query()->lockForUpdate()->findOrFail($area->getKey());
            $nuevos = $this->supervisores->conjuntoFinal($datos['responsable_id'], $datos['supervisores']);
            $anteriores = $area->supervisores()->orderBy('users.id')->pluck('users.id')->map(fn ($id) => (int) $id)->all();
            $responsableAnterior = $area->responsable_id;

            // El código es inmutable: identifica al área en registros e informes.
            $area->forceFill([
                'nombre' => $datos['nombre'],
                'descripcion' => $datos['descripcion'],
                'responsable_id' => $datos['responsable_id'],
            ]);
            $campos = array_keys($area->getDirty());
            $area->save();

            $valores = [];
            if (in_array('responsable_id', $campos, true)) {
                $valores['responsable_id'] = ['antes' => $responsableAnterior, 'despues' => $area->responsable_id];
            }
            if ($nuevos !== $anteriores) {
                $area->supervisores()->sync($nuevos);
                $this->aprobadores->revocarPorRetiro($actor, $area, array_values(array_diff($anteriores, $nuevos)));
                $campos[] = 'supervisores';
                $valores['supervisores'] = ['antes' => $anteriores, 'despues' => $nuevos];
            }

            if ($campos !== []) {
                $this->auditoria->registrarArea('area.actualizada', $area, $actor, $campos, $valores);
            }

            return $area;
        });
    }
}

<?php

namespace App\Actions\Areas;

use App\Actions\Presupuestos\RevocarDesignacionesEconomicas;
use App\Actions\Proyectos\RevocarDesignacionesContractuales;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Area;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ActualizarArea
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private VerificarSupervisores $supervisores,
        private GestionarAprobadorArea $aprobadores,
        private RevocarDesignacionesEconomicas $designaciones,
        private RevocarDesignacionesContractuales $designacionesContractuales,
    ) {}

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
                $this->impedirRetiroConOperaciones($area, array_values(array_diff($anteriores, $nuevos)));
                $area->supervisores()->sync($nuevos);
                $this->aprobadores->revocarPorRetiro($actor, $area, array_values(array_diff($anteriores, $nuevos)));
                // D11 (causa 3): las designaciones económicas ordinarias del área se revocan al salir de ella.
                foreach (array_diff($anteriores, $nuevos) as $retirado) {
                    $this->designaciones->porSalidaArea($actor, (int) $retirado, (int) $area->id);
                    $this->designacionesContractuales->porSalidaArea($actor, (int) $retirado, (int) $area->id);
                }
                $campos[] = 'supervisores';
                $valores['supervisores'] = ['antes' => $anteriores, 'despues' => $nuevos];
            }

            if ($campos !== []) {
                $this->auditoria->registrarArea('area.actualizada', $area, $actor, $campos, $valores);
            }

            return $area;
        });
    }

    /**
     * No dejar operaciones activas sin supervisor habilitado: quien supervisa operaciones no
     * terminales del área no puede ser retirado de ella hasta reasignarlas.
     *
     * @param  list<int>  $retirados
     */
    private function impedirRetiroConOperaciones(Area $area, array $retirados): void
    {
        if ($retirados === []) {
            return;
        }

        $codigos = $area->operaciones()->noTerminales()->whereIn('supervisor_id', $retirados)
            ->lockForUpdate()->orderBy('codigo')->pluck('codigo');
        if ($codigos->isNotEmpty()) {
            throw ValidationException::withMessages([
                'supervisores' => 'No se puede retirar a un supervisor que tiene a cargo las operaciones activas '
                    .$codigos->implode(', ').'. Asígnales otro supervisor del área primero.',
            ]);
        }
    }
}

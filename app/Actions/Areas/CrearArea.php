<?php

namespace App\Actions\Areas;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Area;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CrearArea
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private VerificarSupervisores $supervisores,
    ) {}

    /** @param  array{codigo: string, nombre: string, descripcion: ?string, responsable_id: ?int, supervisores: list<int>, activo: bool}  $datos */
    public function ejecutar(User $actor, array $datos): Area
    {
        try {
            return DB::transaction(function () use ($actor, $datos) {
                $supervisores = $this->supervisores->conjuntoFinal($datos['responsable_id'], $datos['supervisores']);

                $area = new Area;
                $area->forceFill([
                    'codigo' => $datos['codigo'],
                    'nombre' => $datos['nombre'],
                    'descripcion' => $datos['descripcion'],
                    'responsable_id' => $datos['responsable_id'],
                    'activo' => $datos['activo'],
                    'creado_por_id' => $actor->id,
                ])->save();
                $area->supervisores()->sync($supervisores);

                $this->auditoria->registrarArea('area.creada', $area, $actor,
                    ['codigo', 'nombre', 'descripcion', 'responsable_id', 'activo', 'supervisores'], [
                        'codigo' => ['antes' => null, 'despues' => $area->codigo],
                        'activo' => ['antes' => null, 'despues' => $area->activo],
                        'responsable_id' => ['antes' => null, 'despues' => $area->responsable_id],
                        'supervisores' => ['antes' => [], 'despues' => $supervisores],
                    ]);

                return $area;
            });
        } catch (UniqueConstraintViolationException) {
            // Otra solicitud registró el mismo código entre la validación y la escritura.
            throw ValidationException::withMessages(['codigo' => 'El valor de código ya está registrado.']);
        }
    }
}

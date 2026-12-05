<?php

namespace App\Http\Controllers\Inventario;

use App\Actions\Inventario\RegistrarMovimientoMaterial;
use App\Http\Controllers\Controller;
use App\Models\Actividad;
use App\Models\Mantenimiento;
use App\Models\Material;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Inventario de consumo: consumo y devolución de materiales desde una actividad (M5) o un mantenimiento (M6). La acción
 * reautoriza el contexto con bloqueo y rechaza materiales ajenos a su área o proceso, aunque se envíe otro ID.
 */
class MaterialUsadoController extends Controller
{
    public function actividad(Request $request, Actividad $actividad, string $operacion, RegistrarMovimientoMaterial $movimientos): RedirectResponse
    {
        $this->registrar($request, $actividad, $operacion, $movimientos);

        return redirect()->to(route('actividades.show', $actividad).'#materiales')->with('status', $this->mensaje($operacion));
    }

    public function mantenimiento(Request $request, Mantenimiento $mantenimiento, string $operacion, RegistrarMovimientoMaterial $movimientos): RedirectResponse
    {
        $this->registrar($request, $mantenimiento, $operacion, $movimientos);

        return redirect()->to(route('mantenimientos.show', $mantenimiento).'#materiales')->with('status', $this->mensaje($operacion));
    }

    private function registrar(Request $request, Actividad|Mantenimiento $contexto, string $operacion, RegistrarMovimientoMaterial $movimientos): void
    {
        Gate::authorize($contexto instanceof Actividad ? 'agregarSeguimiento' : 'ejecutar', $contexto);
        $id = $request->input('material_id');
        $material = is_numeric($id) ? Material::query()->find((int) $id) : null;
        if ($material === null) {
            throw ValidationException::withMessages(['material_id' => 'Selecciona un material activo del área (y del proceso) de este trabajo.'])->errorBag($operacion);
        }
        $datos = $request->only(['cantidad', 'token_envio']);
        try {
            $operacion === 'consumo'
                ? $movimientos->consumo($request->user(), $material, $contexto, $datos)
                : $movimientos->devolucion($request->user(), $material, $contexto, $datos);
        } catch (ValidationException $e) {
            throw $e->errorBag($operacion);
        }
    }

    private function mensaje(string $operacion): string
    {
        return $operacion === 'consumo' ? 'Consumo de material registrado.' : 'Devolución de material registrada.';
    }
}

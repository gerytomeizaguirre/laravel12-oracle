<?php

namespace App\Http\Controllers\Inventario;

use App\Actions\Inventario\RegistrarMovimientoMaterial;
use App\Http\Controllers\Controller;
use App\Models\Mantenimiento;
use App\Models\Material;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Inventario de consumo: consumo y devolución de materiales desde un mantenimiento. La acción
 * reautoriza el contexto con bloqueo y rechaza materiales ajenos a la infraestructura del trabajo, aunque se envíe otro ID.
 */
class MaterialUsadoController extends Controller
{
    public function mantenimiento(Request $request, Mantenimiento $mantenimiento, string $operacion, RegistrarMovimientoMaterial $movimientos): RedirectResponse
    {
        $this->registrar($request, $mantenimiento, $operacion, $movimientos);

        return redirect()->to(route('mantenimientos.show', $mantenimiento).'#materiales')->with('status', $this->mensaje($operacion));
    }

    private function registrar(Request $request, Mantenimiento $contexto, string $operacion, RegistrarMovimientoMaterial $movimientos): void
    {
        Gate::authorize('ejecutar', $contexto);
        $id = $request->input('material_id');
        $material = is_numeric($id) ? Material::query()->find((int) $id) : null;
        if ($material === null) {
            throw ValidationException::withMessages(['material_id' => 'Selecciona un material activo del inventario de la infraestructura de este trabajo.'])->errorBag($operacion);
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

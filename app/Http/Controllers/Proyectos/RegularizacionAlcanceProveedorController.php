<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\RegularizarAlcanceProveedor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Proyectos\RegularizarAlcanceProveedorSolicitud;
use App\Models\Area;
use App\Models\Proceso;
use App\Models\Proveedor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * B-31 (opción B): paso administrativo del Administrador sobre proveedores históricos sin alcance completo. Muestra
 * solo datos mínimos (código, razón social, área y proceso actuales); nunca la ficha, documentos ni contratos (B-23).
 */
class RegularizacionAlcanceProveedorController extends Controller
{
    public function edit(Proveedor $proveedor): View
    {
        Gate::authorize('regularizarAlcance', $proveedor);

        return view('proveedores.alcance', [
            'proveedor' => $proveedor,
            'areaActual' => $proveedor->area_id ? Area::query()->find($proveedor->area_id, ['id', 'codigo', 'nombre']) : null,
            'procesoActual' => $proveedor->proceso_id ? Proceso::query()->find($proveedor->proceso_id, ['id', 'codigo', 'nombre', 'area_id']) : null,
            'areas' => Area::query()->where('activo', true)->when($proveedor->area_id, fn ($q, $id) => $q->whereKey($id))
                ->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
            'procesos' => Proceso::query()->where('activo', true)->whereNotNull('area_id')
                ->when($proveedor->proceso_id, fn ($q, $id) => $q->whereKey($id))
                ->when($proveedor->area_id, fn ($q, $id) => $q->where('area_id', $id))
                ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'area_id']),
        ]);
    }

    public function update(RegularizarAlcanceProveedorSolicitud $request, Proveedor $proveedor, RegularizarAlcanceProveedor $regularizar): RedirectResponse
    {
        $regularizar->ejecutar($request->user(), $proveedor, $request->datos());

        return redirect()->route('proveedores.index')
            ->with('status', "Alcance de {$proveedor->codigo} registrado. El tipo y la homologación los completa el Gestor contractual del proceso.");
    }
}

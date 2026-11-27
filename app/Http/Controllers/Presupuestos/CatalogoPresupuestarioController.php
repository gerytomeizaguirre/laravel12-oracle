<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\GestionarCatalogoPresupuestario;
use App\Http\Controllers\Controller;
use App\Http\Requests\Presupuestos\CatalogoPresupuestarioSolicitud;
use App\Models\CategoriaPresupuestaria;
use App\Models\Moneda;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** M10.1: catálogos de monedas y categorías presupuestarias (solo Administrador; la ruta exige presupuestos.administrar). */
class CatalogoPresupuestarioController extends Controller
{
    public function index(): View
    {
        return view('presupuestos.catalogos', [
            'monedas' => Moneda::query()->orderBy('codigo')->get(),
            'categorias' => CategoriaPresupuestaria::query()->orderBy('nombre')->get(),
        ]);
    }

    public function store(CatalogoPresupuestarioSolicitud $request, GestionarCatalogoPresupuestario $gestionar): RedirectResponse
    {
        $ficha = $gestionar->crear($request->user(), $request->validated('tipo'), $request->validated());
        $tipo = $ficha instanceof Moneda ? 'Moneda' : 'Categoría';

        return redirect()->route('catalogos-presupuestarios.index')->with('status', "{$tipo} {$ficha->codigo} registrada.");
    }

    public function monedaEstado(Request $request, Moneda $moneda, GestionarCatalogoPresupuestario $gestionar): RedirectResponse
    {
        $gestionar->cambiarEstado($request->user(), $moneda, $request->boolean('activo'));

        return redirect()->route('catalogos-presupuestarios.index')->with('status', "Moneda {$moneda->codigo} ".($request->boolean('activo') ? 'activada.' : 'desactivada: los presupuestos existentes la conservan.'));
    }

    public function categoriaEstado(Request $request, CategoriaPresupuestaria $categoria, GestionarCatalogoPresupuestario $gestionar): RedirectResponse
    {
        $gestionar->cambiarEstado($request->user(), $categoria, $request->boolean('activo'));

        return redirect()->route('catalogos-presupuestarios.index')->with('status', "Categoría {$categoria->codigo} ".($request->boolean('activo') ? 'activada.' : 'desactivada: las partidas existentes la conservan.'));
    }
}

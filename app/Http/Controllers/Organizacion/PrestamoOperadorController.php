<?php

namespace App\Http\Controllers\Organizacion;

use App\Actions\Organizacion\GestionPrestamos;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\PrestamoOperador;
use App\Models\ProyectoInfraestructura;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Préstamo temporal de operadores (etapa 1b). El Supervisor de destino solicita y pide prórrogas; el de origen
 * decide. Cada Supervisor ve los préstamos que tocan sus infraestructuras; Administrador y Auditor los consultan todos.
 */
class PrestamoOperadorController extends Controller
{
    public function index(Request $request, AlcanceInfraestructura $alcance): View
    {
        $actor = $request->user();
        $gestionadas = $alcance->gestionadas($actor);
        $consultaTodo = in_array($actor->rol, [Rol::Administrador->value, Rol::Auditor->value], true);
        abort_unless($actor->activo && ($consultaTodo || $gestionadas !== []), 403);

        $prestamos = PrestamoOperador::query()->with(['operador:id,name', 'origen:id,codigo,nombre', 'destino:id,codigo,nombre', 'mantenimiento:id,codigo,nombre', 'proyectoInfraestructura:id,codigo,nombre'])
            ->when(! $consultaTodo, fn ($q) => $q->where(fn ($w) => $w->whereIn('origen_id', $gestionadas)->orWhereIn('destino_id', $gestionadas)))
            ->orderByDesc('id')->limit(100)->get();

        return view('prestamos-operador.index', [
            'prestamos' => $prestamos,
            'gestionadas' => $gestionadas,
            'destinos' => InfraestructuraCritica::query()->whereIn('id', $gestionadas)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
            'operadores' => $gestionadas === [] ? collect() : User::query()->where('rol', Rol::Operador->value)->where('activo', true)
                ->whereNotNull('infraestructura_base_id')->whereNotIn('infraestructura_base_id', $gestionadas)
                ->with('infraestructuraBase:id,codigo')->orderBy('name')->get(['id', 'name', 'infraestructura_base_id']),
            'mantenimientos' => $gestionadas === [] ? collect() : Mantenimiento::query()->whereHas('activo', fn ($q) => $q->whereIn('infraestructura_id', $gestionadas))
                ->whereIn('estado', ['programado', 'en_ejecucion'])->orderByDesc('id')->limit(100)->get(['id', 'codigo', 'nombre']),
            'proyectos' => $gestionadas === [] ? collect() : ProyectoInfraestructura::query()->whereIn('infraestructura_id', $gestionadas)
                ->whereNotIn('estado', ['cerrado', 'cancelado'])->orderByDesc('id')->limit(100)->get(['id', 'codigo', 'nombre']),
        ]);
    }

    public function store(Request $request, GestionPrestamos $gestion): RedirectResponse
    {
        $datos = $request->validate([
            'operador_id' => ['required', 'integer', 'min:1'], 'destino_id' => ['required', 'integer', 'min:1'],
            'inicio' => ['required', 'date_format:Y-m-d'], 'fin' => ['required', 'date_format:Y-m-d'], 'motivo' => ['required', 'string', 'min:5', 'max:500'],
            'mantenimiento_id' => ['nullable', 'integer', 'min:1'], 'proyecto_infraestructura_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $gestion->solicitar($request->user(), ['operador_id' => (int) $datos['operador_id'], 'destino_id' => (int) $datos['destino_id'],
            'inicio' => $datos['inicio'], 'fin' => $datos['fin'], 'motivo' => $datos['motivo'],
            'mantenimiento_id' => isset($datos['mantenimiento_id']) ? (int) $datos['mantenimiento_id'] : null,
            'proyecto_infraestructura_id' => isset($datos['proyecto_infraestructura_id']) ? (int) $datos['proyecto_infraestructura_id'] : null]);

        return redirect()->route('prestamos-operador.index')->with('status', 'Préstamo solicitado: queda pendiente de la autorización del Supervisor de origen.');
    }

    public function decidir(Request $request, PrestamoOperador $prestamo, GestionPrestamos $gestion): RedirectResponse
    {
        $datos = $request->validate(['decision' => ['required', 'in:autorizar,rechazar'], 'motivo_decision' => ['nullable', 'string', 'max:500']]);
        $gestion->decidir($request->user(), $prestamo, $datos['decision'] === 'autorizar', $datos['motivo_decision'] ?? null);

        return back()->with('status', $datos['decision'] === 'autorizar' ? 'Préstamo autorizado.' : 'Préstamo rechazado.');
    }

    public function prorroga(Request $request, PrestamoOperador $prestamo, GestionPrestamos $gestion): RedirectResponse
    {
        $datos = $request->validate(['prorroga_hasta' => ['required', 'date_format:Y-m-d'], 'motivo_prorroga' => ['required', 'string', 'min:5', 'max:500']]);
        $gestion->solicitarProrroga($request->user(), $prestamo, $datos['prorroga_hasta'], $datos['motivo_prorroga']);

        return back()->with('status', 'Prórroga solicitada al Supervisor de origen.');
    }

    public function decidirProrroga(Request $request, PrestamoOperador $prestamo, GestionPrestamos $gestion): RedirectResponse
    {
        $datos = $request->validate(['decision' => ['required', 'in:autorizar,rechazar']]);
        $gestion->decidirProrroga($request->user(), $prestamo, $datos['decision'] === 'autorizar');

        return back()->with('status', $datos['decision'] === 'autorizar' ? 'Prórroga autorizada.' : 'Prórroga rechazada.');
    }
}

<?php

namespace App\Http\Controllers\Medicion;

use App\Actions\Medicion\GuardarMedidor;
use App\Actions\Medicion\RegistrarLectura;
use App\Actions\Medicion\SustituirMedidor;
use App\Enums\EstadoAlertaCondicion;
use App\Enums\EstadoLectura;
use App\Http\Controllers\Controller;
use App\Http\Requests\Medicion\GuardarMedidorSolicitud;
use App\Http\Requests\Medicion\RegistrarLecturaSolicitud;
use App\Http\Requests\Medicion\SustituirMedidorSolicitud;
use App\Models\Activo;
use App\Models\AlertaCondicion;
use App\Models\LecturaMedidor;
use App\Models\Medidor;
use App\Models\VariableMedicion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Fase 4 (D-03): medidores y lecturas de un activo. La lógica vive en las acciones de App\Actions\Medicion. */
class MedicionController extends Controller
{
    public function show(Request $request, Activo $activo): View
    {
        Gate::authorize('view', $activo);
        $filtros = $request->validate([
            'medidor' => ['nullable', 'integer', Rule::exists('medidores', 'id')->where('activo_id', $activo->id)],
            'estado' => ['nullable', Rule::enum(EstadoLectura::class)],
        ]);
        $medidores = Medidor::query()->where('activo_id', $activo->id)->with(['variable', 'reemplaza:id,nombre'])
            ->orderByDesc('activo')->orderBy('nombre')->get();
        $ultimas = LecturaMedidor::query()->whereIn('id', LecturaMedidor::query()->selectRaw('max(id)')->whereIn('medidor_id', $medidores->pluck('id'))
            ->where('estado', EstadoLectura::Valida->value)->groupBy('medidor_id'))->get()->keyBy('medidor_id');
        $lecturas = LecturaMedidor::query()->where('activo_id', $activo->id)
            ->when($filtros['medidor'] ?? null, fn ($q, $id) => $q->where('medidor_id', $id))
            ->when($filtros['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->with(['medidor.variable', 'registradoPor:id,name', 'revisadaPor:id,name'])
            ->orderByDesc('medido_at')->orderByDesc('id')->paginate(20)->withQueryString();

        return view('medicion.activo', [
            'activo' => $activo->load('infraestructura:id,codigo,nombre'),
            'medidores' => $medidores,
            'ultimas' => $ultimas,
            'lecturas' => $lecturas,
            'filtros' => $filtros,
            'alertas' => AlertaCondicion::query()->where('activo_id', $activo->id)->where('estado', EstadoAlertaCondicion::Abierta->value)
                ->with('variable')->orderByDesc('id')->get(),
            'variables' => VariableMedicion::query()->where('activo', true)->orderBy('nombre')->get(),
            'puedeCrear' => $request->user()->can('crearEn', [Medidor::class, $activo]),
        ]);
    }

    public function storeMedidor(GuardarMedidorSolicitud $request, Activo $activo, GuardarMedidor $guardar): RedirectResponse
    {
        $medidor = $guardar->crear($request->user(), $activo, $request->validated());

        return redirect()->route('medicion.show', $activo)->with('status', "Medidor «{$medidor->nombre}» registrado. Registra su primera lectura: no se presume ningún valor inicial.");
    }

    public function editMedidor(Medidor $medidor): View
    {
        Gate::authorize('view', $medidor);
        $medidor->load(['variable', 'activoMedido:id,codigo,nombre,infraestructura_id', 'reemplaza:id,nombre', 'reemplazadoPor:id,nombre,reemplaza_medidor_id']);

        return view('medicion.medidor', ['medidor' => $medidor, 'ultima' => $medidor->ultimaValida()]);
    }

    public function updateMedidor(GuardarMedidorSolicitud $request, Medidor $medidor, GuardarMedidor $guardar): RedirectResponse
    {
        $guardar->actualizar($request->user(), $medidor, $request->validated());

        return redirect()->route('medidores.edit', $medidor)->with('status', 'Medidor actualizado. Las lecturas y alertas anteriores conservan la regla con la que se evaluaron.');
    }

    public function retirarMedidor(Request $request, Medidor $medidor, GuardarMedidor $guardar): RedirectResponse
    {
        $guardar->retirar($request->user(), $medidor);

        return redirect()->route('medicion.show', $medidor->activo_id)->with('status', 'Medidor retirado. Sus lecturas e historial se conservan.');
    }

    public function sustituir(SustituirMedidorSolicitud $request, Medidor $medidor, SustituirMedidor $sustituir): RedirectResponse
    {
        $datos = $request->validated();
        $nuevo = $sustituir->ejecutar($request->user(), $medidor, $datos + ['nombre' => $datos['nombre_nuevo'] ?? null]);

        return redirect()->route('medidores.edit', $nuevo)->with('status', 'Sustitución registrada: el uso acumulado continúa en el medidor nuevo y los planes vigentes se trasladaron a él.');
    }

    public function createLectura(Request $request, Medidor $medidor): View
    {
        Gate::authorize('registrarLectura', $medidor);
        $medidor->load(['variable', 'activoMedido:id,codigo,nombre']);

        return view('medicion.lectura-formulario', ['medidor' => $medidor, 'ultima' => $medidor->ultimaValida(), 'token' => (string) Str::uuid()]);
    }

    public function storeLectura(RegistrarLecturaSolicitud $request, Medidor $medidor, RegistrarLectura $registrar): RedirectResponse
    {
        $lectura = $registrar->ejecutar($request->user(), $medidor, $request->validated());

        return redirect()->route('lecturas.show', $lectura)->with('status', $lectura->estado === EstadoLectura::Valida
            ? 'Lectura registrada y válida.'
            : 'Lectura registrada y pendiente de revisión independiente: no produce efectos hasta que otro Supervisor del activo la valide.');
    }
}

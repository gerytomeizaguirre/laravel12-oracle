<?php

namespace App\Http\Controllers\Campo;

use App\Actions\Campo\GestionRegistrosTiempo;
use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Ausencia;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\RegistroTiempo;
use App\Models\TareaTrabajo;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Equipos de campo, etapa 1: «Mi jornada» (pantalla pensada para el celular) con el trabajo propio de hoy y lo
 * atrasado, el cronómetro de tiempo trabajado y el escaneo de QR; y la consulta de tiempos registrados.
 */
class MiJornadaController extends Controller
{
    public function index(Request $request): View
    {
        $actor = $request->user();
        abort_unless($actor->puedeAcceder(), 403);
        $ejecuta = in_array($actor->rolDefinido(), [Rol::Operador, Rol::Supervisor], true);
        $hoy = now(Operacion::ZONA)->toDateString();
        $inicioDia = now(Operacion::ZONA)->startOfDay()->utc();
        $tramosHoy = RegistroTiempo::query()->vigentes()->where('user_id', $actor->id)->where('inicio', '>=', $inicioDia)->get();
        $minutos = fn (string $campo, int $id) => $tramosHoy->where($campo, $id)->sum(fn (RegistroTiempo $r) => $r->minutos());

        return view('campo.mi-jornada', [
            'hoy' => $hoy,
            'ejecuta' => $ejecuta,
            'tareas' => $ejecuta ? TareaTrabajo::query()->where('responsable_id', $actor->id)->where('estado', '!=', EstadoTareaTrabajo::Completada->value)
                ->whereDate('fecha_prevista', '<=', $hoy)
                ->with(['mantenimiento:id,codigo,nombre,activo_id,estado', 'mantenimiento.activo:id,codigo,nombre,ubicacion', 'proyecto:id,codigo,operacion_id', 'proyecto.operacion:id,nombre'])
                ->orderBy('fecha_prevista')->orderBy('id')->get() : collect(),
            'mantenimientos' => $ejecuta ? Mantenimiento::query()->where('responsable_id', $actor->id)
                ->whereIn('estado', [EstadoMantenimiento::Programado->value, EstadoMantenimiento::EnEjecucion->value])
                ->whereDate('fecha_programada', '<=', $hoy)->with('activo:id,codigo,nombre,ubicacion')->orderBy('fecha_programada')->orderBy('id')->get() : collect(),
            'abierto' => RegistroTiempo::query()->where('abierto_user_id', $actor->id)->with(['tarea:id,descripcion', 'mantenimiento:id,codigo,nombre'])->first(),
            'minutosTarea' => fn (int $id) => $minutos('tarea_trabajo_id', $id),
            'minutosMantenimiento' => fn (int $id) => $minutos('mantenimiento_id', $id),
            'minutosHoy' => $tramosHoy->sum(fn (RegistroTiempo $r) => $r->minutos()),
            // Etapa 2: aviso si hoy figura una ausencia propia (no impide registrar tiempo: puede ser de medio día).
            'ausenciaHoy' => Ausencia::query()->vigentes()->where('user_id', $actor->id)->entre($hoy, $hoy)->first(),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function iniciar(Request $request, GestionRegistrosTiempo $tiempos): RedirectResponse
    {
        try {
            $tiempos->iniciar($request->user(), $request->only(['tarea_trabajo_id', 'mantenimiento_id', 'token_envio']));
        } catch (ValidationException $e) {
            throw $e->redirectTo(route('mi-jornada'));
        }

        return redirect()->route('mi-jornada')->with('status', 'Cronómetro iniciado.');
    }

    public function pausar(Request $request, RegistroTiempo $registro, GestionRegistrosTiempo $tiempos): RedirectResponse
    {
        Gate::authorize('pausar', $registro);
        $registro = $tiempos->pausar($request->user(), $registro, $request->input('nota'));

        return redirect()->route('mi-jornada')->with('status', 'Cronómetro en pausa: '.$registro->minutos().' min registrados en este tramo.');
    }

    /** Tiempos registrados: los propios y los del trabajo que se puede consultar. */
    public function registros(Request $request): View
    {
        $actor = $request->user();
        abort_unless($actor->puedeAcceder() && $actor->rolDefinido() !== null, 403);
        $filtros = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'usuario_id' => ['nullable', 'integer'], 'estado' => ['nullable', Rule::in(['vigentes', 'anulados'])],
        ]);
        $desde = $filtros['desde'] ?? now(Operacion::ZONA)->subDays(6)->toDateString();
        $hasta = $filtros['hasta'] ?? now(Operacion::ZONA)->toDateString();
        $base = fn () => RegistroTiempo::query()->visiblePara($actor)
            ->where('inicio', '>=', now(Operacion::ZONA)->setDateFrom($desde)->startOfDay()->utc())
            ->where('inicio', '<', now(Operacion::ZONA)->setDateFrom($hasta)->addDay()->startOfDay()->utc())
            ->when($filtros['usuario_id'] ?? null, fn (Builder $q, $u) => $q->where('user_id', (int) $u));
        $registros = $base()->when(($filtros['estado'] ?? 'vigentes') === 'anulados', fn (Builder $q) => $q->whereNotNull('anulado_at'), fn (Builder $q) => $q->vigentes())
            ->with(['usuario:id,name', 'tarea:id,descripcion', 'mantenimiento:id,codigo,nombre,activo_id', 'mantenimiento.activo:id,codigo,proceso_id', 'mantenimiento.activo.proceso:id,area_id',
                'proyecto:id,codigo,operacion_id', 'proyecto.operacion:id,area_id', 'anuladoPor:id,name'])
            ->latest('inicio')->paginate(30)->withQueryString();

        return view('campo.registros', [
            'registros' => $registros,
            'filtros' => $filtros + ['desde' => $desde, 'hasta' => $hasta],
            'personas' => User::query()->whereIn('id', $base()->select('user_id'))->orderBy('name')->get(['id', 'name']),
            'minutosTotales' => $base()->vigentes()->get()->sum(fn (RegistroTiempo $r) => $r->minutos()),
        ]);
    }

    public function anular(Request $request, RegistroTiempo $registro, GestionRegistrosTiempo $tiempos): RedirectResponse
    {
        Gate::authorize('anular', $registro);
        try {
            $tiempos->anular($request->user(), $registro, $request->input('motivo_anulacion'));
        } catch (ValidationException $e) {
            throw $e->errorBag('anular-'.$registro->id);
        }

        return back()->with('status', 'Tiempo anulado; queda en el historial con su motivo.');
    }
}

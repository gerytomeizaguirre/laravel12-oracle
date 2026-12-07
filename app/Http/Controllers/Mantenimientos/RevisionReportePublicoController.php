<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Actions\Mantenimientos\GestionReportesPublicos;
use App\Enums\EstadoReportePublico;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Activo;
use App\Models\ReportePublico;
use App\Models\Ticket;
use App\Models\User;
use App\Support\ArchivosPrivados;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Revisión de reportes públicos por QR (sección de «Tickets») y gestión del QR público del activo. */
class RevisionReportePublicoController extends Controller
{
    public function __construct(private GestionReportesPublicos $gestion) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ReportePublico::class);
        $estado = $request->validate(['estado' => ['nullable', Rule::enum(EstadoReportePublico::class)]])['estado'] ?? null;

        return view('reportes-qr.index', [
            'reportes' => ReportePublico::query()->visiblePara($request->user())->when($estado, fn ($q, $e) => $q->where('estado', $e))
                ->with(['activo:id,codigo,nombre', 'mantenimiento:id,codigo,estado'])->orderByRaw("case estado when 'recibido' then 0 when 'aceptado' then 1 else 2 end")
                ->orderByDesc('id')->paginate(20)->withQueryString(),
            'estado' => $estado,
            'verTickets' => $request->user()->can('viewAny', Ticket::class),
        ]);
    }

    public function show(Request $request, ReportePublico $reporte): View
    {
        Gate::authorize('view', $reporte);
        $reporte->load(['activo.infraestructura:id,codigo,nombre', 'mantenimiento.responsable:id,name', 'revisadoPor:id,name']);
        $infraestructuraId = (int) $reporte->activo->infraestructura_id;
        $alcance = app(AlcanceInfraestructura::class);

        return view('reportes-qr.show', [
            'reporte' => $reporte,
            'otros' => ReportePublico::query()->where('activo_id', $reporte->activo_id)->whereKeyNot($reporte->id)->orderByDesc('id')->limit(20)->get(['id', 'codigo', 'estado', 'created_at']),
            'operadores' => User::query()->where('activo', true)->whereIn('rol', [Rol::Operador->value, Rol::Supervisor->value])
                ->orderBy('name')->get(['id', 'name', 'rol', 'activo', 'infraestructura_base_id', 'supervisor_financiero'])->filter(fn (User $u) => $u->rolDefinido() === Rol::Operador
                    ? in_array($infraestructuraId, $alcance->deTrabajo($u), true)
                    : $alcance->gestiona($u, $infraestructuraId))->values(),
        ]);
    }

    public function foto(ReportePublico $reporte): StreamedResponse
    {
        Gate::authorize('view', $reporte);
        abort_if($reporte->foto_ruta === null, 404);

        return ArchivosPrivados::descargar($reporte->foto_ruta, $reporte->codigo.'.'.pathinfo($reporte->foto_ruta, PATHINFO_EXTENSION), $reporte->foto_mime ?? 'image/jpeg');
    }

    public function decidir(Request $request, ReportePublico $reporte): RedirectResponse
    {
        $v = $request->validateWithBag('decision', [
            'decision' => ['required', Rule::in(['aceptado', 'rechazado', 'duplicado'])],
            'motivo' => ['nullable', 'string', 'max:500'], 'duplicado_de_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $this->gestion->decidir($request->user(), $reporte, $v['decision'], $v['motivo'] ?? null, isset($v['duplicado_de_id']) ? (int) $v['duplicado_de_id'] : null);

        return back()->with('status', 'Decisión registrada.');
    }

    public function correctivo(Request $request, ReportePublico $reporte): RedirectResponse
    {
        $v = $request->validateWithBag('correctivo', [
            'responsable_id' => ['required', 'integer', 'min:1'], 'fecha_programada' => ['required', 'date_format:Y-m-d'],
        ]);
        $mantenimiento = $this->gestion->crearCorrectivo($request->user(), $reporte, $v);

        return redirect()->route('mantenimientos.show', $mantenimiento)->with('status', 'Mantenimiento correctivo '.$mantenimiento->codigo.' creado desde el reporte '.$reporte->codigo.'.');
    }

    public function verificar(Request $request, ReportePublico $reporte): RedirectResponse
    {
        $v = $request->validateWithBag('verificacion', ['comentario' => ['nullable', 'string', 'max:500']]);
        $this->gestion->verificar($request->user(), $reporte, $v['comentario'] ?? null);

        return back()->with('status', 'Reparación verificada.');
    }

    public function generarToken(Request $request, Activo $activo): RedirectResponse
    {
        Gate::authorize('update', $activo);
        GestionReportesPublicos::generarToken($activo);

        return back()->with('status', 'QR público generado. El enlace anterior, si existía, dejó de funcionar.');
    }

    public function revocarToken(Request $request, Activo $activo): RedirectResponse
    {
        Gate::authorize('update', $activo);
        GestionReportesPublicos::revocarToken($activo);

        return back()->with('status', 'QR público revocado.');
    }
}

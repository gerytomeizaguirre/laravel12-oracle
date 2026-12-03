<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\GestionContratos;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoContrato;
use App\Http\Controllers\Controller;
use App\Models\Contrato;
use App\Models\DocumentoContrato;
use App\Models\Operacion;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Queries\Presupuestos\PagosRealizados;
use App\Support\Presupuestos\Dinero;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class ContratoController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Contrato::class);
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:120'], 'proyecto_id' => ['nullable', 'integer', 'min:1'],
            'proveedor_id' => ['nullable', 'integer', 'min:1'], 'estado' => ['nullable', Rule::enum(EstadoContrato::class)],
            'desde' => ['nullable', 'date'], 'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
        ]);
        $consulta = Contrato::query()->whereHas('proyecto', fn ($q) => $q->visiblePara($request->user()))
            ->with(['proyecto.operacion:id,codigo,nombre,area_id,proceso_id,estado,supervisor_id', 'proveedores:id,codigo,razon_social']);
        if ($f['q'] ?? null) {
            $q = '%'.addcslashes($f['q'], '%_\\').'%';
            $consulta->where(fn ($b) => $b->where('codigo', 'like', $q)->orWhere('referencia', 'like', $q)->orWhere('objeto', 'like', $q));
        }
        if ($f['proyecto_id'] ?? null) {
            $consulta->where('proyecto_id', $f['proyecto_id']);
        }
        if ($f['proveedor_id'] ?? null) {
            $consulta->whereHas('proveedores', fn ($q) => $q->whereKey($f['proveedor_id']));
        }
        if ($f['estado'] ?? null) {
            $consulta->where('estado', $f['estado']);
        }
        if ($f['desde'] ?? null) {
            $consulta->whereDate('fecha_vencimiento', '>=', $f['desde']);
        }
        if ($f['hasta'] ?? null) {
            $consulta->whereDate('fecha_inicio', '<=', $f['hasta']);
        }

        // B-23: el filtro de partes solo ofrece proveedores con contratos visibles; el valor exige verValores.
        return view('contratos.index', ['contratos' => $consulta->orderByDesc('id')->paginate(15)->withQueryString(), 'filtros' => $f,
            'proyectosContratables' => $this->proyectosContratables($request),
            'verValores' => $request->user()->can('verValores', Contrato::class),
            'proveedores' => Proveedor::query()->whereHas('contratos.proyecto', fn ($p) => $p->visiblePara($request->user()))
                ->orderBy('razon_social')->get(['id', 'razon_social'])]);
    }

    /**
     * Fase 1 (F): proyectos en los que el actor puede registrar contratos, con la misma Policy que la ruta de alta.
     * El Administrador no tiene facultad contractual, por lo que la lista queda vacía y el botón no aparece.
     */
    private function proyectosContratables(Request $request)
    {
        $actor = $request->user();

        return Proyecto::query()->visiblePara($actor)->where('modalidad', '!=', 'interna')
            ->whereHas('operacion', fn ($o) => $o->whereNotIn('estado', ['finalizada', 'cancelada']))
            ->with('operacion')->orderByDesc('id')->limit(200)->get()
            ->filter(fn (Proyecto $p) => $actor->can('create', [Contrato::class, $p]))->values();
    }

    public function nuevo(Request $request): RedirectResponse
    {
        $id = $request->validate(['proyecto_id' => ['required', 'integer', 'min:1']], ['proyecto_id.required' => 'Elige el proyecto del contrato.'])['proyecto_id'];
        $proyecto = Proyecto::query()->visiblePara($request->user())->find($id);
        abort_if($proyecto === null, 404);
        Gate::authorize('create', [Contrato::class, $proyecto]);

        return redirect()->route('contratos.create', $proyecto);
    }

    public function create(Proyecto $proyecto): View
    {
        Gate::authorize('create', [Contrato::class, $proyecto]);

        return view('contratos.formulario', ['contrato' => null, 'proyecto' => $proyecto,
            'proveedores' => Proveedor::query()->where('activo', true)->orderBy('razon_social')->get(), 'tokenEnvio' => (string) Str::uuid()]);
    }

    public function store(Request $request, Proyecto $proyecto, GestionContratos $gestion): RedirectResponse
    {
        Gate::authorize('create', [Contrato::class, $proyecto]);
        $datos = $request->validate($this->reglas() + ['token_envio' => ['required', 'uuid']]);
        $contrato = $gestion->crear($request->user(), $proyecto, $datos);

        return redirect()->route('contratos.show', $contrato)->with('status', 'Contrato registrado en borrador.');
    }

    public function show(Contrato $contrato): View
    {
        Gate::authorize('view', $contrato);
        // B-23: valor, alcance, documentos, garantías, motivos de versión y obligaciones solo con verDetalle; sin él, ni
        // siquiera se cargan los nombres de los documentos.
        $verDetalle = request()->user()->can('verDetalle', $contrato);
        $contrato->load(['proyecto.operacion', 'proveedores', 'versiones' => fn ($q) => $q->orderByDesc('version')]);
        $contrato->load($verDetalle
            ? ['documentos', 'garantias' => fn ($q) => $q->withCount('documentos')->orderByDesc('id')]
            : ['documentos' => fn ($q) => $q->whereRaw('1 = 0'), 'garantias' => fn ($q) => $q->whereRaw('1 = 0')]);
        $garantiasRegistradas = $verDetalle ? $contrato->garantias->count() : $contrato->garantias()->count();
        // M10.2: compromisos económicos del contrato, solo para quien ve el detalle económico de la orden (no la lectura D9).
        $operacion = $contrato->proyecto->operacion;
        $verCompromisos = $operacion !== null && request()->user()->can('verDetalleEconomico', $operacion);
        $compromisos = $verCompromisos ? $contrato->compromisos()->orderByDesc('id')->get(['id', 'codigo', 'concepto', 'importe_original', 'importe_vigente', 'estado']) : collect();
        $tienePresupuesto = $verCompromisos && $operacion->presupuesto()->exists();
        // M10.4 (RF-068): valor, comprometido neto, gastado, pagado y pendiente; cada pago cuenta una vez (por su gasto).
        $economia = $verCompromisos ? app(PagosRealizados::class)->resumenContrato($contrato->id) + [
            // B-07 (D-05 §3.6.1): el comprometido neto incluye los cumplidos; pasar a cumplido no libera lo ejecutado.
            'comprometido' => Dinero::sumar($compromisos->whereIn('estado', [EstadoCompromiso::Activo, EstadoCompromiso::Cumplido])->pluck('importe_vigente')),
        ] : null;

        return view('contratos.show', compact('contrato', 'verCompromisos', 'compromisos', 'tienePresupuesto', 'economia',
            'verDetalle', 'garantiasRegistradas'));
    }

    public function edit(Contrato $contrato): View
    {
        Gate::authorize('update', $contrato);
        $contrato->load('proveedores');

        return view('contratos.formulario', ['contrato' => $contrato, 'proyecto' => $contrato->proyecto,
            'proveedores' => Proveedor::query()->where('activo', true)->orderBy('razon_social')->get()]);
    }

    public function update(Request $request, Contrato $contrato, GestionContratos $gestion): RedirectResponse
    {
        Gate::authorize('update', $contrato);
        $datos = $request->validate($this->reglas() + ['version' => ['required', 'integer', 'min:1'], 'motivo' => ['required', 'string', 'min:5', 'max:1000']]);
        $gestion->actualizar($request->user(), $contrato, $datos);

        return redirect()->route('contratos.show', $contrato)->with('status', 'Contrato actualizado; la formalización anterior requiere nueva acreditación.');
    }

    public function estado(Request $request, Contrato $contrato, GestionContratos $gestion): RedirectResponse
    {
        Gate::authorize('decidir', $contrato);
        $datos = $request->validate([
            'version' => ['required', 'integer', 'min:1'], 'estado' => ['required', Rule::enum(EstadoContrato::class)],
            'motivo' => ['required', 'string', 'min:5', 'max:1000'], 'fecha_formalizacion' => ['required_if:estado,formalizado', 'nullable', 'date', 'before_or_equal:'.Operacion::hoy()],
            'documento_id' => ['required_if:estado,formalizado', 'nullable', 'integer', 'min:1'],
            'firmas_verificadas' => ['required_if:estado,formalizado', 'accepted_if:estado,formalizado'],
            'observaciones_firma' => ['required_if:estado,formalizado', 'nullable', 'string', 'min:10', 'max:2000'],
        ]);
        $gestion->cambiarEstado($request->user(), $contrato, (int) $datos['version'], EstadoContrato::from($datos['estado']),
            $datos['motivo'], $datos['fecha_formalizacion'] ?? null, $datos['documento_id'] ?? null,
            $datos['observaciones_firma'] ?? null, (bool) ($datos['firmas_verificadas'] ?? false));

        return redirect()->route('contratos.show', $contrato)->with('status', 'Estado contractual registrado.');
    }

    public function documento(Request $request, Contrato $contrato): RedirectResponse
    {
        Gate::authorize('documentar', $contrato);
        $datos = $request->validate([
            'version' => ['required', 'integer', 'min:1'], 'token_envio' => ['required', 'uuid'],
            'tipo' => ['required', Rule::in(['contrato', 'anexo', 'acta', 'modificacion', 'comercial'])],
            'archivo' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        $previo = DocumentoContrato::query()->where('token_envio', $datos['token_envio'])->first();
        if ($previo !== null) {
            abort_unless($previo->contrato_id === $contrato->id && $previo->registrado_por_id === $request->user()->id, 403);

            return redirect()->route('contratos.show', $contrato)->with('status', 'Este documento ya se había incorporado.');
        }
        $archivo = $datos['archivo'];
        $extension = strtolower($archivo->getClientOriginalExtension());
        if (! in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
            throw ValidationException::withMessages(['archivo' => 'La extensión del archivo no está permitida.']);
        }
        $ruta = 'contratos/'.$contrato->id.'/'.Str::uuid().'.'.$extension;
        try {
            DB::transaction(function () use ($request, $contrato, $datos, $archivo, $ruta) {
                $actual = Contrato::query()->whereKey($contrato->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($request->user())->authorize('documentar', $actual);
                if ($actual->version !== (int) $datos['version']) {
                    throw ValidationException::withMessages(['version' => 'El contrato cambió. Recarga la ficha.']);
                }
                if (! Storage::disk(DocumentoContrato::DISCO)->putFileAs(dirname($ruta), $archivo, basename($ruta))) {
                    throw ValidationException::withMessages(['archivo' => 'No se pudo guardar el archivo.']);
                }
                $documento = $actual->documentos()->forceCreate([
                    'token_envio' => $datos['token_envio'], 'version_contrato' => $actual->version,
                    'tipo' => $datos['tipo'], 'nombre_original' => $archivo->getClientOriginalName(), 'ruta' => $ruta,
                    'mime' => $archivo->getMimeType(), 'tamano' => $archivo->getSize(),
                    'registrado_por_id' => $request->user()->id, 'created_at' => now(),
                ]);
                app(RegistrarAuditoria::class)->registrarContrato('contrato.documentado', $actual, $request->user(),
                    ['documento'], ['documento_id' => $documento->id]);
            });
        } catch (Throwable $e) {
            Storage::disk(DocumentoContrato::DISCO)->delete($ruta);
            throw $e;
        }

        return redirect()->route('contratos.show', $contrato)->with('status', 'Documento privado incorporado.');
    }

    public function descargar(Contrato $contrato, DocumentoContrato $documento)
    {
        // B-23: primero la autorización (detalle contractual), para que un actor sin facultad no distinga documentos.
        Gate::authorize('descargar', $contrato);
        abort_unless($documento->contrato_id === $contrato->id, 404);
        abort_unless(Storage::disk(DocumentoContrato::DISCO)->exists($documento->ruta), 404);

        return Storage::disk(DocumentoContrato::DISCO)->download($documento->ruta, $documento->nombre_original);
    }

    private function reglas(): array
    {
        return [
            'referencia' => ['required', 'string', 'max:100'], 'objeto' => ['required', 'string', 'max:200'],
            'alcance' => ['required', 'string', 'max:10000'], 'valor' => ['required', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'moneda' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'fecha_inicio' => ['required', 'date'], 'fecha_vencimiento' => ['required', 'date', 'after_or_equal:fecha_inicio'],
            'proveedor_ids' => ['required', 'array', 'min:1'], 'proveedor_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'requiere_garantia' => ['required', 'boolean'],
        ];
    }
}

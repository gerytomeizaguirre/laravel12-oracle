<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\GestionDocumentosProveedor;
use App\Actions\Proyectos\GestionProveedores;
use App\Enums\TipoProveedor;
use App\Http\Controllers\Controller;
use App\Models\DocumentoProveedor;
use App\Models\Proveedor;
use App\Support\ArchivosPrivados;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProveedorController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Proveedor::class);
        $f = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'activo' => ['nullable', Rule::in(['0', '1'])],
            'clase' => ['nullable', Rule::in(array_keys(Proveedor::CLASES))]]);
        $f['clase'] ??= Proveedor::PROVEEDOR;
        $consulta = Proveedor::query()->where('clase', $f['clase']);
        if ($f['q'] ?? null) {
            $q = '%'.addcslashes($f['q'], '%_\\').'%';
            $consulta->where(fn ($b) => $b->where('codigo', 'like', $q)->orWhere('razon_social', 'like', $q));
        }
        if (isset($f['activo'])) {
            $consulta->where('activo', (bool) $f['activo']);
        }

        return view('proveedores.index', ['proveedores' => $consulta->orderBy('razon_social')->paginate(15)->withQueryString(), 'filtros' => $f]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Proveedor::class);
        $clase = $request->query('clase') === Proveedor::CONTRATISTA ? Proveedor::CONTRATISTA : Proveedor::PROVEEDOR;

        return view('proveedores.formulario', ['proveedor' => null, 'tokenEnvio' => (string) Str::uuid(), 'clase' => $clase]);
    }

    public function store(Request $request, GestionProveedores $gestion): RedirectResponse
    {
        Gate::authorize('create', Proveedor::class);
        $datos = $request->validate($this->reglas() + ['token_envio' => ['required', 'uuid'], 'clase' => ['required', Rule::in(array_keys(Proveedor::CLASES))]], $this->mensajes());
        $proveedor = $gestion->crear($request->user(), $datos);

        return redirect()->route('proveedores.show', $proveedor)->with('status', ($proveedor->esContratista() ? 'Contratista' : 'Proveedor').' registrado.');
    }

    public function show(Proveedor $proveedor): View
    {
        Gate::authorize('view', $proveedor);
        $proveedor->load(['versiones' => fn ($q) => $q->orderByDesc('version'), 'documentos' => fn ($q) => $q->orderByDesc('id')]);

        return view('proveedores.show', compact('proveedor'));
    }

    public function edit(Proveedor $proveedor): View
    {
        Gate::authorize('update', $proveedor);

        return view('proveedores.formulario', ['proveedor' => $proveedor, 'clase' => $proveedor->clase]);
    }

    public function update(Request $request, Proveedor $proveedor, GestionProveedores $gestion): RedirectResponse
    {
        Gate::authorize('update', $proveedor);
        $datos = $request->validate($this->reglas() + ['version' => ['required', 'integer', 'min:1'], 'motivo' => ['required', 'string', 'min:5', 'max:1000']], $this->mensajes());
        $gestion->actualizar($request->user(), $proveedor, $datos);

        return redirect()->route('proveedores.show', $proveedor)->with('status', 'Proveedor actualizado.');
    }

    public function desactivar(Request $request, Proveedor $proveedor, GestionProveedores $gestion): RedirectResponse
    {
        Gate::authorize('update', $proveedor);
        $datos = $request->validate(['version' => ['required', 'integer', 'min:1'], 'motivo' => ['required', 'string', 'min:5', 'max:1000']]);
        $gestion->desactivar($request->user(), $proveedor, (int) $datos['version'], $datos['motivo']);

        return redirect()->route('proveedores.show', $proveedor)->with('status', 'Proveedor desactivado; su historial se conserva.');
    }

    public function documento(Request $request, Proveedor $proveedor, GestionDocumentosProveedor $gestion): RedirectResponse
    {
        Gate::authorize('update', $proveedor);
        $datos = $request->validate([
            'token_envio' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1'],
            'tipo' => ['required', 'string', 'min:3', 'max:100'],
            'archivo' => ['required', ...ArchivosPrivados::reglas()],
        ]);
        $gestion->registrar($request->user(), $proveedor, $datos, $request->file('archivo'));

        return redirect()->route('proveedores.show', $proveedor)->with('status', 'Evidencia privada incorporada.');
    }

    public function descargar(Proveedor $proveedor, DocumentoProveedor $documento): StreamedResponse
    {
        Gate::authorize('descargarDocumento', $proveedor);
        abort_unless((int) $documento->proveedor_id === (int) $proveedor->id, 404);

        return ArchivosPrivados::descargar($documento->ruta, $documento->nombre_original, $documento->mime);
    }

    private function mensajes(): array
    {
        return [
            'tipo.required' => 'Indica si el proveedor es una persona individual o una empresa.',
            'tipo.enum' => 'El tipo de proveedor debe ser persona individual o empresa.',
        ];
    }

    private function reglas(): array
    {
        return [
            'razon_social' => ['required', 'string', 'min:3', 'max:180'],
            'nombre_comercial' => ['nullable', 'string', 'max:180'],
            'identificador_registral' => ['nullable', 'string', 'max:80', Rule::unique('proveedores')->ignore(request()->route('proveedor'))],
            'contacto_comercial' => ['required', 'string', 'max:150'],
            'correo' => ['required', 'email', 'max:180'], 'telefono' => ['required', 'string', 'max:40'],
            'direccion' => ['nullable', 'string', 'max:500'],
            // B-31 (D-06 §2.3): tipo explícito y cerrado; nunca se deduce de la razón social.
            'tipo' => ['required', 'string', Rule::enum(TipoProveedor::class)],
            'area_id' => ['prohibited'], 'proceso_id' => ['prohibited'],
        ];
    }
}

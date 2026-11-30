<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\GestionProveedores;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Contrato;
use App\Models\Proveedor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ProveedorController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Proveedor::class);
        $f = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'activo' => ['nullable', Rule::in(['0', '1'])]]);
        $consulta = Proveedor::query()->when($request->user()->rolDefinido() === Rol::Auditor,
            fn ($q) => $q->whereHas('contratos.proyecto', fn ($p) => $p->visiblePara($request->user())));
        if ($f['q'] ?? null) {
            $q = '%'.addcslashes($f['q'], '%_\\').'%';
            $consulta->where(fn ($b) => $b->where('codigo', 'like', $q)->orWhere('razon_social', 'like', $q));
        }
        if (isset($f['activo'])) {
            $consulta->where('activo', (bool) $f['activo']);
        }

        return view('proveedores.index', ['proveedores' => $consulta->orderBy('razon_social')->paginate(15)->withQueryString(), 'filtros' => $f]);
    }

    public function create(): View
    {
        Gate::authorize('create', Proveedor::class);

        return view('proveedores.formulario', ['proveedor' => null, 'tokenEnvio' => (string) Str::uuid()]);
    }

    public function store(Request $request, GestionProveedores $gestion): RedirectResponse
    {
        Gate::authorize('create', Proveedor::class);
        $datos = $request->validate($this->reglas() + ['token_envio' => ['required', 'uuid']]);
        $proveedor = $gestion->crear($request->user(), $datos);

        return redirect()->route('proveedores.show', $proveedor)->with('status', 'Proveedor registrado.');
    }

    public function show(Proveedor $proveedor): View
    {
        Gate::authorize('view', $proveedor);
        $proveedor->load(['versiones' => fn ($q) => $q->orderByDesc('version')]);
        $contratos = request()->user()->can('viewAny', Contrato::class)
            ? $proveedor->contratos()->whereHas('proyecto', fn ($q) => $q->visiblePara(request()->user()))
                ->with('proyecto.operacion')->get()
            : collect();

        return view('proveedores.show', compact('proveedor', 'contratos'));
    }

    public function edit(Proveedor $proveedor): View
    {
        Gate::authorize('update', $proveedor);

        return view('proveedores.formulario', ['proveedor' => $proveedor]);
    }

    public function update(Request $request, Proveedor $proveedor, GestionProveedores $gestion): RedirectResponse
    {
        Gate::authorize('update', $proveedor);
        $datos = $request->validate($this->reglas() + ['version' => ['required', 'integer', 'min:1'], 'motivo' => ['required', 'string', 'min:5', 'max:1000']]);
        $gestion->actualizar($request->user(), $proveedor, $datos);

        return redirect()->route('proveedores.show', $proveedor)->with('status', 'Proveedor actualizado.');
    }

    public function desactivar(Request $request, Proveedor $proveedor, GestionProveedores $gestion): RedirectResponse
    {
        Gate::authorize('update', $proveedor);
        $datos = $request->validate(['version' => ['required', 'integer', 'min:1'], 'motivo' => ['required', 'string', 'min:5', 'max:1000']]);
        $gestion->desactivar($request->user(), $proveedor, (int) $datos['version'], $datos['motivo']);

        return redirect()->route('proveedores.show', $proveedor)->with('status', 'Proveedor desactivado; sus contratos permanecen.');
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
        ];
    }
}

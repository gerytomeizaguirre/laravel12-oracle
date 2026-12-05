<?php

namespace App\Http\Controllers\Campo;

use App\Actions\Campo\GestionEspecialidades;
use App\Http\Controllers\Controller;
use App\Models\Especialidad;
use App\Models\User;
use App\Queries\Campo\PersonalCampo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Personal de campo y especialidades técnicas: catálogo (Administrador) y asignación por persona (sus Supervisores). */
class PersonalCampoController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Especialidad::class);
        $actor = $request->user();
        $personas = PersonalCampo::visiblePara($actor)->with(['especialidades:id,codigo,nombre,activo', 'area:id,nombre'])->orderBy('users.name')
            ->paginate(30, ['users.id', 'users.name', 'users.rol', 'users.area_id'])->withQueryString();

        return view('campo.personal', [
            'personas' => $personas,
            'editables' => $personas->getCollection()->filter(fn (User $p) => $actor->can('asignarA', [Especialidad::class, $p]))->pluck('id')->all(),
            'especialidades' => Especialidad::query()->withCount('usuarios')->orderBy('nombre')->get(),
        ]);
    }

    public function store(Request $request, GestionEspecialidades $especialidades): RedirectResponse
    {
        try {
            $especialidad = $especialidades->crear($request->user(), $request->only(['codigo', 'nombre']));
        } catch (ValidationException $e) {
            throw $e->errorBag('especialidad');
        }

        return back()->with('status', "Especialidad {$especialidad->nombre} agregada al catálogo.");
    }

    public function estado(Request $request, Especialidad $especialidad, GestionEspecialidades $especialidades): RedirectResponse
    {
        $especialidades->cambiarEstado($request->user(), $especialidad, $request->boolean('activo'));

        return back()->with('status', 'Catálogo de especialidades actualizado.');
    }

    public function asignar(Request $request, User $persona, GestionEspecialidades $especialidades): RedirectResponse
    {
        Gate::authorize('asignarA', [Especialidad::class, $persona]);
        try {
            $especialidades->asignar($request->user(), $persona, (array) $request->input('especialidades', []));
        } catch (ValidationException $e) {
            throw $e->errorBag('persona-'.$persona->id);
        }

        return back()->with('status', "Especialidades de {$persona->name} actualizadas.");
    }
}

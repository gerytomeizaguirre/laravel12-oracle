<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Http\Controllers\Controller;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Support\Mantenimientos\PrediccionFallas;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Mantenimiento predictivo: estimación basada solo en el historial de correctivos del activo. */
class PrediccionController extends Controller
{
    public function __invoke(Activo $activo, PrediccionFallas $prediccion): View
    {
        Gate::authorize('view', $activo);
        Gate::authorize('viewAny', Mantenimiento::class);

        return view('prediccion.activo', ['activo' => $activo, 'resultado' => $prediccion->predecir($activo)]);
    }
}

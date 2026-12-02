<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\PrepararActuacionContractual;
use App\Http\Controllers\Controller;
use App\Models\ActuacionContractual;
use App\Models\Contrato;
use App\Queries\Proyectos\ObligacionesContractuales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ObligacionContractualController extends Controller
{
    public function show(Contrato $contrato, ObligacionesContractuales $consulta): View
    {
        // B-23: obligaciones, importes declarados y documentos privados exigen el detalle contractual del alcance.
        Gate::authorize('verObligaciones', $contrato);
        $orden = $contrato->proyecto->operacion;
        $resultado = collect($consulta->evaluar($orden)['contratos'])->firstWhere('contrato_id', $contrato->id);
        $actuaciones = ActuacionContractual::query()->where('contrato_id', $contrato->id)->where('operacion_id', $orden->id)
            ->with('documento:id,contrato_id,nombre_original')->orderByDesc('id')->paginate(10);
        $documentos = Gate::allows('documentar', $contrato)
            ? $contrato->documentos()->where('version_contrato', $contrato->version)
                ->whereIn('tipo', ['acta', 'anexo', 'modificacion'])->orderBy('id')->get()
            : collect();

        return view('contratos.obligaciones', compact('contrato', 'resultado', 'actuaciones', 'documentos'));
    }

    public function store(Request $request, Contrato $contrato, PrepararActuacionContractual $preparar): RedirectResponse
    {
        Gate::authorize('documentar', $contrato);
        $datos = $request->validate([
            'token_envio' => ['required', 'uuid'], 'version_contrato' => ['required', 'integer', 'min:1'],
            'tipo' => ['required', Rule::in(['conformidad', 'fundamento_liberacion', 'sin_obligaciones'])],
            'documento_contrato_id' => ['required', 'integer', 'min:1'],
            'compromiso_presupuestario_id' => ['nullable', 'integer', 'min:1'],
            'importe_declarado' => ['nullable', 'string', 'max:20'],
            'naturaleza_acto' => ['nullable', 'string', 'max:120'],
            'motivo' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $preparar->ejecutar($request->user(), $contrato, $datos);

        return redirect()->route('contratos.obligaciones.show', $contrato)
            ->with('status', 'Evidencia preparada. La decisión institucional sigue pendiente.');
    }
}

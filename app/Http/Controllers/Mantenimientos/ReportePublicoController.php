<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Actions\Mantenimientos\GestionReportesPublicos;
use App\Http\Controllers\Controller;
use App\Models\Activo;
use App\Models\ReportePublico;
use App\Support\ArchivosPrivados;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Formulario público (sin sesión) al que lleva el QR del activo. Solo muestra código y nombre del activo; un token
 * inexistente o revocado responde 404 sin revelar nada. Límite de envíos por IP en la ruta y por activo/huella aquí.
 */
class ReportePublicoController extends Controller
{
    public function formulario(string $token): View
    {
        return view('reporte-publico.formulario', ['activo' => $this->activo($token), 'token' => $token]);
    }

    public function enviar(Request $request, string $token, GestionReportesPublicos $gestion): RedirectResponse
    {
        $activo = $this->activo($token);
        $v = $request->validate([
            'descripcion' => ['required', 'string', 'min:10', 'max:1000'],
            'contacto' => ['nullable', 'string', 'max:150'],
            'foto' => ['nullable', 'file', 'extensions:jpg,jpeg,png', 'mimes:jpg,jpeg,png', 'mimetypes:image/jpeg,image/png', 'max:'.ArchivosPrivados::TAMANO_MAXIMO_KB],
            'sitio_web' => ['prohibited'], // trampa para envíos automatizados
        ], ['foto.*' => 'La foto debe ser JPG o PNG de hasta 10 MB.', 'sitio_web.prohibited' => 'Envío no válido.']);
        $huella = hash('sha256', $request->ip().'|'.$activo->id);
        // Abuso: como máximo 3 reportes abiertos por origen y activo en 24 horas.
        $recientes = ReportePublico::query()->where('activo_id', $activo->id)->where('huella_origen', $huella)->where('created_at', '>=', now()->subDay())->count();
        if ($recientes >= 3) {
            return back()->withErrors(['descripcion' => 'Ya recibimos varios reportes desde este dispositivo para este equipo. El personal los está revisando.']);
        }
        $reporte = $gestion->recibir($activo, $v['descripcion'], $v['contacto'] ?? null, $request->file('foto'), $huella);

        return redirect()->route('reporte-publico.enviado', $token)->with('codigo_reporte', $reporte->codigo);
    }

    public function enviado(string $token): View
    {
        return view('reporte-publico.enviado', ['activo' => $this->activo($token), 'codigo' => session('codigo_reporte')]);
    }

    private function activo(string $token): Activo
    {
        return Activo::query()->where('token_publico', $token)->whereNull('token_publico_revocado_at')->where('activo', true)
            ->firstOr(['id', 'codigo', 'nombre'], fn () => abort(404));
    }
}

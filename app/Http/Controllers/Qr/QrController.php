<?php

namespace App\Http\Controllers\Qr;

use App\Actions\Qr\GestionCodigosQr;
use App\Http\Controllers\Controller;
use App\Http\Requests\Qr\BuscarCodigoSolicitud;
use App\Http\Requests\Qr\MotivoCodigoQrSolicitud;
use App\Models\Activo;
use App\Models\CodigoQr;
use App\Queries\Qr\ResolverCodigoQr;
use App\Support\Qr\CodificadorQr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Fase 5 (D-09, B-14): QR autenticado de activos. La ruta exige sesión (grupo autenticado): escanear sin
 * sesión lleva al inicio de sesión y, tras ingresar, de vuelta al QR. La ficha se abre solo si su Policy lo permite.
 */
class QrController extends Controller
{
    public const NO_DISPONIBLE = 'No se encontró una ficha disponible para tu cuenta con ese código.';

    public function resolver(Request $request, string $token, ResolverCodigoQr $resolver): RedirectResponse
    {
        $ficha = $resolver->porToken($request->user(), $token);
        // Inexistente, invalidado o sin permiso: la misma respuesta 404, sin datos de la ficha.
        abort_if($ficha === null, 404);

        return redirect()->route('activos.show', $ficha);
    }

    public function manual(): View
    {
        return view('qr.buscar', ['coincidencias' => null]);
    }

    public function buscar(BuscarCodigoSolicitud $request, ResolverCodigoQr $resolver): RedirectResponse|View
    {
        $fichas = $resolver->porEntrada($request->user(), $request->validated('codigo'));
        if ($fichas->isEmpty()) {
            return back()->withInput()->withErrors(['codigo' => self::NO_DISPONIBLE]);
        }
        if ($fichas->count() === 1) {
            $ficha = $fichas->first();

            return redirect()->route('activos.show', $ficha);
        }

        return view('qr.buscar', ['coincidencias' => $fichas]);
    }

    public function etiquetaActivo(Activo $activo): View
    {
        return $this->etiqueta($activo);
    }

    public function svgActivo(Activo $activo): Response
    {
        return $this->svg($activo);
    }

    public function generarActivo(MotivoCodigoQrSolicitud $request, Activo $activo, GestionCodigosQr $gestion): RedirectResponse
    {
        return $this->generar($request, $activo, $gestion);
    }

    public function invalidarActivo(MotivoCodigoQrSolicitud $request, Activo $activo, GestionCodigosQr $gestion): RedirectResponse
    {
        return $this->invalidar($request, $activo, $gestion);
    }

    private function etiqueta(Activo $ficha): View
    {
        Gate::authorize('gestionar', [CodigoQr::class, $ficha]);
        $columna = 'activo_id';
        $historial = CodigoQr::query()->where($columna, $ficha->id)->with(['generadoPor:id,name', 'invalidadoPor:id,name'])
            ->orderByDesc('id')->get();
        $vigente = $historial->first(fn (CodigoQr $c) => $c->vigente());

        return view('qr.etiqueta', [
            'ficha' => $ficha,
            'tipo' => 'activo',
            'vigente' => $vigente,
            'historial' => $historial,
            'svg' => $vigente ? CodificadorQr::codificar(route('qr.resolver', $vigente->tokenParaEtiqueta()))->svg(6, 'Código QR de '.$ficha->codigo) : null,
        ]);
    }

    private function svg(Activo $ficha): Response
    {
        Gate::authorize('gestionar', [CodigoQr::class, $ficha]);
        $vigente = CodigoQr::query()->where('clave_vigente', CodigoQr::clave($ficha))->first();
        abort_if($vigente === null, 404);
        $contenido = CodificadorQr::codificar(route('qr.resolver', $vigente->tokenParaEtiqueta()))->svg(10, 'Código QR de '.$ficha->codigo);
        $nombre = 'qr-'.preg_replace('/[^A-Za-z0-9_-]+/', '_', $ficha->codigo).'.svg';

        return response($contenido, 200, [
            'Content-Type' => 'image/svg+xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$nombre.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function generar(MotivoCodigoQrSolicitud $request, Activo $ficha, GestionCodigosQr $gestion): RedirectResponse
    {
        $tenia = CodigoQr::query()->where('clave_vigente', CodigoQr::clave($ficha))->exists();
        $gestion->generar($request->user(), $ficha, $request->validated('motivo'));

        return redirect()->route('qr.activo', $ficha)
            ->with('status', $tenia ? 'Código QR regenerado. El anterior ya no abre la ficha.' : 'Código QR generado.');
    }

    private function invalidar(MotivoCodigoQrSolicitud $request, Activo $ficha, GestionCodigosQr $gestion): RedirectResponse
    {
        $gestion->invalidar($request->user(), $ficha, $request->validated('motivo'));

        return redirect()->route('qr.activo', $ficha)
            ->with('status', 'Código QR invalidado. La etiqueta impresa ya no abre la ficha.');
    }
}

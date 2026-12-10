<?php

namespace App\Http\Controllers\Contabilidad;

use App\Actions\Campo\GestionHorasExtra;
use App\Enums\EjecucionMantenimiento;
use App\Enums\Rol;
use App\Enums\TipoMantenimiento;
use App\Http\Controllers\Controller;
use App\Models\Activo;
use App\Models\HoraExtra;
use App\Models\InfraestructuraCritica;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\TipoActivo;
use App\Models\User;
use App\Queries\Contabilidad\ComparacionEjecucion;
use App\Queries\Contabilidad\CostoEstructura;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Queries\Contabilidad\PanelCostos;
use App\Queries\Contabilidad\ResumenSueldos;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Contabilidad\HojaXlsx;
use App\Support\Contabilidad\Importe;
use App\Support\Contabilidad\Jornada;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Presupuestos\Dinero;
use App\Support\Reportes\DirectorioTemporal;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Plan v4: Contabilidad (antes «Presupuesto» en el menú). Resumen general o por infraestructura del costo de operación
 * (día, semana o mes; por infraestructura, tipo de activo, activo y empresa), Sueldos (horas × tarifa por persona) y
 * descargas XLSX con los mismos filtros. Administrador: todo; Supervisor: solo sus infraestructuras (AlcanceCostos).
 */
class ContabilidadController extends Controller
{
    public function __construct(private CostosOperacion $costos, private PanelCostos $panel) {}

    public function index(Request $request): View
    {
        [$filtros, $opciones] = $this->filtros($request);
        $actor = $request->user();
        $panel = $this->panel->construir($actor, $filtros, $request, 'mes');
        $lineas = $this->costos->lineas($actor, $filtros->con(['desde' => $panel['desde'], 'hasta' => $panel['hasta']]));
        $porInfraestructura = $this->nombrar(CostosOperacion::agrupar($lineas, 'infraestructura_id'), $opciones['infraestructuras']->keyBy('id'), fn ($i) => $i->codigo.' · '.$i->nombre);
        // Costos de estructura (solo Administrador): supervisión repartida por infraestructura y administración general.
        // No se suman a los costos de un proyecto: son de toda la organización o de la infraestructura.
        $estructura = $filtros->proyectoId !== null ? null : app(CostoEstructura::class)->para($actor, $panel['desde'], $panel['hasta'], $filtros->infraestructuraId);

        return view('contabilidad.index', [
            'panel' => $panel, 'opciones' => $opciones, 'filtros' => $filtros,
            'porInfraestructura' => $porInfraestructura,
            'estructura' => $estructura,
            'costoTotal' => $estructura ? CostoEstructura::combinar($porInfraestructura, $estructura) : null,
            'directoTotal' => CostosOperacion::resumen($lineas)['operativo'],
            'porTipo' => $this->nombrar(CostosOperacion::agrupar($lineas, 'tipo_activo_id'), TipoActivo::query()->get(['id', 'nombre'])->keyBy('id'), fn ($t) => $t->nombre),
            'porActivo' => $this->nombrar(CostosOperacion::agrupar($lineas, 'activo_id')->take(30), Activo::query()->whereIn('id', $lineas->pluck('activo_id')->filter()->unique())
                ->get(['id', 'codigo', 'nombre'])->keyBy('id'), fn ($a) => $a->codigo.' · '.$a->nombre),
            'porEmpresa' => $this->nombrar(CostosOperacion::agrupar($lineas, 'proveedor_id'), Proveedor::query()->whereIn('id', $lineas->pluck('proveedor_id')->filter()->unique())
                ->get(['id', 'razon_social', 'nombre_comercial'])->keyBy('id'), fn ($p) => $p->nombre),
            'descarga' => route('contabilidad.descargar', ['vista' => 'resumen'] + $filtros->consulta() + ['agrupacion' => $panel['agrupacion'], 'desde' => $panel['desde'], 'hasta' => $panel['hasta']]),
        ]);
    }

    public function sueldos(Request $request): View
    {
        [$filtros, $opciones] = $this->filtros($request);
        $p = self::periodoSueldos($request);
        $lineas = $this->costos->lineas($request->user(), $filtros->con(['desde' => $p['desde'], 'hasta' => $p['hasta']]))->where('concepto', 'mano_obra')->values();

        $resumen = app(ResumenSueldos::class)->para($request->user(), $filtros->con(['desde' => $p['desde'], 'hasta' => $p['hasta']]));

        return view('contabilidad.sueldos', [
            'periodo' => $p, 'opciones' => $opciones, 'filtros' => $filtros,
            'personas' => $this->sueldosPorPersona($lineas),
            // C-7: sueldo del período, tiempo aplicado, no asignado, utilización y horas extra por persona.
            'resumenSueldos' => $resumen, 'totalesSueldos' => ResumenSueldos::totales($resumen), 'totalesGrupo' => ResumenSueldos::totalesPorGrupo($resumen),
            'diasLaborales' => Jornada::diasLaborales($p['desde'], $p['hasta']),
            // Desglose por día dentro de la semana o el mes, y por mes dentro del año (por día no hace falta).
            'periodos' => CostosOperacion::porPeriodo($lineas, $p['agrupacion'] === 'anio' ? 'mes' : 'dia', $p['desde'], $p['hasta']),
            'resumen' => CostosOperacion::resumen($lineas),
            'descarga' => route('contabilidad.descargar', ['vista' => 'sueldos'] + $filtros->consulta() + $p),
            'descargaPdf' => route('contabilidad.descargar-sueldos-pdf', $filtros->consulta() + ['agrupacion' => $p['agrupacion']]),
        ]);
    }

    public function comparacion(Request $request, ComparacionEjecucion $comparacion): View
    {
        [$filtros, $opciones] = $this->filtros($request);

        return view('contabilidad.comparacion', ['opciones' => $opciones, 'filtros' => $filtros,
            'periodo' => ['agrupacion' => 'mes', 'desde' => '', 'hasta' => ''],
            'grupos' => $comparacion->porTipoActivo($request->user(), $filtros),
            'descarga' => route('contabilidad.descargar', ['vista' => 'comparacion'] + $filtros->consulta())]);
    }

    /** C-8: horas extra por autorizar y decididas (las que la cuenta puede ver). */
    public function horasExtra(Request $request): View
    {
        Gate::authorize('finanzas.ver');
        $actor = $request->user();
        $gestion = app(GestionHorasExtra::class);
        $filtro = $this->filtroHorasExtra($request);
        $horas = $this->consultaHorasExtra($actor, $filtro)->orderByRaw("case estado when 'por_autorizar' then 0 else 1 end")->orderByDesc('fecha')
            ->paginate(30)->withQueryString();

        return view('contabilidad.horas-extra', ['horas' => $horas, 'puede' => fn (HoraExtra $h) => $gestion->puedeDecidir($actor, $h),
            'filtro' => $filtro, 'factor' => Jornada::factorExtra(), 'maximo' => Jornada::maximoExtraDiario(), 'jornada' => Jornada::horasDiarias()]);
    }

    /** C-8: informe de horas extra en XLSX o PDF, con el mismo alcance y filtros que la pantalla. */
    public function descargarHorasExtra(Request $request, string $formato): Response
    {
        Gate::authorize('finanzas.ver');
        $actor = $request->user();
        $filtro = $this->filtroHorasExtra($request);
        $horas = $this->consultaHorasExtra($actor, $filtro)->orderBy('fecha')->orderBy('user_id')->limit(5000)->get();
        $factor = Jornada::factorExtra();
        $filas = $horas->map(function (HoraExtra $h) use ($factor) {
            $tarifa = $h->usuario?->tarifa_hora;
            $costo = $tarifa === null ? null : (int) round((float) $h->horas_extra * Importe::centavos($tarifa) * $factor);

            return [$h->fecha->format('d/m/Y'), (string) $h->usuario?->name, (string) $h->usuario?->rolDefinido()?->etiqueta(), (float) $h->horas_trabajadas,
                (float) $h->horas_extra, (float) $h->horas_excedidas, $costo, HoraExtra::ESTADOS[$h->estado] ?? $h->estado, (string) $h->decididoPor?->name, (string) $h->motivo];
        })->values();
        $aprobadas = $horas->where('estado', HoraExtra::APROBADA);
        $total = ['Total aprobado', '', '', null, round((float) $aprobadas->sum('horas_extra'), 2), null,
            $filas->filter(fn ($f, $i) => $horas[$i]->estado === HoraExtra::APROBADA)->sum(fn ($f) => $f[6] ?? 0), '', '', ''];
        $titulo = ['SIGO · Horas extra del '.$filtro['desde'].' al '.$filtro['hasta'].($filtro['estado'] ? ' · '.HoraExtra::ESTADOS[$filtro['estado']] : ''),
            'Jornada de '.Jornada::horasDiarias().' h, máximo '.Jornada::maximoExtraDiario().' h extra diarias, recargo '.$factor.'×. Generado el '
            .now(Zona::ZONA)->format('d/m/Y H:i').' por '.$actor->name.'. Importes en '.Dinero::simbolo((string) config('moneda.predeterminada', 'GTQ')).'.'];
        $columnas = [['Fecha', 'texto'], ['Persona', 'texto'], ['Rol', 'texto'], ['Horas trabajadas', 'horas'], ['Horas extra', 'horas'],
            ['Excede el máximo (no pagado)', 'horas'], ['Costo extra (con recargo)', 'moneda'], ['Estado', 'texto'], ['Decidido por', 'texto'], ['Motivo', 'texto']];
        $nombre = 'horas-extra-'.$filtro['desde'].'-'.$filtro['hasta'];
        if ($formato === 'xlsx') {
            return HojaXlsx::descargar($nombre.'.xlsx', $titulo, $columnas, [...$filas->all(), $total]);
        }

        return self::pdf($nombre.'.pdf', $titulo[0], view('contabilidad.horas-extra-pdf', ['titulo' => $titulo, 'columnas' => $columnas, 'filas' => $filas, 'total' => $total])->render());
    }

    /** PDF horizontal A4 (DejaVu Sans, sin recursos remotos ni scripts) generado en un directorio temporal que se borra siempre. */
    private static function pdf(string $archivo, string $titulo, string $html): Response
    {
        $contenido = DirectorioTemporal::usar(function (string $directorio) use ($titulo, $html) {
            $opciones = (new Options)->setIsRemoteEnabled(false)->setIsJavascriptEnabled(false)->setIsPhpEnabled(false)
                ->setDefaultFont('DejaVu Sans')->setTempDir($directorio)->setFontCache($directorio);
            $pdf = new Dompdf($opciones);
            $pdf->loadHtml($html, 'UTF-8');
            $pdf->setPaper('A4', 'landscape');
            $pdf->addInfo('Title', $titulo);
            $pdf->addInfo('Creator', 'SIGO');
            $pdf->render();
            $lienzo = $pdf->getCanvas();
            $lienzo->page_text($lienzo->get_width() - 110, $lienzo->get_height() - 20, 'Página {PAGE_NUM} de {PAGE_COUNT}',
                $pdf->getFontMetrics()->getFont('DejaVu Sans'), 7, [0.35, 0.35, 0.35]);

            return (string) $pdf->output();
        });

        return response($contenido, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$archivo.'"',
            'Cache-Control' => 'no-store, private']);
    }

    /**
     * Período de Sueldos: solo Día (hoy), Semana (lunes a domingo de esta semana), Mes (el mes en curso) o Año (el año en
     * curso). No se eligen
     * fechas: el cálculo es siempre el del período actual.
     *
     * @return array{agrupacion: string, desde: string, hasta: string}
     */
    private static function periodoSueldos(Request $request): array
    {
        $agrupacion = array_key_exists((string) $request->query('agrupacion'), ResumenSueldos::PERIODOS) ? (string) $request->query('agrupacion') : 'mes';
        $hoy = CarbonImmutable::now(Zona::ZONA);
        [$desde, $hasta] = match ($agrupacion) {
            'dia' => [$hoy, $hoy],
            'semana' => [$hoy->startOfWeek(CarbonImmutable::MONDAY), $hoy->endOfWeek(CarbonImmutable::SUNDAY)],
            'anio' => [$hoy->startOfYear(), $hoy->endOfYear()],
            default => [$hoy->startOfMonth(), $hoy->endOfMonth()],
        };

        return ['agrupacion' => $agrupacion, 'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()];
    }

    /** @return array{desde: string, hasta: string, estado: ?string} */
    private function filtroHorasExtra(Request $request): array
    {
        $v = $request->validate(['desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'estado' => ['nullable', Rule::in(array_keys(HoraExtra::ESTADOS))]]);
        $hoy = CarbonImmutable::now(Zona::ZONA);

        return ['desde' => $v['desde'] ?? $hoy->startOfMonth()->toDateString(), 'hasta' => $v['hasta'] ?? $hoy->endOfMonth()->toDateString(), 'estado' => $v['estado'] ?? null];
    }

    private function consultaHorasExtra(User $actor, array $filtro): Builder
    {
        return GestionHorasExtra::visibles($actor)->whereBetween('fecha', [$filtro['desde'], $filtro['hasta']])
            ->when($filtro['estado'], fn ($c, $e) => $c->where('estado', $e));
    }

    public function decidirHorasExtra(Request $request, HoraExtra $horas): RedirectResponse
    {
        $v = $request->validateWithBag('horas'.$horas->id, ['decision' => ['required', Rule::in(['aprobar', 'rechazar'])], 'motivo' => ['nullable', 'string', 'max:500']]);
        try {
            app(GestionHorasExtra::class)->decidir($request->user(), $horas, $v['decision'] === 'aprobar', $v['motivo'] ?? null);
        } catch (ValidationException $e) {
            throw $e->errorBag('horas'.$horas->id);
        }

        return back()->with('status', $v['decision'] === 'aprobar' ? 'Horas extra aprobadas.' : 'Horas extra rechazadas.');
    }

    public function descargar(Request $request, string $vista): Response
    {
        abort_unless(in_array($vista, ['resumen', 'sueldos', 'comparacion'], true), 404);
        [$filtros] = $this->filtros($request);
        $p = $vista === 'sueldos' ? self::periodoSueldos($request) : PanelCostos::periodo($request, 'mes');
        $lineas = $this->costos->lineas($request->user(), $filtros->con(['desde' => $p['desde'], 'hasta' => $p['hasta']]));
        $titulo = self::tituloDescarga($request, $vista, $p, $filtros);

        if ($vista === 'comparacion') {
            $grupos = app(ComparacionEjecucion::class)->porTipoActivo($request->user(), $filtros);
            $titulo[0] = 'SIGO · Personal interno vs empresa externa (mantenimientos preventivos cerrados)';

            return HojaXlsx::descargar('comparacion-interno-externo.xlsx', $titulo,
                [['Tipo de activo', 'texto'], ['Ejecuciones internas', 'entero'], ['Ejecuciones externas', 'entero'], ['Costo promedio interno', 'moneda'],
                    ['Costo promedio externo', 'moneda'], ['Diferencia (externo − interno)', 'moneda'], ['Días promedio interno', 'horas'], ['Días promedio externo', 'horas'],
                    ['Calidad interna (%)', 'porcentaje'], ['Calidad externa (%)', 'porcentaje'], ['Correctivos 90 d interno', 'entero'], ['Correctivos 90 d externo', 'entero'],
                    ['Ahorro anual estimado', 'moneda'], ['Conclusión', 'texto']],
                $grupos->map(fn ($c) => [$c['nombre'], $c['internas'], $c['externas'], $c['interna']['promedio'] ?? null, $c['externa']['promedio'] ?? null,
                    $c['diferencia'], $c['interna']['dias'] ?? null, $c['externa']['dias'] ?? null, $c['interna']['calidad'] ?? null, $c['externa']['calidad'] ?? null,
                    $c['interna']['correctivos'] ?? null, $c['externa']['correctivos'] ?? null, $c['ahorro_anual'], $c['conclusion']])->values()->all());
        }
        if ($vista === 'sueldos') {
            [$columnas, $filas] = $this->tablaSueldos($request, $filtros, $p);

            return HojaXlsx::descargar('sueldos-'.$p['desde'].'-'.$p['hasta'].'.xlsx', $titulo, $columnas, $filas);
        }
        $periodos = CostosOperacion::porPeriodo($lineas, $p['agrupacion'], $p['desde'], $p['hasta']);
        $filas = array_map(fn ($x) => [$x['etiqueta'], $x['conceptos']['mano_obra'], $x['conceptos']['contratacion'], $x['conceptos']['materiales'],
            $x['conceptos']['otros'], $x['operativo'], $x['conceptos']['compras']], $periodos);
        $r = CostosOperacion::resumen($lineas);
        $filas[] = ['Total', $r['mano_obra'], $r['contratacion'], $r['materiales'], $r['otros'], $r['operativo'], $r['compras']];
        // Los costos de estructura no se añaden al Excel de un proyecto (son de toda la organización o de la infraestructura).
        if ($filtros->proyectoId === null && ($estructura = app(CostoEstructura::class)->para($request->user(), $p['desde'], $p['hasta'], $filtros->infraestructuraId))) {
            $filas[] = ['', null, null, null, null, null, null];
            $filas[] = ['Costos de estructura (indirectos)', null, null, null, null, null, null];
            foreach ($estructura['infraestructuras'] as $e) {
                $filas[] = ['Supervisión · '.$e['nombre'], null, null, null, null, $e['supervision'], null];
            }
            if ($estructura['administracion'] > 0) {
                $filas[] = ['Administración general', null, null, null, null, $estructura['administracion'], null];
            }
            $filas[] = ['Costo total (operación + estructura)', null, null, null, null, $r['operativo'] + $estructura['total'], null];
        }

        return HojaXlsx::descargar('costos-'.$p['desde'].'-'.$p['hasta'].'.xlsx', $titulo,
            [['Período', 'texto'], ['Mano de obra interna', 'moneda'], ['Contratación externa', 'moneda'], ['Materiales', 'moneda'],
                ['Otros costos', 'moneda'], ['Costo de operación', 'moneda'], ['Compras recibidas', 'moneda']], $filas);
    }

    /** Sueldos en PDF: mismo período (botón Día, Semana, Mes o Año), filtros, alcance y filas que el XLSX. */
    public function descargarSueldosPdf(Request $request): Response
    {
        [$filtros] = $this->filtros($request);
        $p = self::periodoSueldos($request);
        $titulo = self::tituloDescarga($request, 'sueldos', $p, $filtros);
        $titulo[] = 'Jornada de '.Jornada::horasDiarias().' h × '.Jornada::diasLaborales($p['desde'], $p['hasta']).' días laborales. Sueldo del período = jornada × tarifa por hora; total pagado = sueldo + horas extra aprobadas.';
        [$columnas, $filas] = $this->tablaSueldos($request, $filtros, $p);

        return self::pdf('sueldos-'.$p['desde'].'-'.$p['hasta'].'.pdf', $titulo[0], view('contabilidad.tabla-pdf', ['titulo' => $titulo, 'columnas' => $columnas,
            'filas' => $filas, 'vacio' => 'No hay personal con tarifa ni tiempo registrado en este período.'])->render());
    }

    /** @return list<string> título (con período y proyecto, si lo hay) y línea de generación */
    private static function tituloDescarga(Request $request, string $vista, array $p, FiltrosCosto $filtros): array
    {
        $titulo = [($vista === 'sueldos' ? 'SIGO · Gasto en sueldos' : 'SIGO · Costos de operación')
            .($p['desde'] === $p['hasta'] ? ' del día '.$p['desde'] : ' del '.$p['desde'].' al '.$p['hasta']),
            'Generado el '.now(Zona::ZONA)->format('d/m/Y H:i').' por '.$request->user()->name.'. Importes en '.Dinero::simbolo((string) config('moneda.predeterminada', 'GTQ')).'.'];
        if ($filtros->proyectoId !== null && ($proyecto = ProyectoInfraestructura::query()->find($filtros->proyectoId, ['id', 'codigo', 'nombre']))) {
            $titulo[0] .= ' · Proyecto '.trim($proyecto->codigo.' '.$proyecto->nombre);
        }

        return $titulo;
    }

    /**
     * Tabla de Sueldos (XLSX y PDF): por grupo, cada persona, subtotal del grupo y total. Importes en centavos.
     *
     * @return array{0: list<array{0: string, 1: string}>, 1: list<list<mixed>>}
     */
    private function tablaSueldos(Request $request, FiltrosCosto $filtros, array $p): array
    {
        $resumen = app(ResumenSueldos::class)->para($request->user(), $filtros->con(['desde' => $p['desde'], 'hasta' => $p['hasta']]));
        $t = ResumenSueldos::totales($resumen);
        $fila = fn (array $f) => [$f['nombre'], $f['rol'], $f['tarifa'] !== null ? Importe::de($f['tarifa']).'/h' : 'Sin tarifa', $f['sueldo_periodo'],
            $f['horas_aplicadas'], $f['costo_aplicado'], $f['grupo'] === ResumenSueldos::OPERATIVO ? $f['horas_no_asignadas'] : null,
            $f['grupo'] === ResumenSueldos::OPERATIVO ? $f['costo_no_asignado'] : null, $f['utilizacion'], $f['costo_estructura'] ?: null, $f['horas_extra'],
            $f['costo_extra'], $f['total_pagado']];
        $filas = [];
        foreach (ResumenSueldos::totalesPorGrupo($resumen) as $grupo => $tg) {
            $delGrupo = $resumen->where('grupo', $grupo);
            if ($delGrupo->isEmpty()) {
                continue;
            }
            $filas[] = [ResumenSueldos::GRUPOS[$grupo], '', '', null, null, null, null, null, null, null, null, null, null];
            foreach ($delGrupo as $f) {
                $filas[] = $fila($f);
            }
            $filas[] = ['Subtotal '.mb_strtolower(ResumenSueldos::GRUPOS[$grupo]), '', '', $tg['sueldo_periodo'], $tg['horas_aplicadas'], $tg['costo_aplicado'],
                $grupo === ResumenSueldos::OPERATIVO ? $tg['horas_no_asignadas'] : null, $grupo === ResumenSueldos::OPERATIVO ? $tg['costo_no_asignado'] : null,
                $tg['utilizacion'], $tg['costo_estructura'] ?: null, $tg['horas_extra'], $tg['costo_extra'], $tg['total_pagado']];
        }
        if ($filas !== []) {
            $filas[] = ['Total', '', '', $t['sueldo_periodo'], $t['horas_aplicadas'], $t['costo_aplicado'], $t['horas_no_asignadas'], $t['costo_no_asignado'],
                $t['utilizacion'], $t['costo_estructura'] ?: null, $t['horas_extra'], $t['costo_extra'], $t['total_pagado']];
        }

        return [[['Persona', 'texto'], ['Rol', 'texto'], ['Tarifa por hora', 'texto'], ['Sueldo del período', 'moneda'], ['Horas aplicadas', 'horas'],
            ['Costo aplicado', 'moneda'], ['Horas no asignadas', 'horas'], ['Costo no asignado', 'moneda'], ['Utilización (%)', 'porcentaje'],
            ['Costo de estructura (indirecto)', 'moneda'], ['Horas extra aprobadas', 'horas'], ['Costo horas extra', 'moneda'], ['Total pagado', 'moneda']], $filas];
    }

    /**
     * Filtros validados contra el alcance: un ID de otra infraestructura (o un activo fuera del alcance) se rechaza con
     * 403 sin revelar nada. @return array{0: FiltrosCosto, 1: array<string, Collection>}
     */
    private function filtros(Request $request): array
    {
        Gate::authorize('finanzas.ver');
        $actor = $request->user();
        $alcance = AlcanceCostos::infraestructuras($actor);
        abort_if($alcance === [], 403);
        $infraestructuras = InfraestructuraCritica::query()->when($alcance !== null, fn ($q) => $q->whereIn('id', $alcance))->orderBy('nombre')->get(['id', 'codigo', 'nombre']);
        $v = $request->validate([
            'infraestructura' => ['nullable', 'integer', 'min:1'], 'activo' => ['nullable', 'integer', 'min:1'], 'tipo_activo' => ['nullable', 'integer', 'min:1'],
            'persona' => ['nullable', 'integer', 'min:1'], 'empresa' => ['nullable', 'integer', 'min:1'], 'proyecto' => ['nullable', 'integer', 'min:1'],
            'ejecucion' => ['nullable', Rule::in(['interna', 'externa'])],
            'tipo_mantenimiento' => ['nullable', Rule::enum(TipoMantenimiento::class)],
            'agrupacion' => ['nullable', 'string', 'max:10'], 'desde' => ['nullable', 'string', 'max:10'], 'hasta' => ['nullable', 'string', 'max:10'],
        ]);
        $infra = isset($v['infraestructura']) ? (int) $v['infraestructura'] : null;
        abort_if($infra !== null && ! $infraestructuras->contains('id', $infra), 403);
        $activos = Activo::query()->whereIn('infraestructura_id', $infra !== null ? [$infra] : $infraestructuras->pluck('id'))
            ->orderBy('codigo')->limit(1000)->get(['id', 'codigo', 'nombre', 'infraestructura_id']);
        $activo = isset($v['activo']) ? (int) $v['activo'] : null;
        abort_if($activo !== null && ! Activo::query()->whereKey($activo)->whereIn('infraestructura_id', $infraestructuras->pluck('id'))->exists(), 403);
        $proyecto = isset($v['proyecto']) ? ProyectoInfraestructura::query()->find((int) $v['proyecto']) : null;
        abort_if(isset($v['proyecto']) && ($proyecto === null || ! AlcanceCostos::veProyecto($actor, $proyecto)), 403);
        $personas = User::query()->where('activo', true)->whereIn('rol', [Rol::Operador->value, Rol::Supervisor->value])->orderBy('name')->get(['id', 'name', 'rol']);
        if ($alcance !== null) {
            $deAlcance = app(AlcanceInfraestructura::class);
            $personas = $personas->filter(fn (User $u) => $u->id === $actor->id || array_intersect($alcance, $deAlcance->deTrabajo($u)) !== []
                || array_intersect($alcance, $deAlcance->gestionadas($u)) !== [])->values();
        }

        return [
            new FiltrosCosto(infraestructuraId: $infra, activoId: $activo, tipoActivoId: isset($v['tipo_activo']) ? (int) $v['tipo_activo'] : null,
                tipoMantenimiento: $v['tipo_mantenimiento'] ?? null, ejecucion: $v['ejecucion'] ?? null,
                personaId: isset($v['persona']) ? (int) $v['persona'] : null, empresaId: isset($v['empresa']) ? (int) $v['empresa'] : null,
                proyectoId: $proyecto?->id),
            [
                'infraestructuras' => $infraestructuras, 'activos' => $activos, 'personas' => $personas,
                'tipos' => TipoActivo::query()->orderBy('nombre')->get(['id', 'nombre']),
                'empresas' => Proveedor::query()->where('activo', true)->orderBy('razon_social')->get(['id', 'razon_social', 'nombre_comercial', 'clase']),
                'ejecuciones' => collect([EjecucionMantenimiento::Interna, EjecucionMantenimiento::Externa]),
            ],
        ];
    }

    /** @return Collection<int, array{nombre: string, rol: string, horas: float, tarifas: string, centavos: int, sin_tarifa: bool}> */
    private function sueldosPorPersona(Collection $lineas): Collection
    {
        $usuarios = User::query()->whereIn('id', $lineas->pluck('user_id')->unique())->get(['id', 'name', 'rol', 'tarifa_hora'])->keyBy('id');

        return $lineas->groupBy('user_id')->map(function (Collection $g, $id) use ($usuarios) {
            $u = $usuarios[$id] ?? null;
            $tarifas = $g->pluck('tarifa')->filter()->unique()->map(fn ($t) => Importe::de($t).'/h')->implode(', ');

            return ['id' => (int) $id, 'nombre' => $u?->name ?? 'Persona #'.$id, 'rol' => $u?->rolDefinido()?->etiqueta() ?? '',
                'horas' => round((float) $g->sum('horas'), 2), 'tarifas' => $tarifas ?: 'Sin tarifa', 'centavos' => (int) $g->sum('centavos'),
                'sin_tarifa' => $g->contains(fn ($l) => $l['tarifa'] === null)];
        })->sortByDesc('centavos')->values();
    }

    /** @return list<array{nombre: string, conceptos: array<string, int|float>}> */
    private function nombrar(Collection $grupos, Collection $modelos, callable $nombre): array
    {
        $filas = [];
        foreach ($grupos as $id => $g) {
            $filas[] = ['id' => $id, 'nombre' => isset($modelos[$id]) ? $nombre($modelos[$id]) : '#'.$id, 'conceptos' => $g['conceptos']];
        }

        return $filas;
    }
}

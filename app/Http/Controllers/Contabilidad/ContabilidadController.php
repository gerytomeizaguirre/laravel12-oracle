<?php

namespace App\Http\Controllers\Contabilidad;

use App\Enums\EjecucionMantenimiento;
use App\Enums\Rol;
use App\Enums\TipoMantenimiento;
use App\Http\Controllers\Controller;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\TipoActivo;
use App\Models\User;
use App\Queries\Contabilidad\ComparacionEjecucion;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Queries\Contabilidad\PanelCostos;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Contabilidad\HojaXlsx;
use App\Support\Contabilidad\Importe;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Presupuestos\Dinero;
use App\Support\Zona;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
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

        return view('contabilidad.index', [
            'panel' => $panel, 'opciones' => $opciones, 'filtros' => $filtros,
            'porInfraestructura' => $this->nombrar(CostosOperacion::agrupar($lineas, 'infraestructura_id'), $opciones['infraestructuras']->keyBy('id'), fn ($i) => $i->codigo.' · '.$i->nombre),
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
        $p = PanelCostos::periodo($request, 'mes');
        $lineas = $this->costos->lineas($request->user(), $filtros->con(['desde' => $p['desde'], 'hasta' => $p['hasta']]))->where('concepto', 'mano_obra')->values();

        return view('contabilidad.sueldos', [
            'periodo' => $p, 'opciones' => $opciones, 'filtros' => $filtros,
            'personas' => $this->sueldosPorPersona($lineas),
            'periodos' => CostosOperacion::porPeriodo($lineas, $p['agrupacion'], $p['desde'], $p['hasta']),
            'resumen' => CostosOperacion::resumen($lineas),
            'descarga' => route('contabilidad.descargar', ['vista' => 'sueldos'] + $filtros->consulta() + $p),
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

    public function descargar(Request $request, string $vista): Response
    {
        abort_unless(in_array($vista, ['resumen', 'sueldos', 'comparacion'], true), 404);
        [$filtros] = $this->filtros($request);
        $p = PanelCostos::periodo($request, 'mes');
        $lineas = $this->costos->lineas($request->user(), $filtros->con(['desde' => $p['desde'], 'hasta' => $p['hasta']]));
        $titulo = [($vista === 'sueldos' ? 'SIGO · Gasto en sueldos' : 'SIGO · Costos de operación').' del '.$p['desde'].' al '.$p['hasta'],
            'Generado el '.now(Zona::ZONA)->format('d/m/Y H:i').' por '.$request->user()->name.'. Importes en '.Dinero::simbolo((string) config('moneda.predeterminada', 'GTQ')).'.'];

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
            $personas = $this->sueldosPorPersona($lineas->where('concepto', 'mano_obra')->values());

            return HojaXlsx::descargar('sueldos-'.$p['desde'].'-'.$p['hasta'].'.xlsx', $titulo,
                [['Persona', 'texto'], ['Rol', 'texto'], ['Horas', 'horas'], ['Tarifa por hora', 'texto'], ['Costo', 'moneda']],
                $personas->map(fn ($f) => [$f['nombre'], $f['rol'], $f['horas'], $f['tarifas'], $f['centavos']])->values()->all());
        }
        $periodos = CostosOperacion::porPeriodo($lineas, $p['agrupacion'], $p['desde'], $p['hasta']);
        $filas = array_map(fn ($x) => [$x['etiqueta'], $x['conceptos']['mano_obra'], $x['conceptos']['contratacion'], $x['conceptos']['materiales'],
            $x['conceptos']['otros'], $x['operativo'], $x['conceptos']['compras']], $periodos);
        $r = CostosOperacion::resumen($lineas);
        $filas[] = ['Total', $r['mano_obra'], $r['contratacion'], $r['materiales'], $r['otros'], $r['operativo'], $r['compras']];

        return HojaXlsx::descargar('costos-'.$p['desde'].'-'.$p['hasta'].'.xlsx', $titulo,
            [['Período', 'texto'], ['Mano de obra interna', 'moneda'], ['Contratación externa', 'moneda'], ['Materiales', 'moneda'],
                ['Otros costos', 'moneda'], ['Costo de operación', 'moneda'], ['Compras pagadas', 'moneda']], $filas);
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

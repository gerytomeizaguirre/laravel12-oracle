<?php

namespace App\Queries\Presupuestos;

use App\Enums\EstadoContrato;
use App\Enums\EstadoGasto;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\EstadoVersionPresupuesto;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CategoriaPresupuestaria;
use App\Models\CompromisoPresupuestario;
use App\Models\Contrato;
use App\Models\Gasto;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\SolicitudCierreCompromiso;
use App\Models\User;
use App\Models\VersionPresupuesto;
use App\Support\Presupuestos\Dinero;
use Illuminate\Support\Collection;

/**
 * M10.1 (UX-45): datos del panel de presupuesto. Solo se invoca tras autorizar verPresupuesto; las acciones
 * visibles dependen de las mismas habilidades que revalidan las acciones (gestionarPresupuesto y
 * decidirAutorizacion, más la separación de funciones).
 */
class PanelPresupuesto
{
    public function __construct(private DisponibilidadPresupuestaria $disponibilidad, private GastosReales $gastos,
        private PagosRealizados $pagos) {}

    /** @return array<string, mixed> */
    public function datos(User $actor, Operacion $operacion, ?int $numeroVersion, ?int $partidaEnEdicion): array
    {
        $operacion->load(['area:id,codigo,nombre', 'supervisor:id,name', 'proceso:id,codigo,nombre', 'proyecto:id,operacion_id,codigo',
            'ocurrenciaPreventiva:id,plan_mantenimiento_id,operacion_id', 'ocurrenciaPreventiva.plan:id,codigo', 'ordenCorrectiva:id,operacion_id']);
        $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->id)
            ->with(['moneda:id,codigo,nombre', 'creadoPor:id,name'])->first();
        $gestiona = $actor->can('gestionarPresupuesto', $operacion);

        $datos = ['operacion' => $operacion, 'presupuesto' => $presupuesto, 'puedeGestionar' => $gestiona, 'versiones' => collect(),
            'version' => null, 'autorizada' => null, 'vigente' => null, 'puedeDecidir' => false, 'partidaEnEdicion' => null,
            'monedas' => collect(), 'categorias' => collect(), 'ultimaActualizacion' => null, 'resumen' => null, 'compromisos' => collect(),
            'partidasCompromiso' => collect(), 'contratos' => collect(), 'solicitudesCierre' => collect(), 'puedeAutorizarCierreCompromiso' => false,
            'ejecucion' => [], 'historialCierres' => collect()];
        if ($presupuesto === null) {
            $datos['monedas'] = $gestiona ? Moneda::query()->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']) : collect();

            return $datos;
        }

        $versiones = VersionPresupuesto::query()->where('presupuesto_id', $presupuesto->id)->orderByDesc('numero')
            ->with(['creadaPor:id,name', 'presentadaPor:id,name', 'solicitud:id,operacion_id,numero,estado,motivo_decision,decidida_at,decidida_por_id,solicitada_por_id,observaciones',
                'solicitud.decisor:id,name', 'partidas.categoria:id,codigo,nombre,activo'])->get();
        $vigente = $versiones->first();
        $version = ($numeroVersion !== null ? $versiones->firstWhere('numero', $numeroVersion) : null) ?? $vigente;
        $autorizada = $versiones->first(fn ($v) => $v->estado === EstadoVersionPresupuesto::Aprobada);

        $puedeDecidir = $vigente->estado === EstadoVersionPresupuesto::Presentada
            && $vigente->solicitud?->estado === EstadoSolicitudAutorizacion::Pendiente
            && ! in_array($actor->id, [(int) $vigente->creada_por_id, (int) $vigente->presentada_por_id, (int) $vigente->solicitud?->solicitada_por_id], true)
            && $actor->can('decidirSolicitudPresupuestaria', [$operacion, $vigente->solicitud]);

        $editable = $gestiona && $version->editable();
        $usadas = $version->partidas->pluck('categoria_presupuestaria_id')->all();

        return array_merge($datos, [
            'versiones' => $versiones, 'version' => $version, 'vigente' => $vigente, 'autorizada' => $autorizada, 'puedeDecidir' => $puedeDecidir,
            'editable' => $editable,
            'partidaEnEdicion' => $editable && $partidaEnEdicion !== null ? $version->partidas->firstWhere('id', $partidaEnEdicion) : null,
            // Activas y, para conservar partidas existentes, las desactivadas ya usadas en la versión.
            'categorias' => $editable ? CategoriaPresupuestaria::query()->where(fn ($q) => $q->where('activo', true)->orWhereIn('id', $usadas ?: [0]))
                ->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'activo']) : collect(),
            'ultimaActualizacion' => $versiones->max('updated_at'),
        ], $this->compromisos($actor, $operacion, $presupuesto, $autorizada, $gestiona));
    }

    /**
     * M10.2: resumen económico (estimado, autorizado, comprometido, disponible), compromisos con su historial y, para
     * quien gestiona, las partidas de la versión autorizada y los contratos M8 del proyecto de la orden.
     *
     * @return array<string, mixed>
     */
    private function compromisos(User $actor, Operacion $operacion, Presupuesto $presupuesto, ?VersionPresupuesto $autorizada, bool $gestiona): array
    {
        $compromisos = CompromisoPresupuestario::query()->where('presupuesto_id', $presupuesto->id)->orderByDesc('id')
            ->with(['partida:id,version_presupuesto_id,concepto', 'contrato:id,proyecto_id,codigo,referencia,valor,moneda,estado', 'responsable:id,name',
                'versionAutorizada:id,numero', 'movimientos.actor:id,name', 'movimientos.version:id,numero'])->get();
        $contratos = collect();
        if ($gestiona && $operacion->proyecto) {
            $contratos = Contrato::query()->where('proyecto_id', $operacion->proyecto->id)
                ->whereIn('estado', [EstadoContrato::Borrador->value, EstadoContrato::Formalizado->value])->orderBy('codigo')
                ->get(['id', 'codigo', 'referencia', 'valor', 'moneda', 'estado']);
        }

        return [
            'resumen' => $this->disponibilidad->resumen($presupuesto) + ['gastado' => $this->gastos->totalOrden($operacion->id),
                'pagado' => $this->pagos->totalOrden($operacion->id), 'pendiente_pago' => $this->pagos->pendienteOrden($operacion->id)],
            'compromisos' => $compromisos,
            'partidasCompromiso' => $gestiona && $autorizada ? $autorizada->partidas : collect(),
            'contratos' => $contratos,
            // D-14: solicitudes de liberación o cancelación abiertas y si el actor puede autorizarlas (la Action revalida).
            'solicitudesCierre' => SolicitudCierreCompromiso::query()->whereIn('abierta_compromiso_presupuestario_id', $compromisos->modelKeys() ?: [0])
                ->with(['solicitante:id,name', 'evidencia'])->get()->keyBy('compromiso_presupuestario_id'),
            'puedeAutorizarCierreCompromiso' => $actor->can('autorizarCierreCompromiso', $operacion),
            // B-07: ejecución por compromiso y solicitudes resueltas (con su evidencia) para el historial.
            'ejecucion' => $this->ejecucion($compromisos),
            'historialCierres' => SolicitudCierreCompromiso::query()->whereIn('compromiso_presupuestario_id', $compromisos->modelKeys() ?: [0])
                ->with(['solicitante:id,name', 'autorizador:id,name', 'evidencia'])->orderByDesc('id')->get()->groupBy('compromiso_presupuestario_id'),
        ];
    }

    /**
     * B-07: original, ejecutado (gastos confirmados), reservado por borradores, remanente (vigente − ejecutado −
     * borradores) y liberado (D-15: derivado de los movimientos de reducción y liberación; no hay columna propia).
     *
     * @return array<int, array{ejecutado: string, borradores: string, remanente: string, liberado: string}>
     */
    private function ejecucion(Collection $compromisos): array
    {
        $gastos = Gasto::query()->whereIn('compromiso_presupuestario_id', $compromisos->modelKeys() ?: [0])
            ->whereIn('estado', [EstadoGasto::Confirmado->value, EstadoGasto::Borrador->value])->toBase()
            ->get(['compromiso_presupuestario_id', 'estado', 'importe'])->groupBy('compromiso_presupuestario_id');
        $liberadores = [TipoMovimientoCompromiso::Reduccion, TipoMovimientoCompromiso::Liberacion, TipoMovimientoCompromiso::LiberacionComplementaria];

        return $compromisos->mapWithKeys(function (CompromisoPresupuestario $c) use ($gastos, $liberadores) {
            $filas = $gastos->get($c->id, collect());
            $ejecutado = Dinero::sumar($filas->where('estado', EstadoGasto::Confirmado->value)->pluck('importe'));
            $borradores = Dinero::sumar($filas->where('estado', EstadoGasto::Borrador->value)->pluck('importe'));
            $remanente = Dinero::restar($c->importe_vigente, Dinero::sumar([$ejecutado, $borradores]));

            return [$c->id => ['ejecutado' => $ejecutado, 'borradores' => $borradores,
                'remanente' => Dinero::esPositivo($remanente) ? $remanente : '0.00',
                'liberado' => Dinero::sumar($c->movimientos->filter(fn ($m) => in_array($m->tipo, $liberadores, true))->pluck('importe'))]];
        })->all();
    }
}

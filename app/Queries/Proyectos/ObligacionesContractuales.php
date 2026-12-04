<?php

namespace App\Queries\Proyectos;

use App\Enums\EstadoCompromiso;
use App\Enums\EstadoGasto;
use App\Enums\ResultadoVerificacionEntregable;
use App\Models\ActuacionContractual;
use App\Models\CompromisoPresupuestario;
use App\Models\Contrato;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\PresentacionEntregable;
use App\Queries\Presupuestos\PagosRealizados;
use App\Support\Presupuestos\Dinero;

/** D-26: lectura informativa; nunca certifica extinción ni modifica movimientos económicos. */
class ObligacionesContractuales
{
    public function __construct(private PagosRealizados $pagos) {}

    /** @return array{estado: string, contratos: list<array<string, mixed>>} */
    public function evaluar(Operacion $orden): array
    {
        $id = (int) $orden->id;
        $contratos = Contrato::query()
            ->where(fn ($q) => $q->whereHas('proyecto', fn ($p) => $p->where('operacion_id', $id))
                ->orWhereIn('id', CompromisoPresupuestario::query()->where('operacion_id', $id)->whereNotNull('contrato_id')->select('contrato_id'))
                ->orWhereIn('id', Gasto::query()->where('operacion_id', $id)->whereNotNull('contrato_id')->select('contrato_id'))
                ->orWhereIn('id', Pago::query()->where('operacion_id', $id)->whereNotNull('contrato_id')->select('contrato_id')))
            ->with('proyecto:id,operacion_id')->orderBy('id')->get();
        $detalles = $contratos->map(fn (Contrato $contrato) => $this->contrato($orden, $contrato))->all();

        return ['estado' => $contratos->isEmpty() ? 'correcto'
            : (collect($detalles)->contains(fn ($fila) => $fila['estado'] === 'bloqueado') ? 'bloqueado' : 'pendiente'),
            'contratos' => array_values($detalles)];
    }

    /** @return array<string, mixed> */
    private function contrato(Operacion $orden, Contrato $contrato): array
    {
        $compromisos = CompromisoPresupuestario::query()->where('operacion_id', $orden->id)
            ->where('contrato_id', $contrato->id)->orderBy('id')->get();
        $gastos = Gasto::query()->where('operacion_id', $orden->id)->where('contrato_id', $contrato->id)
            ->with('moneda:id,codigo')->orderBy('id')->get();
        $pagos = Pago::query()->where('operacion_id', $orden->id)->where('contrato_id', $contrato->id)->orderBy('id')->get();
        $confirmados = $gastos->filter(fn (Gasto $g) => $g->estado === EstadoGasto::Confirmado);
        $gastado = Dinero::sumar($confirmados->pluck('importe'));
        $pagado = $this->pagos->totalContrato((int) $contrato->id);
        $pendiente = Dinero::restar($gastado, $pagado);
        $actos = ActuacionContractual::query()->where('operacion_id', $orden->id)
            ->where('contrato_id', $contrato->id)->orderBy('id')->get();
        $m8 = $this->conformidadesM8($orden, $contrato);
        $motivos = [];
        $inconsistente = (int) $contrato->proyecto?->operacion_id !== (int) $orden->id
            || $gastos->contains(fn (Gasto $g) => $g->moneda?->codigo !== $contrato->moneda)
            || Dinero::mayorQue($pagado, $gastado)
            || CompromisoPresupuestario::query()->where('contrato_id', $contrato->id)->where('operacion_id', '!=', $orden->id)->exists()
            || Gasto::query()->where('contrato_id', $contrato->id)->where('operacion_id', '!=', $orden->id)->exists()
            || Pago::query()->where('contrato_id', $contrato->id)->where('operacion_id', '!=', $orden->id)->exists();
        if ($inconsistente) {
            $motivos[] = 'La atribución de orden, moneda o importes es inconsistente.';
        }
        if ($compromisos->isEmpty() && $gastos->isEmpty() && $pagos->isEmpty()) {
            $motivos[] = 'D-27: la ausencia de obligaciones requiere declaración y autoridad institucional ratificada.';
        } elseif ($compromisos->contains(fn ($c) => $c->estado !== EstadoCompromiso::Cumplido)
            || Dinero::esPositivo($pendiente)) {
            $motivos[] = 'Hay compromisos sin cumplimiento o gastos con pago pendiente.';
        }
        if ($m8 === []) {
            $motivos[] = 'D-17: no hay conformidad M8 inequívoca de entregables para este contrato y versión.';
        }
        if ($actos->isNotEmpty()) {
            $motivos[] = 'Las actuaciones D-17/D-18/D-27 están preparadas; ninguna acredita todavía una decisión institucional.';
        }
        $motivos[] = 'D-17/D-18/D-26/D-27: falta ratificar la autoridad y los actos con efecto contractual.';

        return [
            'contrato_id' => $contrato->id, 'version_actual' => $contrato->version,
            'estado' => $inconsistente || (! $compromisos->isEmpty() && $compromisos->every(fn ($c) => $c->estado === EstadoCompromiso::Cumplido)
                && ! Dinero::esPositivo($pendiente)) ? 'bloqueado' : 'pendiente',
            'moneda' => $contrato->moneda, 'compromisos' => $compromisos->map(fn ($c) => [
                'id' => $c->id, 'estado' => $c->estado->value, 'original' => $c->importe_original,
                'vigente' => $c->importe_vigente, 'version_contrato' => $c->contrato_version,
            ])->all(),
            'gastado' => $gastado, 'pagado' => $pagado,
            'pendiente_pago' => Dinero::mayorQue($pagado, $gastado) ? null : $pendiente,
            'actuaciones_preparatorias' => $actos->map(fn ($a) => [
                'id' => $a->id, 'tipo' => $a->tipo, 'version_contrato' => $a->version_contrato,
                'vigente_como_evidencia' => $a->version_contrato === $contrato->version,
            ])->all(),
            'decisiones_m8' => $m8, 'motivos' => $motivos,
        ];
    }

    /** @return list<int> Decisiones conformes de la última presentación de cada entregable, solo como evidencia M8. */
    private function conformidadesM8(Operacion $orden, Contrato $contrato): array
    {
        // GestionContratos::cambiarEstado verifica la firma sobre la versión preparada (N) y deja el contrato formalizado en N + 1,
        // la misma convención que Contrato::acreditado (documento de la versión anterior). La evidencia es de la versión N + 1.
        $verificada = $contrato->verificacionesFirma()->max('version_contrato');
        if ($verificada === null) {
            return [];
        }
        $ultimaFormalizada = (int) $verificada + 1;
        $presentaciones = PresentacionEntregable::query()->whereHas('entregable',
            fn ($q) => $q->where('proyecto_id', $contrato->proyecto_id))
            ->with(['entregable', 'decision'])->orderByDesc('numero')->orderByDesc('id')->get();
        $decisiones = [];
        foreach ($presentaciones->unique('entregable_id') as $presentacion) {
            $entregable = $presentacion->entregable;
            $decision = $presentacion->decision;
            if ($entregable !== null && (int) $presentacion->contrato_id === (int) $contrato->id
                && (int) $entregable->proyecto_id === (int) $contrato->proyecto_id
                && (int) $contrato->proyecto?->operacion_id === (int) $orden->id
                && $decision?->decision === ResultadoVerificacionEntregable::Conforme
                && (int) $decision->entregable_version === (int) $entregable->version
                && $decision->criterio_hash === CondicionesEjecutorEntregable::huellaCriterio($entregable)
                && (int) $presentacion->contrato_version === (int) $ultimaFormalizada
                && (int) $presentacion->contrato_version === (int) $contrato->version) {
                $decisiones[] = (int) $decision->id;
            }
        }

        return $decisiones;
    }
}

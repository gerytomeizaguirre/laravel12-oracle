<?php

namespace App\Queries\Proyectos;

use App\Actions\Proyectos\GestionAsignaciones;
use App\Actions\Proyectos\ValidarCoordinadorProyecto;
use App\Contracts\Proyectos\ControlPreparacionProyecto;
use App\Enums\EstadoActividad;
use App\Enums\EstadoPlanificacion;
use App\Enums\EstadoRequisito;
use App\Enums\ModalidadProyecto;
use App\Enums\TipoEjecucion;
use App\Models\AsignacionEjecutor;
use App\Models\Contrato;
use App\Models\EntregableProyecto;
use App\Models\HitoProyecto;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Support\Operaciones\RequisitoCierre;
use Illuminate\Support\Collection;

/**
 * M8.3: preparación del proyecto en tres grupos, con datos reales y estados actuales (una pérdida de vigencia o de
 * alcance afecta la preparación de hoy sin borrar la asignación histórica).
 *
 * - Operativa (`cronograma`): hitos vigentes, cada uno con al menos un entregable vigente.
 * - Contractual (`contratos`, externa/mixta): todo contrato usado por asignaciones externas activas está acreditado
 *   (Contrato::acreditado); sin asignaciones, basta uno acreditado (regla M8.2).
 * - Ejecutores (`personal_interno`, `ejecutores_externos`): cada entregable vigente de esa parte tiene un ejecutor válido
 *   hoy. Interno: asignación interna activa o actividad M5 vinculada no cancelada, con responsable apto. Externo:
 *   asignación con proveedor activo y parte del contrato, contrato acreditado cuya vigencia cubre la participación.
 *
 * Estados: Cumplido; Pendiente (se muestra «Bloqueado»: obligación concreta sin satisfacer o relación inválida);
 * No verificable (faltan los datos para acreditarlo, p. ej. no hay entregables de esa parte). Una colección vacía nunca
 * cuenta como cumplida. Cumplir todo solo retira el bloqueo M8: el inicio sigue exigiendo M5 (autorización técnica).
 */
class PreparacionModalidadProyecto implements ControlPreparacionProyecto
{
    public function requisitos(Proyecto $proyecto): array
    {
        $proyecto->loadMissing('operacion');

        return $this->evaluar($proyecto, $this->entregables([$proyecto->id]),
            $proyecto->hitos()->where('estado', EstadoPlanificacion::Planificado->value)->orderBy('orden')->get(['id', 'proyecto_id', 'codigo']),
            fn () => $proyecto->contratos()->with('proveedores')->get());
    }

    /**
     * M8.5: los mismos requisitos para una página de la bandeja, con entregables, hitos y contratos cargados en bloque
     * (una consulta por colección para toda la página, no por proyecto). Requiere la orden central cargada.
     *
     * @param  Collection<int, Proyecto>  $proyectos
     * @return array<int, list<RequisitoCierre>> requisitos por id de proyecto
     */
    public function paraProyectos(Collection $proyectos): array
    {
        $ids = $proyectos->pluck('id')->all();
        if ($ids === []) {
            return [];
        }
        $entregables = $this->entregables($ids)->groupBy('proyecto_id');
        $hitos = HitoProyecto::query()->whereIn('proyecto_id', $ids)->where('estado', EstadoPlanificacion::Planificado->value)
            ->orderBy('orden')->get(['id', 'proyecto_id', 'codigo'])->groupBy('proyecto_id');
        $externas = $proyectos->filter(fn (Proyecto $p) => $p->modalidad->requiereEjecutoresExternos())->pluck('id')->all();
        $contratos = Contrato::query()->whereIn('proyecto_id', $externas)->with('proveedores')->get()->groupBy('proyecto_id');

        return $proyectos->mapWithKeys(fn (Proyecto $p) => [$p->id => $this->evaluar($p, $entregables->get($p->id, collect()),
            $hitos->get($p->id, collect()), fn () => $contratos->get($p->id, collect()))])->all();
    }

    /**
     * Estado global de preparación, común a la bandeja y a la ficha: cumplido solo si todos los requisitos lo están;
     * bloqueado si alguno tiene una obligación concreta sin satisfacer; no verificable en otro caso. No es un porcentaje
     * ni la autorización técnica M5.
     *
     * @param  list<RequisitoCierre>  $requisitos
     * @return array{estado: EstadoRequisito, etiqueta: string, faltantes: list<RequisitoCierre>}
     */
    public static function resumen(array $requisitos): array
    {
        $faltantes = array_values(array_filter($requisitos, fn (RequisitoCierre $r) => ! $r->cumplido()));
        $estado = match (true) {
            $requisitos !== [] && $faltantes === [] => EstadoRequisito::Cumplido,
            collect($faltantes)->contains(fn (RequisitoCierre $r) => $r->estado === EstadoRequisito::Pendiente) => EstadoRequisito::Pendiente,
            default => EstadoRequisito::NoVerificable,
        };

        return ['estado' => $estado, 'etiqueta' => self::etiqueta($estado), 'faltantes' => $faltantes];
    }

    /** @param  list<int>  $ids */
    private function entregables(array $ids): Collection
    {
        return EntregableProyecto::query()->whereIn('proyecto_id', $ids)
            ->where('estado', EstadoPlanificacion::Planificado->value)
            ->whereHas('hito', fn ($q) => $q->where('estado', EstadoPlanificacion::Planificado->value))
            ->with(['hito', 'actividad.responsable', 'asignaciones' => fn ($q) => $q->where('activa', true)
                ->with(['usuario', 'proveedor', 'contrato.proveedores'])])
            ->orderBy('codigo')->get();
    }

    /** @return list<RequisitoCierre> */
    private function evaluar(Proyecto $proyecto, Collection $entregables, Collection $hitos, callable $contratos): array
    {
        $requisitos = $proyecto->modalidad === ModalidadProyecto::Mixta ? [$this->justificacion($proyecto)] : [];
        $requisitos[] = $this->cronograma($hitos, $entregables);
        if ($proyecto->modalidad !== ModalidadProyecto::Externa) {
            $requisitos[] = $this->internos($proyecto->operacion, $entregables->where('tipo_ejecucion', TipoEjecucion::Interna));
        }
        if ($proyecto->modalidad->requiereEjecutoresExternos()) {
            $externos = $entregables->where('tipo_ejecucion', TipoEjecucion::Externa);
            $requisitos[] = $this->contratos($contratos, $externos);
            $requisitos[] = $this->externos($externos);
        }

        return $requisitos;
    }

    public function impedimentoParaIniciar(Operacion $operacion): ?string
    {
        $proyecto = Proyecto::query()->where('operacion_id', $operacion->id)->first();
        if ($proyecto === null) {
            return null;
        }
        $faltantes = array_filter($this->requisitos($proyecto->setRelation('operacion', $operacion)), fn (RequisitoCierre $r) => ! $r->cumplido());
        if ($faltantes === []) {
            return null;
        }

        // Fase 2: mensaje comprensible con lo que falta (el detalle de cada requisito), sin términos técnicos.
        return "No puedes iniciar el proyecto {$proyecto->codigo} (modalidad ".mb_strtolower($proyecto->modalidad->etiqueta()).') porque todavía falta: '
            .implode(' ', array_map(fn (RequisitoCierre $r) => $r->etiqueta.' — '.self::etiqueta($r->estado).': '.rtrim($r->detalle, '.').'.', $faltantes));
    }

    /**
     * Fase 2: un proyecto mixto no sale de borrador sin justificar la ejecución mixta. Los demás requisitos (cronograma,
     * contratos, ejecutores) se siguen exigiendo al iniciar, no al planificar.
     */
    public function impedimentoParaPlanificar(Operacion $operacion): ?string
    {
        $proyecto = Proyecto::query()->where('operacion_id', $operacion->id)->first();
        if ($proyecto === null || $proyecto->justificacionMixtaCompleta()) {
            return null;
        }

        return "No puedes planificar el proyecto {$proyecto->codigo} porque todavía falta la justificación de la ejecución mixta: "
            .'indica en la ficha del proyecto qué hará el personal de la organización y qué el proveedor externo.';
    }

    private function justificacion(Proyecto $proyecto): RequisitoCierre
    {
        $etiqueta = 'Justificación de la ejecución mixta';
        if ($proyecto->justificacionMixtaCompleta()) {
            return new RequisitoCierre('justificacion_mixta', $etiqueta, EstadoRequisito::Cumplido,
                'Registrada: explica por qué participan personal de la organización y proveedores externos.');
        }

        return new RequisitoCierre('justificacion_mixta', $etiqueta, EstadoRequisito::Pendiente,
            trim((string) $proyecto->justificacion_mixta) === ''
                ? 'Falta explicar por qué el proyecto requiere personal de la organización y proveedores externos.'
                : 'La justificación registrada es demasiado breve (mínimo '.Proyecto::MINIMO_JUSTIFICACION.' caracteres).');
    }

    /** Etiqueta de M8 para cada estado: «Pendiente» significa bloqueado por una obligación concreta. */
    public static function etiqueta(EstadoRequisito $estado): string
    {
        return match ($estado) {
            EstadoRequisito::Cumplido => 'cumplido',
            EstadoRequisito::Pendiente => 'bloqueado',
            EstadoRequisito::NoVerificable => 'no verificable',
        };
    }

    private function cronograma(Collection $hitos, Collection $entregables): RequisitoCierre
    {
        if ($hitos->isEmpty()) {
            return new RequisitoCierre('cronograma', 'Hitos y entregables planificados (M8.3)', EstadoRequisito::NoVerificable,
                'No hay hitos planificados: no hay trabajo identificable con el que verificar la preparación.');
        }
        $sinEntregables = $hitos->reject(fn ($h) => $entregables->contains('hito_id', $h->id))->pluck('codigo');
        if ($sinEntregables->isNotEmpty()) {
            return new RequisitoCierre('cronograma', 'Hitos y entregables planificados (M8.3)', EstadoRequisito::Pendiente,
                'Hitos sin entregables vigentes: '.$sinEntregables->join(', ').'.');
        }

        return new RequisitoCierre('cronograma', 'Hitos y entregables planificados (M8.3)', EstadoRequisito::Cumplido,
            "{$hitos->count()} hito(s) con {$entregables->count()} entregable(s) vigentes dentro del período de la orden central. No indica avance.");
    }

    private function internos(Operacion $orden, Collection $entregables): RequisitoCierre
    {
        $etiqueta = 'Personal institucional asignado';
        if ($entregables->isEmpty()) {
            return new RequisitoCierre('personal_interno', $etiqueta, EstadoRequisito::NoVerificable,
                'Falta indicar qué actividades realizará el personal de la organización: no hay entregables de ejecución interna planificados.');
        }
        $sinEjecutor = $entregables->reject(fn (EntregableProyecto $e) => $this->cubiertoInternamente($e, $orden))->pluck('codigo');
        if ($sinEjecutor->isNotEmpty()) {
            return new RequisitoCierre('personal_interno', $etiqueta, EstadoRequisito::Pendiente,
                'Entregables internos sin ejecutor institucional con alcance vigente: '.$sinEjecutor->join(', ').'.');
        }

        return new RequisitoCierre('personal_interno', $etiqueta, EstadoRequisito::Cumplido,
            "Los {$entregables->count()} entregable(s) internos tienen un ejecutor institucional con alcance vigente (asignación M8.3 o responsable de la actividad M5 vinculada).");
    }

    /** ¿Tiene hoy el entregable un ejecutor válido de la parte que lo ejecuta? (mismo criterio que los requisitos). */
    public function cubierto(EntregableProyecto $entregable, Operacion $orden): bool
    {
        return $entregable->tipo_ejecucion === TipoEjecucion::Interna
            ? $this->cubiertoInternamente($entregable, $orden)
            : $entregable->asignaciones->where('activa', true)->contains(fn (AsignacionEjecutor $a) => $this->externaValida($a, $entregable));
    }

    private function cubiertoInternamente(EntregableProyecto $entregable, Operacion $orden): bool
    {
        $porAsignacion = $entregable->asignaciones->where('activa', true)->contains(fn (AsignacionEjecutor $a) => $a->tipo === TipoEjecucion::Interna
            && ValidarCoordinadorProyecto::apto($a->usuario, $orden));
        $actividad = $entregable->actividad;
        $porActividad = $actividad !== null && $actividad->estado !== EstadoActividad::Cancelada
            && (int) $actividad->operacion_id === $orden->id && ValidarCoordinadorProyecto::apto($actividad->responsable, $orden);

        return $porAsignacion || $porActividad;
    }

    /** @param  callable(): Collection  $contratos  contratos del proyecto con sus proveedores (solo se cargan si hacen falta) */
    private function contratos(callable $contratos, Collection $externos): RequisitoCierre
    {
        $etiqueta = 'Contratistas y contratos vigentes (M8.2)';
        $usados = $externos->flatMap(fn (EntregableProyecto $e) => $e->asignaciones->where('activa', true)->pluck('contrato'))->filter()->unique('id');
        if ($usados->isNotEmpty()) {
            $noAcreditados = $usados->reject(fn ($contrato) => $contrato->acreditado())->pluck('codigo');

            return $noAcreditados->isEmpty()
                ? new RequisitoCierre('contratos', $etiqueta, EstadoRequisito::Cumplido,
                    'Los contratos asignados están formalizados, documentados, vigentes y con partes activas. No equivale a aprobación jurídica o financiera.')
                : new RequisitoCierre('contratos', $etiqueta, EstadoRequisito::Pendiente,
                    'Contratos asignados sin acreditación documental vigente: '.$noAcreditados->join(', ').'.');
        }
        $acreditado = $contratos()->contains(fn ($contrato) => $contrato->acreditado());

        return new RequisitoCierre('contratos', $etiqueta, $acreditado ? EstadoRequisito::Cumplido : EstadoRequisito::Pendiente,
            $acreditado
                ? 'Existe contrato formalizado, documentado y vigente con partes activas. No equivale a aprobación jurídica o financiera.'
                : 'Falta un contrato formalizado y documentado, con partes activas y vigencia actual.');
    }

    private function externos(Collection $entregables): RequisitoCierre
    {
        $etiqueta = 'Ejecutores externos asignados (M8.3)';
        if ($entregables->isEmpty()) {
            return new RequisitoCierre('ejecutores_externos', $etiqueta, EstadoRequisito::NoVerificable,
                'Falta indicar qué actividades realizará el proveedor externo: no hay entregables de ejecución externa planificados (un contrato sin trabajo asignado no acredita ejecutores).');
        }
        $sinEjecutor = $entregables->reject(fn (EntregableProyecto $e) => $e->asignaciones->where('activa', true)->contains(fn (AsignacionEjecutor $a) => $this->externaValida($a, $e)))
            ->pluck('codigo');
        if ($sinEjecutor->isNotEmpty()) {
            return new RequisitoCierre('ejecutores_externos', $etiqueta, EstadoRequisito::Pendiente,
                'Entregables externos sin proveedor válido (activo, parte de un contrato acreditado del proyecto cuya vigencia cubra la participación): '
                .$sinEjecutor->join(', ').'.');
        }

        return new RequisitoCierre('ejecutores_externos', $etiqueta, EstadoRequisito::Cumplido,
            "Los {$entregables->count()} entregable(s) externos tienen proveedor asignado mediante contrato acreditado del proyecto.");
    }

    private function externaValida(AsignacionEjecutor $asignacion, EntregableProyecto $entregable): bool
    {
        $contrato = $asignacion->contrato;
        if ($asignacion->tipo !== TipoEjecucion::Externa || $contrato === null || $asignacion->proveedor === null
            || ! $asignacion->proveedor->activo || ! $contrato->proveedores->contains('id', $asignacion->proveedor_id)) {
            return false;
        }
        [$inicio, $fin] = GestionAsignaciones::periodo($entregable->hito, $entregable,
            $asignacion->getAttributes()['fecha_inicio'], $asignacion->getAttributes()['fecha_fin']);

        return $contrato->acreditado() && $contrato->cubre($inicio, $fin);
    }
}

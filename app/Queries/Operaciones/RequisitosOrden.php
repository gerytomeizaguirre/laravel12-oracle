<?php

namespace App\Queries\Operaciones;

use App\Actions\Recursos\BloquearReservas;
use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoReserva;
use App\Enums\EstadoTarea;
use App\Enums\TipoIntervencion;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Evidencia;
use App\Models\IntervencionMantenimiento;
use App\Models\Operacion;
use App\Models\RecepcionOrden;
use App\Models\Tarea;
use App\Support\Operaciones\RequisitoCierre;

/**
 * M5.4 (RF-043–045): resumen de ejecución, requisitos para solicitar la recepción técnica y requisitos del
 * cierre técnico de una orden. Las acciones vuelven a evaluarlos con la orden bloqueada.
 *
 * Requisitos de ejecución (para solicitar la recepción):
 * - al menos una actividad vigente y todas las vigentes completadas (las canceladas no cuentan);
 * - ninguna tarea pendiente en actividades vigentes;
 * - al menos una evidencia en cada actividad vigente cuya versión del catálogo la exige;
 * - autorización técnica vigente (M5.3), salvo órdenes iniciadas antes del control (SinControl);
 * - M6.3: en órdenes generadas por un plan preventivo, la intervención técnica válida.
 *
 * Cierre técnico (finalizar): además, la última recepción conforme sobre el mismo estado de ejecución, sin
 * reservas pendientes ni recursos en uso, e incidencias resueltas (M7). El cierre financiero (M10) es un
 * control distinto: se muestra, pero no forma parte del cierre técnico.
 */
class RequisitosOrden
{
    public function __construct(
        private AutorizacionOrden $autorizacion,
        private BloquearReservas $reservas,
        private ControlIncidenciasOrden $incidencias,
        private ControlFinancieroOrden $finanzas,
    ) {}

    /**
     * Conteos de ejecución sobre todas las actividades de la orden (no solo las visibles para quien consulta).
     *
     * @return array{actividades: array<string, int>, tareas: array<string, int>, evidencias: int, sin_evidencia: list<string>}
     */
    public function resumen(Operacion $operacion): array
    {
        $actividades = $operacion->actividades()->toBase()->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');
        $tareas = Tarea::query()->whereIn('actividad_id', $this->vigentes($operacion)->select('id'))->toBase()
            ->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');
        $conteo = fn ($coleccion, $estado) => (int) ($coleccion[$estado->value] ?? 0);

        return [
            'actividades' => [
                'vigentes' => $actividades->sum() - $conteo($actividades, EstadoActividad::Cancelada),
                'completadas' => $conteo($actividades, EstadoActividad::Completada),
                'en_ejecucion' => $conteo($actividades, EstadoActividad::EnEjecucion),
                'pendientes' => $conteo($actividades, EstadoActividad::Pendiente),
                'canceladas' => $conteo($actividades, EstadoActividad::Cancelada),
            ],
            'tareas' => [
                'vigentes' => $conteo($tareas, EstadoTarea::Pendiente) + $conteo($tareas, EstadoTarea::Completada),
                'completadas' => $conteo($tareas, EstadoTarea::Completada),
                'pendientes' => $conteo($tareas, EstadoTarea::Pendiente),
            ],
            'evidencias' => Evidencia::query()->whereIn('actividad_id', $this->vigentes($operacion)->select('id'))->count(),
            'sin_evidencia' => $this->sinEvidenciaExigida($operacion),
        ];
    }

    /**
     * Huella SHA-256 del estado de ejecución: actividades (estado y responsable), tareas (estado), evidencias y,
     * si existe, la revisión de la intervención técnica (M6.3).
     * Una recepción se decide y una conformidad vale solo mientras esta huella no cambie.
     */
    public function huellaEjecucion(Operacion $operacion): string
    {
        $ids = $operacion->actividades()->pluck('id');
        $datos = [
            'actividades' => $operacion->actividades()->orderBy('id')->get(['id', 'estado', 'responsable_id', 'version_catalogo_actividad_id'])
                ->map(fn (Actividad $a) => [(int) $a->id, $a->estado->value, (int) $a->responsable_id, $a->version_catalogo_actividad_id === null ? null : (int) $a->version_catalogo_actividad_id])->all(),
            'tareas' => Tarea::query()->whereIn('actividad_id', $ids)->orderBy('id')->get(['id', 'actividad_id', 'estado'])
                ->map(fn (Tarea $t) => [(int) $t->id, (int) $t->actividad_id, $t->estado->value])->all(),
            'evidencias' => Evidencia::query()->whereIn('actividad_id', $ids)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
        // M6.3: la revisión vigente de la intervención forma parte del trabajo certificado. Solo se añade si existe,
        // para que las huellas guardadas de órdenes sin intervención sigan siendo válidas.
        $intervencion = $operacion->intervencion()->first(['id', 'revision']);
        if ($intervencion !== null) {
            $datos['intervencion'] = [(int) $intervencion->id, (int) $intervencion->revision];
        }

        return hash('sha256', json_encode($datos, JSON_THROW_ON_ERROR));
    }

    /** Requisitos para solicitar la recepción técnica. @return list<RequisitoCierre> */
    public function ejecucion(Operacion $operacion): array
    {
        $resumen = $this->resumen($operacion);

        return array_values(array_filter([
            $this->actividades($resumen),
            $this->tareas($resumen),
            $this->evidencias($resumen),
            $this->autorizacionVigente($operacion),
            // M6.3/M6.4: solo órdenes generadas por un plan preventivo (M6.2) o por una necesidad correctiva (M6.4);
            // las órdenes generales de M5 no la exigen.
            $this->intervencionObligatoria($operacion),
        ]));
    }

    /**
     * M6.3/M6.4: una orden preventiva o correctiva necesita su intervención técnica válida antes de solicitar la
     * recepción (y, por tanto, para cerrarse): de la misma orden, del tipo de su origen (preventiva de su ocurrencia;
     * correctiva sin ocurrencia), del activo de la orden o de su alcance, con los datos técnicos obligatorios (en el
     * correctivo, también la falla detectada) y un responsable de ejecución que siga a cargo de una actividad vigente.
     * Tenerla registrada no declara la orden reparada: la conformidad la decide la recepción técnica (M5.4).
     */
    private function intervencionObligatoria(Operacion $operacion): ?RequisitoCierre
    {
        $ocurrencia = $operacion->ocurrenciaPreventiva()->first(['id', 'operacion_id']);
        $correctiva = $ocurrencia === null && $operacion->ordenCorrectiva()->exists();
        if ($ocurrencia === null && ! $correctiva) {
            return null;
        }
        $etiqueta = 'Intervención técnica registrada';
        $intervencion = IntervencionMantenimiento::query()->where('operacion_id', $operacion->id)->first();
        if ($intervencion === null) {
            return $this->pendiente('intervencion', $etiqueta, $correctiva
                ? 'requiere registrar la intervención técnica (falla detectada, diagnóstico, trabajo realizado, resultado y fechas reales): las órdenes de mantenimiento correctivo la exigen antes de la recepción.'
                : 'requiere registrar la intervención técnica (diagnóstico, trabajo realizado, resultado y fechas reales): las órdenes generadas por un plan preventivo la exigen antes de la recepción.');
        }

        $faltan = array_keys(array_filter([
            'falla detectada' => $correctiva && trim((string) $intervencion->falla_detectada) === '',
            'diagnóstico' => trim((string) $intervencion->diagnostico) === '',
            'trabajo realizado' => trim((string) $intervencion->trabajo_realizado) === '',
            'resultado' => $intervencion->resultado === null,
            'fechas reales' => $intervencion->inicio_real === null || $intervencion->fin_real === null || $intervencion->fin_real->lessThan($intervencion->inicio_real),
        ]));
        // Orden sin activo (proceso o subárea): la intervención puede no tener activo; si indica uno, debe existir y
        // pertenecer al proceso (y subárea, si la orden la fija). Nunca se inventa un activo.
        $activoFueraDeAlcance = $operacion->activo_id === null && $intervencion->activo_id !== null
            && ! Activo::query()->whereKey($intervencion->activo_id)->where('proceso_id', $operacion->proceso_id)
                ->when($operacion->subarea_id !== null, fn ($q) => $q->where('subarea_id', $operacion->subarea_id))->exists();
        $origenIncoherente = $correctiva
            ? $intervencion->ocurrencia_mantenimiento_id !== null || $intervencion->tipo !== TipoIntervencion::Correctiva
            : (int) $intervencion->ocurrencia_mantenimiento_id !== (int) $ocurrencia->id || $intervencion->tipo !== TipoIntervencion::Preventiva;
        $ejecutorVigente = $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)
            ->where('responsable_id', $intervencion->ejecutor_id)->exists();

        return match (true) {
            $operacion->activo_id !== null && (int) $intervencion->activo_id !== (int) $operacion->activo_id => $this->pendiente('intervencion', $etiqueta,
                'requiere corregir la intervención técnica: está asociada a otro activo y debe ser la del activo de la orden.'),
            $activoFueraDeAlcance => $this->pendiente('intervencion', $etiqueta,
                'requiere corregir la intervención técnica: su activo no pertenece al proceso y la subárea de la orden.'),
            $origenIncoherente => $this->pendiente('intervencion', $etiqueta, $correctiva
                ? 'requiere corregir la intervención técnica: debe ser correctiva y no corresponder a un plan preventivo.'
                : 'requiere corregir la intervención técnica: no corresponde a la ocurrencia preventiva de esta orden.'),
            $faltan !== [] => $this->pendiente('intervencion', $etiqueta, 'requiere completar la intervención técnica; faltan: '.implode(', ', $faltan).'.'),
            ! $ejecutorVigente => $this->pendiente('intervencion', $etiqueta,
                'requiere corregir la intervención técnica: su responsable de ejecución ya no es responsable de una actividad vigente.'),
            default => $this->cumplido('intervencion', $etiqueta, ($correctiva ? 'Intervención correctiva' : 'Intervención preventiva')." registrada (revisión {$intervencion->revision}). La conformidad la decide la recepción técnica."),
        };
    }

    /**
     * Requisitos del cierre técnico (finalizar). Con $bloquear, las reservas se leen con bloqueo dentro de la
     * transacción de cierre.
     *
     * @return list<RequisitoCierre>
     */
    public function cierreTecnico(Operacion $operacion, bool $bloquear = false): array
    {
        return [
            ...$this->ejecucion($operacion),
            $this->recepcionConforme($operacion),
            $this->recursos($operacion, $bloquear),
            $this->incidencias->requisito($operacion),
        ];
    }

    public function financiero(Operacion $operacion): RequisitoCierre
    {
        return $this->finanzas->requisito($operacion);
    }

    /** @param list<RequisitoCierre> $requisitos @return list<RequisitoCierre> */
    public static function incumplidos(array $requisitos): array
    {
        return array_values(array_filter($requisitos, fn (RequisitoCierre $r) => ! $r->cumplido()));
    }

    public function ultimaRecepcion(Operacion $operacion): ?RecepcionOrden
    {
        return $operacion->recepciones()->orderByDesc('numero')->first();
    }

    /**
     * Conformidad vigente: la última recepción es conforme, la orden sigue en revisión y el trabajo no cambió
     * desde la decisión (misma huella de ejecución).
     */
    public function conformidadVigente(Operacion $operacion, ?RecepcionOrden $ultima = null): bool
    {
        $ultima ??= $this->ultimaRecepcion($operacion);

        return $ultima?->estado === EstadoRecepcion::Conforme
            && $operacion->estado === EstadoOperacion::EnRevision
            && $ultima->huella_decision === $this->huellaEjecucion($operacion);
    }

    /** @param array{actividades: array<string, int>} $resumen */
    private function actividades(array $resumen): RequisitoCierre
    {
        $a = $resumen['actividades'];
        $sinCompletar = $a['pendientes'] + $a['en_ejecucion'];

        return match (true) {
            $a['vigentes'] === 0 => $this->pendiente('actividades', 'Actividades completadas',
                'requiere al menos una actividad no cancelada; la operación no tiene actividades vigentes.'),
            $sinCompletar > 0 => $this->pendiente('actividades', 'Actividades completadas', 'requiere completar todas sus actividades; '.$sinCompletar
                .($sinCompletar === 1 ? ' actividad sigue pendiente o en ejecución.' : ' actividades siguen pendientes o en ejecución.')),
            default => $this->cumplido('actividades', 'Actividades completadas', "{$a['completadas']} de {$a['vigentes']} actividades vigentes completadas."),
        };
    }

    /** @param array{tareas: array<string, int>} $resumen */
    private function tareas(array $resumen): RequisitoCierre
    {
        $t = $resumen['tareas'];

        return $t['pendientes'] > 0
            ? $this->pendiente('tareas', 'Tareas completadas', 'requiere completar o cancelar las tareas pendientes; '.$t['pendientes']
                .($t['pendientes'] === 1 ? ' tarea sigue pendiente.' : ' tareas siguen pendientes.'))
            : $this->cumplido('tareas', 'Tareas completadas', $t['vigentes'] === 0 ? 'Sin tareas registradas.' : "{$t['completadas']} de {$t['vigentes']} tareas completadas.");
    }

    /** @param array{sin_evidencia: list<string>} $resumen */
    private function evidencias(array $resumen): RequisitoCierre
    {
        $faltan = $resumen['sin_evidencia'];

        return $faltan === []
            ? $this->cumplido('evidencias', 'Evidencias exigidas', 'Las actividades cuyo catálogo exige evidencia la tienen registrada.')
            : $this->pendiente('evidencias', 'Evidencias exigidas', 'requiere registrar la evidencia que exige el catálogo en '
                .(count($faltan) === 1 ? 'la actividad ' : 'las actividades ').implode(', ', $faltan).'.');
    }

    private function autorizacionVigente(Operacion $operacion): RequisitoCierre
    {
        $impedimento = $this->autorizacion->impedimentoParaContinuar($operacion, null);

        return $impedimento === null
            ? $this->cumplido('autorizacion', 'Autorización técnica vigente', 'La autorización técnica corresponde al alcance actual (o la orden es anterior al control de autorizaciones).')
            : $this->pendiente('autorizacion', 'Autorización técnica vigente', 'requiere autorización técnica vigente: '.$impedimento);
    }

    private function recepcionConforme(Operacion $operacion): RequisitoCierre
    {
        $ultima = $this->ultimaRecepcion($operacion);
        $etiqueta = 'Recepción técnica conforme';
        if ($this->conformidadVigente($operacion, $ultima)) {
            return $this->cumplido('recepcion', $etiqueta, "Recepción n.º {$ultima->numero} declarada conforme por {$ultima->decisor?->name}.");
        }

        return $this->pendiente('recepcion', $etiqueta, match ($ultima?->estado) {
            null => 'requiere solicitar la recepción técnica y que un revisor autorizado la declare conforme.',
            EstadoRecepcion::Pendiente => "requiere que un revisor autorizado decida la recepción n.º {$ultima->numero}, que está pendiente.",
            EstadoRecepcion::Devuelta => "requiere corregir el trabajo y volver a solicitar la recepción: la n.º {$ultima->numero} fue devuelta.",
            EstadoRecepcion::Rechazada => "requiere una nueva recepción conforme: la n.º {$ultima->numero} fue rechazada. Devuelve la orden a ejecución o cancélala.",
            EstadoRecepcion::Conforme => 'requiere una nueva recepción: el trabajo cambió después de declararse conforme.',
            EstadoRecepcion::Anulada => 'requiere solicitar la recepción técnica.',
        });
    }

    /** M9 (recursos anteriores): sin reservas pendientes de entrega ni recursos en uso. */
    private function recursos(Operacion $operacion, bool $bloquear): RequisitoCierre
    {
        $estados = $bloquear
            ? $this->reservas->vigentes(fn () => $operacion->reservas())->pluck('estado')
            : $operacion->reservas()->vigentes()->get(['estado'])->pluck('estado');
        $pendientes = $estados->filter(fn (EstadoReserva $e) => $e === EstadoReserva::Reservada)->count();
        $enUso = $estados->filter(fn (EstadoReserva $e) => $e === EstadoReserva::EnUso)->count();
        $etiqueta = 'Recursos liberados';

        if ($pendientes === 0 && $enUso === 0) {
            return $this->cumplido('recursos', $etiqueta, 'No quedan reservas pendientes ni recursos en uso.');
        }

        return $this->pendiente('recursos', $etiqueta, 'requiere que no queden reservas pendientes ni recursos en uso; '.implode(' y ', array_filter([
            $pendientes > 0 ? $pendientes.($pendientes === 1 ? ' reserva sigue pendiente (cancélala si ya no se usará)' : ' reservas siguen pendientes (cancélalas si ya no se usarán)') : null,
            $enUso > 0 ? $enUso.($enUso === 1 ? ' recurso sigue en uso (libéralo)' : ' recursos siguen en uso (libéralos)') : null,
        ])).'.');
    }

    /** Códigos de actividades vigentes cuya versión del catálogo exige evidencia y no tienen ninguna. @return list<string> */
    private function sinEvidenciaExigida(Operacion $operacion): array
    {
        return $this->vigentes($operacion)
            ->whereHas('versionCatalogo', fn ($q) => $q->where('evidencia_requerida', true))
            ->whereDoesntHave('evidencias')->orderBy('id')->pluck('codigo')->all();
    }

    private function vigentes(Operacion $operacion)
    {
        return $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value);
    }

    private function cumplido(string $clave, string $etiqueta, string $detalle): RequisitoCierre
    {
        return new RequisitoCierre($clave, $etiqueta, EstadoRequisito::Cumplido, $detalle);
    }

    private function pendiente(string $clave, string $etiqueta, string $detalle): RequisitoCierre
    {
        return new RequisitoCierre($clave, $etiqueta, EstadoRequisito::Pendiente, $detalle);
    }
}

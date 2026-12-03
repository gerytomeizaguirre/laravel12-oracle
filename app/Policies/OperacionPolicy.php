<?php

namespace App\Policies;

use App\Enums\ActoDesignacion;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\FacultadEconomica;
use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\SolicitudAutorizacion;
use App\Models\User;
use App\Queries\Presupuestos\FacultadesEconomicas;
use App\Support\Presupuestos\DecisionesFinancieras;
use App\Support\RevisionAsesor;

/**
 * Matriz de ARQUITECTURA_SIGO.md con B-30 (D-02 §2.4, A-03): el Administrador consulta todas las órdenes y su historial,
 * pero no las crea, edita, cambia de estado ni solicita autorizaciones o recepciones por su rol; Supervisor crea, planifica y cierra
 * en sus áreas a cargo; Operador consulta las vinculadas a sus asignaciones; Auditor consulta solo procesos asignados.
 * M5.2: en órdenes con proceso, el Supervisor necesita además asignación vigente al proceso.
 */
class OperacionPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('operaciones.consultar');
    }

    /** Mismo criterio que Operacion::scopeVisiblePara: un ID ajeno nunca da acceso. */
    public function view(User $actor, Operacion $operacion): bool
    {
        return match ($actor->tienePermiso('operaciones.consultar') ? $actor->rolDefinido() : null) {
            Rol::Administrador => true,
            Rol::Auditor => $operacion->proceso_id !== null
                && $actor->tieneProcesoAsignado((int) $operacion->proceso_id),
            // M5.2: con proceso, además, asignación explícita vigente a ese proceso.
            Rol::Supervisor => ($actor->supervisaArea((int) $operacion->area_id) || (int) $operacion->supervisor_id === $actor->id)
                && $operacion->procesoAlAlcance($actor),
            // Operador: solo operaciones con actividades de las que es o fue responsable; nunca toda su área.
            Rol::Operador => $operacion->actividades()->where('responsable_id', $actor->id)->exists(),
            default => false,
        };
    }

    /** B-30: Supervisor con al menos un área activa a cargo (operaciones.gestionar ya no incluye al Administrador). */
    public function create(User $actor): bool
    {
        // Revisión del asesor: el Administrador crea la orden central de un proyecto (config/revision.php).
        return ($actor->tienePermiso('operaciones.gestionar') && $actor->rolDefinido() === Rol::Supervisor
            && $actor->areasSupervisadas()->where('areas.activo', true)->exists())
            || RevisionAsesor::administrador($actor, 'proyectos');
    }

    /** Edición ordinaria: solo estados no terminales y solo quien gestiona el área de la operación. */
    public function update(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal() && $this->gestiona($actor, $operacion);
    }

    public function cambiarEstado(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal() && ($this->gestiona($actor, $operacion) || $this->administraProyectoEnRevision($actor, $operacion));
    }

    /** M9.4: repetir la cancelación de una orden ya cancelada (sin efectos) solo para quien la gestiona. */
    public function confirmarCancelacion(User $actor, Operacion $operacion): bool
    {
        return $operacion->estado === EstadoOperacion::Cancelada
            && ($this->gestiona($actor, $operacion) || $this->administraProyectoEnRevision($actor, $operacion));
    }

    /** Revisión del asesor (config/revision.php): solo la orden central de un proyecto, nunca otras órdenes. */
    private function administraProyectoEnRevision(User $actor, Operacion $operacion): bool
    {
        return RevisionAsesor::administrador($actor, 'proyectos') && $operacion->proyecto()->exists();
    }

    /**
     * Bitácora de la operación: Administrador global y Auditor por proceso asignado (consulta); Supervisor en su alcance de
     * gestión. B-30 conserva la lectura del Administrador sin depender de la gestión que ya no tiene.
     */
    public function verHistorial(User $actor, Operacion $operacion): bool
    {
        return (in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true) && $this->view($actor, $operacion))
            || $this->gestiona($actor, $operacion);
    }

    /** M5.3: enviar a autorización (o reenviar) lo hace quien gestiona la orden; la acción revisa estado y planificación. */
    public function solicitarAutorizacion(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal() && $this->gestiona($actor, $operacion);
    }

    /**
     * M5.3: decidir una autorización técnica exige, todo a la vez (D-04 sigue pendiente; ninguna excepción definida):
     * - permiso operaciones.autorizar (solo Supervisor: ser Administrador no aprueba automáticamente);
     * - designación vigente como aprobador del área y seguir siendo su supervisor;
     * - acceso al proceso de la orden (M5.2);
     * - no ser el supervisor a cargo ni responsable de una actividad de la orden (no aprobar el propio trabajo).
     * La separación respecto del solicitante se comprueba en DecidirAutorizacion, que conoce la solicitud.
     */
    public function decidirAutorizacion(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal()
            && $actor->tienePermiso('operaciones.autorizar')
            && $actor->supervisaArea((int) $operacion->area_id)
            && $actor->esAprobadorDeArea((int) $operacion->area_id)
            && $operacion->procesoAlAlcance($actor)
            && (int) $operacion->supervisor_id !== $actor->id
            && ! $operacion->actividades()->where('responsable_id', $actor->id)->exists();
    }

    /** M5.4: solicitar la recepción técnica lo hace quien gestiona la orden en ejecución; la acción revisa los requisitos. */
    public function solicitarRecepcion(User $actor, Operacion $operacion): bool
    {
        return $operacion->estado === EstadoOperacion::EnEjecucion && $this->gestiona($actor, $operacion);
    }

    /**
     * M6.3 (regla provisional): registrar o corregir la intervención técnica de la orden. Solo durante la ejecución
     * (antes de pedir la recepción o tras una devolución) y solo el Operador activo responsable de una actividad
     * vigente de la orden, con acceso al proceso: quien ejecuta registra, el supervisor solicita la recepción y un
     * aprobador distinto la decide. Supervisor, Administrador y Auditor no registran (ningún privilegio automático).
     * La acción comprueba además la autorización técnica vigente con la orden bloqueada.
     */
    public function registrarIntervencion(User $actor, Operacion $operacion): bool
    {
        return $operacion->estado === EstadoOperacion::EnEjecucion && $this->participaEnIntervencion($actor, $operacion);
    }

    /** Participación en el trabajo sin depender del estado (la usa la petición para explicar en lugar de responder 403). */
    public function participaEnIntervencion(User $actor, Operacion $operacion): bool
    {
        return (bool) $actor->activo
            && $actor->rolDefinido() === Rol::Operador
            && $actor->tienePermiso('actividades.ejecutar')
            && $operacion->procesoAlAlcance($actor)
            && $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)->where('responsable_id', $actor->id)->exists();
    }

    /**
     * M5.4: declarar la conformidad (regla provisional; D-07 pendiente de ratificación institucional). Reutiliza la
     * designación de aprobadores técnicos de M5.3 con la misma separación de funciones:
     * - cuenta activa con permiso operaciones.autorizar (ser Administrador no concede la conformidad);
     * - aprobador designado vigente del área, que la sigue supervisando, y con acceso al proceso de la orden;
     * - no es el supervisor a cargo ni responsable de una actividad de la orden (no certifica su propio trabajo).
     * La separación respecto de quien solicitó la recepción se comprueba en DecidirRecepcion.
     */
    public function decidirRecepcion(User $actor, Operacion $operacion): bool
    {
        return $operacion->estado === EstadoOperacion::EnRevision && $this->revisarRecepcion($actor, $operacion);
    }

    /**
     * Facultad de revisor sobre la orden, sin depender de su estado: la usa la petición, para que quien llega tarde
     * a una recepción ya resuelta reciba una explicación en lugar de un 403. La acción exige además decidirRecepcion.
     */
    public function revisarRecepcion(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal()
            && (bool) $actor->activo
            && $actor->tienePermiso('operaciones.autorizar')
            && $actor->supervisaArea((int) $operacion->area_id)
            && $actor->esAprobadorDeArea((int) $operacion->area_id)
            && $operacion->procesoAlAlcance($actor)
            && (int) $operacion->supervisor_id !== $actor->id
            && ! $operacion->actividades()->where('responsable_id', $actor->id)->exists()
            // D-07: la incompatibilidad se conserva aunque cambien el ejecutor o la asignación de actividades.
            && ! $operacion->intervencion()->where(function ($consulta) use ($actor) {
                $consulta->where('ejecutor_id', $actor->id)
                    ->orWhere('registrada_por_id', $actor->id)
                    ->orWhere('actualizada_por_id', $actor->id)
                    ->orWhereHas('revisiones', fn ($revisiones) => $revisiones->where('autor_id', $actor->id)
                        ->orWhere('ejecutor_id', $actor->id));
            })->exists();
    }

    /**
     * M10.1 y D-04 §2.4 (D8, D9, D4): presupuesto de la orden (partidas, importes, versiones, estados, aprobaciones,
     * historial y totales presupuestarios). Además de quien ve el detalle económico: el Supervisor responsable (D9) y
     * el designado excepcional sobre cualquier acto pendiente de esa orden (D4). Ninguna de esas dos vías da listados
     * (finanzasVisiblesPara) ni facultades de gestión o aprobación.
     */
    public function verPresupuesto(User $actor, Operacion $operacion): bool
    {
        if (! $actor->tienePermiso('presupuestos.consultar')) {
            return false;
        }

        return $this->verDetalleEconomico($actor, $operacion)
            || $this->esSupervisorResponsable($actor, $operacion)
            || app(FacultadesEconomicas::class)->tieneExcepcionEnOrden($actor, $operacion, ActoDesignacion::cases());
    }

    /**
     * D-04 §2.4 (D8, D9, D4): expedientes económicos individuales de la orden (gastos, pagos, comprobantes, datos
     * bancarios, conciliación y compromisos contractuales). Administrador: sin detalle (B-23); Auditor: procesos
     * asignados; Supervisor: designación ordinaria vigente o excepción sobre un gasto o una solicitud de pago de esa
     * orden. La lectura D9 del Supervisor responsable no llega aquí.
     */
    public function verDetalleEconomico(User $actor, Operacion $operacion): bool
    {
        if (! $actor->tienePermiso('presupuestos.consultar')) {
            return false;
        }
        if ($actor->rolDefinido() === Rol::Auditor) {
            return $operacion->proceso_id !== null && $actor->tieneProcesoAsignado((int) $operacion->proceso_id);
        }
        if ($actor->rolDefinido() === Rol::Supervisor) {
            $facultades = app(FacultadesEconomicas::class);

            return $facultades->tiene($actor, $operacion, FacultadEconomica::Gestor, soloNoTerminal: false)
                || $facultades->tiene($actor, $operacion, FacultadEconomica::Aprobador, soloNoTerminal: false)
                || $facultades->tiene($actor, $operacion, FacultadEconomica::Conciliador, soloNoTerminal: false)
                || $facultades->tieneExcepcionEnOrden($actor, $operacion, [ActoDesignacion::ConfirmacionGasto, ActoDesignacion::SolicitudPago]);
        }

        return false;
    }

    /** D9 (§2.4.2): solo el Supervisor de `supervisor_id`, con la cuenta activa y asignación vigente al proceso de la orden. */
    private function esSupervisorResponsable(User $actor, Operacion $operacion): bool
    {
        return $actor->activo && $actor->rolDefinido() === Rol::Supervisor
            && (int) $operacion->supervisor_id === $actor->id
            && $operacion->proceso_id !== null && $actor->tieneProcesoAsignado((int) $operacion->proceso_id);
    }

    /**
     * M10.1: preparar, versionar y presentar el presupuesto. Orden no terminal; Administrador o Supervisor del área
     * con el proceso asignado. Decidirlo no forma parte de esta facultad: usa decidirAutorizacion (aprobador
     * designado, sin aprobar el propio trabajo) y DecidirAutorizacion impide decidir la solicitud propia.
     */
    public function gestionarPresupuesto(User $actor, Operacion $operacion): bool
    {
        if ($operacion->estado->terminal() || ! $actor->tienePermiso('presupuestos.gestionar')) {
            return false;
        }

        return app(FacultadesEconomicas::class)->tiene($actor, $operacion, FacultadEconomica::Gestor);
    }

    /**
     * La facultad económica no sustituye la separación de funciones de M5.3. Aprobador ordinario o excepcional (D4) de
     * una solicitud presupuestaria de esta orden; DecidirAutorizacion exige después la solicitud exacta (tieneParaActo).
     */
    public function decidirPresupuesto(User $actor, Operacion $operacion): bool
    {
        $facultades = app(FacultadesEconomicas::class);

        return ($facultades->tiene($actor, $operacion, FacultadEconomica::Aprobador)
                || $facultades->tieneExcepcionEnOrden($actor, $operacion, [ActoDesignacion::SolicitudPresupuestaria]))
            && (int) $operacion->supervisor_id !== $actor->id
            && ! $operacion->actividades()->where('responsable_id', $actor->id)->exists();
    }

    /**
     * Fase 6 (D4 con B-01): decidir una solicitud presupuestaria por la ruta HTTP. Conserva intacta la vía ordinaria
     * (decidirAutorizacion: aprobador del área) y añade solo al designado excepcional de esa solicitud concreta, con las
     * exclusiones de decidirPresupuesto. No modifica `aprobadores_area`. DecidirAutorizacion revalida con filas bloqueadas.
     */
    public function decidirSolicitudPresupuestaria(User $actor, Operacion $operacion, SolicitudAutorizacion $solicitud): bool
    {
        if ((int) $solicitud->operacion_id !== (int) $operacion->id) {
            return false;
        }

        return $this->decidirAutorizacion($actor, $operacion)
            || (app(FacultadesEconomicas::class)->excepcionDelActo($actor, $operacion, ActoDesignacion::SolicitudPresupuestaria, (int) $solicitud->id) !== null
                && $this->decidirPresupuesto($actor, $operacion));
    }

    /**
     * El revisor designado (ordinario o excepcional sobre un gasto de esta orden) confirma costos ajenos; el gasto y su
     * versión exactos y la identidad del registrador se verifican en GestionGastos con las filas bloqueadas.
     */
    public function confirmarGasto(User $actor, Operacion $operacion): bool
    {
        $facultades = app(FacultadesEconomicas::class);

        return $facultades->tiene($actor, $operacion, FacultadEconomica::Conciliador)
            || $facultades->tieneExcepcionEnOrden($actor, $operacion, [ActoDesignacion::ConfirmacionGasto]);
    }

    /** Aprobador ordinario o excepcional sobre una solicitud de pago de esta orden; TramitarSolicitudPago exige la exacta. */
    public function autorizarPago(User $actor, Operacion $operacion): bool
    {
        $facultades = app(FacultadesEconomicas::class);

        return $facultades->tiene($actor, $operacion, FacultadEconomica::Aprobador)
            || $facultades->tieneExcepcionEnOrden($actor, $operacion, [ActoDesignacion::SolicitudPago]);
    }

    /**
     * B-08 (D-05 §3.5, D-04 §2.1): confirmar el cierre financiero corresponde al revisor/conciliador con designación
     * ordinaria vigente (no hay excepción D4 para este acto). El Administrador y el aprobador técnico no la tienen por su
     * rol. GestionCierreFinanciero revalida con filas bloqueadas la facultad y las incompatibilidades (solicitante y
     * quien autorizó pagos de la orden, D-04 §5).
     */
    public function decidirCierreFinanciero(User $actor, Operacion $operacion): bool
    {
        return app(FacultadesEconomicas::class)->tiene($actor, $operacion, FacultadEconomica::Conciliador);
    }

    /**
     * D-08: autorizar la anulación de un gasto confirmado corresponde al revisor independiente con designación ordinaria
     * de conciliador (la misma facultad que confirma gastos; sin excepción D4, que es por acto). GestionGastos excluye con
     * filas bloqueadas al solicitante y a quienes registraron, editaron o adjuntaron comprobantes del gasto.
     */
    public function autorizarAnulacionGasto(User $actor, Operacion $operacion): bool
    {
        return app(FacultadesEconomicas::class)->tiene($actor, $operacion, FacultadEconomica::Conciliador);
    }

    /**
     * D-14: autorizar la liberación o cancelación de un compromiso corresponde al aprobador económico con designación
     * ordinaria vigente (D-05 §3.2: «con justificación y autorización»). GestionCierreCompromiso excluye al solicitante.
     */
    public function autorizarCierreCompromiso(User $actor, Operacion $operacion): bool
    {
        return app(FacultadesEconomicas::class)->tiene($actor, $operacion, FacultadEconomica::Aprobador);
    }

    /**
     * B-06 (D-01, D-05): autorizar la anulación acreditada o el reintegro de un pago registrado corresponde al aprobador
     * económico con designación ordinaria vigente; las excepciones de otros actos no la conceden. GestionCorreccionesPago
     * excluye al solicitante, a quien preparó, editó o registró el pago y, en la anulación, a quien autorizó su pago.
     */
    public function autorizarCorreccionPago(User $actor, Operacion $operacion): bool
    {
        return app(FacultadesEconomicas::class)->tiene($actor, $operacion, FacultadEconomica::Aprobador);
    }

    /**
     * D-24: preparar el cierre de cancelación de una orden cancelada con registros económicos. Mismo gestor económico
     * que prepara el cierre ordinario, admitido en la orden terminal solo para este acto.
     */
    public function prepararCierreCancelacion(User $actor, Operacion $operacion): bool
    {
        return $operacion->estado === EstadoOperacion::Cancelada && $actor->tienePermiso('presupuestos.gestionar')
            && app(FacultadesEconomicas::class)->tiene($actor, $operacion, FacultadEconomica::Gestor, soloNoTerminal: false);
    }

    /** D-24: confirmar o devolver el cierre de cancelación: conciliador con designación ordinaria vigente. */
    public function decidirCierreCancelacion(User $actor, Operacion $operacion): bool
    {
        return $operacion->estado === EstadoOperacion::Cancelada
            && app(FacultadesEconomicas::class)->tiene($actor, $operacion, FacultadEconomica::Conciliador, soloNoTerminal: false);
    }

    /**
     * D-22/D-23: solicitar un ajuste posterior al cierre de una orden terminal. Bloqueado mientras D-23 no esté
     * ratificada (DecisionesFinancieras::facultadAjustePoscierre() === null).
     */
    public function solicitarAjustePoscierre(User $actor, Operacion $operacion): bool
    {
        return $operacion->estado->terminal() && DecisionesFinancieras::facultadAjustePoscierre() !== null
            && $actor->tienePermiso('presupuestos.gestionar')
            && app(FacultadesEconomicas::class)->tiene($actor, $operacion, FacultadEconomica::Gestor, soloNoTerminal: false);
    }

    /**
     * D-23: autorizar o denegar el ajuste corresponde a la facultad que se ratifique (ninguna mientras esté pendiente).
     * No basta ser Supervisor: se exige designación ordinaria vigente de esa facultad. GestionAjustesPoscierre excluye
     * con filas bloqueadas al solicitante y a los participantes del registro ajustado y del cierre certificado.
     */
    public function autorizarAjustePoscierre(User $actor, Operacion $operacion): bool
    {
        $facultad = DecisionesFinancieras::facultadAjustePoscierre();

        return $facultad !== null && $operacion->estado->terminal()
            && app(FacultadesEconomicas::class)->tiene($actor, $operacion, $facultad, soloNoTerminal: false);
    }

    /**
     * D-22: ejecutar en una orden terminal el acto de B-05/B-06 habilitado por un ajuste autorizado. Equivale a la
     * habilidad ordinaria del acto, con la misma facultad, admitida en la orden terminal. Sin D-23 ratificada, nunca.
     * BloquearPresupuesto exige además el ajuste autorizado para ese acto y registro exactos.
     */
    public function actuarPoscierre(User $actor, Operacion $operacion, string $habilidad): bool
    {
        $facultad = match ($habilidad) {
            'gestionarPresupuesto' => $actor->tienePermiso('presupuestos.gestionar') ? FacultadEconomica::Gestor : null,
            'autorizarCorreccionPago' => FacultadEconomica::Aprobador,
            'autorizarAnulacionGasto' => FacultadEconomica::Conciliador,
            default => null,
        };

        return $facultad !== null && $operacion->estado->terminal() && DecisionesFinancieras::facultadAjustePoscierre() !== null
            && app(FacultadesEconomicas::class)->tiene($actor, $operacion, $facultad, soloNoTerminal: false);
    }

    /** B-30: gestión operativa de la orden, solo del Supervisor del área con acceso al proceso; nunca del Administrador. */
    private function gestiona(User $actor, Operacion $operacion): bool
    {
        return match ($actor->tienePermiso('operaciones.gestionar') ? $actor->rolDefinido() : null) {
            Rol::Supervisor => $actor->supervisaArea((int) $operacion->area_id) && $operacion->procesoAlAlcance($actor),
            default => false,
        };
    }
}

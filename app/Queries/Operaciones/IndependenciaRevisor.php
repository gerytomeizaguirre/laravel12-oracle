<?php

namespace App\Queries\Operaciones;

use App\Enums\EstadoActividad;
use App\Enums\EstadoTarea;
use App\Models\Operacion;
use App\Models\RecepcionOrden;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * B-11 (D-07 §4 y §4.4.5): independencia del revisor técnico de M5.4 respecto del trabajo sometido a revisión.
 *
 * Participan en el trabajo, aunque después cambien los responsables (la historia se reconstruye con los registros
 * propios de la orden y con la bitácora existente, no con la asignación actual):
 * - supervisores: el supervisor a cargo y los anteriores (bitácora de la orden y copias de las solicitudes de autorización);
 * - ejecutores: responsables actuales y anteriores de actividades, quienes las iniciaron o completaron, completaron
 *   tareas, registraron seguimientos o evidencias, y quienes ejecutaron, registraron o corrigieron la intervención (M6.3);
 * - preparadores: quienes crearon las actividades o tareas de la orden y quienes solicitaron cualquiera de sus recepciones.
 *
 * El rol (incluido Administrador) no exime de la regla. Las designaciones excepcionales económicas (D-04) no se usan aquí:
 * la recepción solo la decide un aprobador técnico del área (OperacionPolicy::revisarRecepcion).
 */
class IndependenciaRevisor
{
    /** @return array{supervisores: list<int>, ejecutores: list<int>, preparadores: list<int>} */
    public function participantes(Operacion $operacion): array
    {
        $actividades = DB::table('actividades')->where('operacion_id', $operacion->id)->get(['id', 'responsable_id', 'creado_por_id']);
        $idsActividades = $actividades->pluck('id')->all();

        $supervisores = [$operacion->supervisor_id];
        $ejecutores = $actividades->pluck('responsable_id')->all();
        $preparadores = $actividades->pluck('creado_por_id')->all();

        foreach ($this->valoresAuditados('operacion', [$operacion->id], 'supervisor_id') as $id) {
            $supervisores[] = $id;
        }
        foreach ($this->valoresAuditados('actividad', $idsActividades, 'responsable_id') as $id) {
            $ejecutores[] = $id;
        }
        foreach (DB::table('solicitudes_autorizacion')->where('operacion_id', $operacion->id)->pluck('alcance') as $json) {
            $alcance = json_decode((string) $json, true);
            $supervisores[] = $alcance['orden']['supervisor_id'] ?? null;
            foreach ((array) ($alcance['actividades'] ?? []) as $actividad) {
                $ejecutores[] = $actividad['responsable_id'] ?? null;
            }
        }

        if ($idsActividades !== []) {
            $ejecutores = array_merge($ejecutores,
                DB::table('actividad_transiciones')->whereIn('actividad_id', $idsActividades)
                    ->whereIn('estado_nuevo', [EstadoActividad::EnEjecucion->value, EstadoActividad::Completada->value])->pluck('user_id')->all(),
                DB::table('tareas')->whereIn('actividad_id', $idsActividades)->where('estado', EstadoTarea::Completada->value)->pluck('cerrada_por_id')->all(),
                DB::table('actividad_notas')->whereIn('actividad_id', $idsActividades)->pluck('user_id')->all(),
                DB::table('evidencias')->whereIn('actividad_id', $idsActividades)->pluck('user_id')->all());
            $preparadores = array_merge($preparadores,
                DB::table('tareas')->whereIn('actividad_id', $idsActividades)->pluck('creado_por_id')->all());
        }

        $intervencion = DB::table('intervenciones_mantenimiento')->where('operacion_id', $operacion->id)
            ->first(['id', 'ejecutor_id', 'registrada_por_id', 'actualizada_por_id']);
        if ($intervencion !== null) {
            array_push($ejecutores, $intervencion->ejecutor_id, $intervencion->registrada_por_id, $intervencion->actualizada_por_id);
            foreach (DB::table('revisiones_intervencion')->where('intervencion_mantenimiento_id', $intervencion->id)->get(['autor_id', 'ejecutor_id']) as $revision) {
                array_push($ejecutores, $revision->autor_id, $revision->ejecutor_id);
            }
        }

        $preparadores = array_merge($preparadores,
            DB::table('recepciones_orden')->where('operacion_id', $operacion->id)->pluck('solicitada_por_id')->all());

        return ['supervisores' => self::ids($supervisores), 'ejecutores' => self::ids($ejecutores), 'preparadores' => self::ids($preparadores)];
    }

    /** Motivo por el que la cuenta no puede revisar el trabajo de la orden, o null si es independiente. */
    public function impedimento(User $actor, Operacion $operacion, ?RecepcionOrden $recepcion = null, ?array $participantes = null): ?string
    {
        $id = (int) $actor->id;
        if ($recepcion !== null && (int) $recepcion->solicitada_por_id === $id) {
            return 'No puedes decidir una recepción que solicitaste tú: debe resolverla otro revisor autorizado.';
        }
        $participantes ??= $this->participantes($operacion);
        if (in_array($id, $participantes['supervisores'], true)) {
            return 'Supervisaste esta orden (ahora o antes): la recepción debe decidirla un revisor independiente.';
        }
        if (in_array($id, $participantes['ejecutores'], true)) {
            return 'Ejecutaste o registraste trabajo de esta orden: no puedes revisar tu propio trabajo.';
        }
        if (in_array($id, $participantes['preparadores'], true)) {
            return 'Preparaste el trabajo de esta orden o solicitaste una de sus recepciones: no puedes revisarlo.';
        }

        return null;
    }

    /** Copia que se guarda con la decisión: identifica el trabajo revisado y al revisor sin depender de cambios posteriores. */
    public function registro(Operacion $operacion, RecepcionOrden $recepcion, User $revisor, array $participantes): array
    {
        return [
            'regla' => 'D-07 §4 (provisional, pendiente de ratificación institucional)',
            'revisor_id' => (int) $revisor->id,
            'solicitante_id' => (int) $recepcion->solicitada_por_id,
            'supervisor_a_cargo_id' => $operacion->supervisor_id === null ? null : (int) $operacion->supervisor_id,
            'supervisores' => $participantes['supervisores'],
            'ejecutores' => $participantes['ejecutores'],
            'preparadores' => $participantes['preparadores'],
            'huella_revisada' => $recepcion->huella,
        ];
    }

    /** @return list<int> valores anteriores y nuevos de un identificador auditado de las entidades indicadas */
    private function valoresAuditados(string $tipo, array $ids, string $campo): array
    {
        if ($ids === []) {
            return [];
        }
        $valores = [];
        foreach (DB::table('eventos_auditoria')->where('entidad_tipo', $tipo)->whereIn('entidad_id', $ids)
            ->whereNotNull('valores')->where('valores', 'like', '%"'.$campo.'"%')->pluck('valores') as $json) {
            $cambio = json_decode((string) $json, true)[$campo] ?? null;
            if (is_array($cambio)) {
                $valores[] = $cambio['antes'] ?? null;
                $valores[] = $cambio['despues'] ?? null;
            }
        }

        return array_values(array_filter($valores, fn ($v) => $v !== null));
    }

    /** @return list<int> */
    private static function ids(array $valores): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($valores, fn ($v) => $v !== null && (int) $v > 0))));
        sort($ids);

        return $ids;
    }
}

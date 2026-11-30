<?php

namespace App\Actions\Medicion;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoCicloMantenimiento;
use App\Enums\EstadoLectura;
use App\Models\CicloMantenimiento;
use App\Models\LecturaMedidor;
use App\Models\Medidor;
use App\Models\PlanMantenimiento;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * D-03 §2.4: revisión independiente de una lectura pendiente. Valida o rechaza un Supervisor del proceso distinto
 * de quien la registró, con motivo. Al validar se revalida la coherencia con las lecturas válidas actuales; la decisión
 * se escribe de forma condicional (una sola vez). Validar activa sus efectos y, si era la lectura de una intervención
 * conforme, abre el ciclo que esperaba esa referencia. Rechazar nunca borra la lectura.
 *
 * CR-1 (D4-6): el revisor también puede DEVOLVER la lectura para corrección. La original se conserva con el revisor, la
 * fecha y el motivo; no produce efectos; su autor recibe un aviso interno y la corrección vinculada hereda la obligación
 * de revisión independiente (RegistrarLectura::insertar). Tampoco revisa el autor de la lectura que se corrige.
 */
class RevisarLectura
{
    public function __construct(
        private CoherenciaLectura $coherencia,
        private RegistrarAuditoria $auditoria,
        private ProcesarEfectosLectura $efectos,
        private NotificarEvento $avisos,
    ) {}

    public function ejecutar(User $actor, LecturaMedidor $lectura, string $decision, string $motivo): LecturaMedidor
    {
        if (! in_array($decision, ['validar', 'rechazar', 'devolver'], true)) {
            throw ValidationException::withMessages(['decision' => 'Elige validar, rechazar o devolver para corrección.']);
        }
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo de la decisión (al menos 5 caracteres).']);
        }

        $lectura = DB::transaction(function () use ($actor, $lectura, $decision, $motivo) {
            $medidor = Medidor::query()->with(['variable', 'activoMedido'])->lockForUpdate()->findOrFail($lectura->medidor_id);
            $lectura = LecturaMedidor::query()->lockForUpdate()->findOrFail($lectura->id);
            $autorOriginal = $lectura->corrige_lectura_id ? (int) LecturaMedidor::query()->whereKey($lectura->corrige_lectura_id)->value('registrado_por_id') : null;
            if ((int) $lectura->registrado_por_id === $actor->id || $autorOriginal === $actor->id) {
                throw ValidationException::withMessages(['decision' => 'No puedes revisar una lectura que registraste tú: debe revisarla otro Supervisor del proceso.']);
            }
            Gate::forUser($actor)->authorize('revisar', $lectura);
            $nuevo = match ($decision) {
                'validar' => EstadoLectura::Valida,
                'devolver' => EstadoLectura::Devuelta,
                default => EstadoLectura::Rechazada,
            };
            if ($nuevo === EstadoLectura::Valida) {
                // La coherencia se revalida contra el estado actual; el atraso ya queda revisado.
                $this->coherencia->evaluar($medidor, (string) $lectura->valor, CarbonImmutable::instance($lectura->medido_at),
                    CarbonImmutable::instance($lectura->medido_at), $lectura->id);
            }
            $afectadas = LecturaMedidor::query()->whereKey($lectura->id)->where('estado', EstadoLectura::EnRevision->value)
                ->update(['estado' => $nuevo->value, 'revisada_por_id' => $actor->id, 'revisada_at' => now(), 'motivo_decision' => $motivo, 'updated_at' => now()]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['decision' => 'La lectura ya fue revisada por otra persona. Actualiza la página.']);
            }
            $lectura->refresh();
            $this->auditoria->registrarMedicion($nuevo === EstadoLectura::Devuelta ? 'lectura_medidor.devuelta' : 'lectura_medidor.revisada',
                'lectura_medidor', $lectura->id, $actor, ['estado', 'revision'], [
                    'lectura_id' => $lectura->id, 'medidor_id' => $medidor->id, 'motivo_decision' => $motivo,
                    'estado' => ['antes' => EstadoLectura::EnRevision->value, 'despues' => $nuevo->value],
                ]);
            if ($nuevo === EstadoLectura::Devuelta) {
                $this->avisos->despuesDelCommit('lectura.devuelta', 'lectura_medidor', $lectura->id, 'devuelta', [(int) $lectura->registrado_por_id], $actor,
                    'Lectura devuelta para corrección', "Tu lectura de {$medidor->variable->nombre} del activo {$medidor->activoMedido->codigo} fue devuelta para corrección.");
            }
            if ($nuevo === EstadoLectura::Valida) {
                $this->abrirCiclosPendientes($lectura, $actor);
            }

            return $lectura;
        });
        $this->efectos->despuesDelCommit($lectura);

        return $lectura;
    }

    private function abrirCiclosPendientes(LecturaMedidor $lectura, User $actor): void
    {
        $ciclos = CicloMantenimiento::query()->where('lectura_referencia_id', $lectura->id)
            ->where('estado', EstadoCicloMantenimiento::PendienteReferencia->value)->lockForUpdate()->get();
        foreach ($ciclos as $ciclo) {
            CicloMantenimiento::query()->whereKey($ciclo->id)->where('estado', EstadoCicloMantenimiento::PendienteReferencia->value)
                ->update(['estado' => EstadoCicloMantenimiento::Abierto->value, 'referencia_equivalente' => $lectura->getAttributes()['valor_equivalente'],
                    'aprobada_por_id' => $actor->id, 'aprobada_at' => now(), 'updated_at' => now()]);
            $plan = PlanMantenimiento::query()->find($ciclo->plan_mantenimiento_id);
            $this->auditoria->registrarPlan('plan_mantenimiento.referencia_validada', $plan, $actor, ['ciclo', 'referencia'], [
                'ciclo_id' => $ciclo->id, 'ciclo_numero' => $ciclo->numero, 'estado_ciclo' => EstadoCicloMantenimiento::Abierto->value, 'lectura_id' => $lectura->id,
            ]);
        }
    }
}

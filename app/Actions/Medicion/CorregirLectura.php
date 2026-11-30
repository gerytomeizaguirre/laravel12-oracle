<?php

namespace App\Actions\Medicion;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoLectura;
use App\Enums\OrigenLectura;
use App\Models\AlertaCondicion;
use App\Models\CicloMantenimiento;
use App\Models\LecturaMedidor;
use App\Models\Medidor;
use App\Models\OcurrenciaMantenimiento;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * D-03 §2.4: corrección auditable. El Supervisor del proceso registra una lectura NUEVA que sustituye a la original;
 * la original pasa a «corregida» con el motivo y se conserva intacta. La nueva se evalúa como cualquier lectura (puede
 * quedar en revisión, y entonces la revisa otro Supervisor). No se corrige una lectura que ya produjo efectos
 * trazables: referencia de un ciclo, hito de una ocurrencia o alerta de condición.
 *
 * CR-1 (D4-6): solo se corrige una lectura válida o devuelta por el revisor; una pendiente de revisión independiente no
 * se retira de la bandeja corrigiéndola. La original conserva intacta su decisión de revisión (revisor, fecha y motivo);
 * el motivo de la corrección queda en la lectura nueva. Si la original exigía revisión independiente, la corrección la
 * hereda aunque cambie la fecha. La actualización condicional y la UNIQUE de corrige_lectura_id impiden duplicarla.
 */
class CorregirLectura
{
    public function __construct(
        private RegistrarLectura $registrar,
        private RegistrarAuditoria $auditoria,
        private ProcesarEfectosLectura $efectos,
    ) {}

    public function ejecutar(User $actor, LecturaMedidor $original, array $datos): LecturaMedidor
    {
        $motivo = trim((string) ($datos['motivo'] ?? ''));
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo de la corrección (al menos 5 caracteres).']);
        }

        $nueva = DB::transaction(function () use ($actor, $original, $datos, $motivo) {
            $medidor = Medidor::query()->with(['variable', 'activoMedido.proceso'])->lockForUpdate()->findOrFail($original->medidor_id);
            $original = LecturaMedidor::query()->lockForUpdate()->findOrFail($original->id);
            Gate::forUser($actor)->authorize('corregir', $original);
            $usada = CicloMantenimiento::query()->where('lectura_referencia_id', $original->id)->exists()
                || OcurrenciaMantenimiento::query()->where('lectura_medidor_id', $original->id)->exists()
                || AlertaCondicion::query()->where('lectura_medidor_id', $original->id)->orWhere('ultima_lectura_id', $original->id)->exists();
            if ($usada) {
                throw ValidationException::withMessages(['valor' => 'La lectura ya es referencia de un ciclo, hito de una ocurrencia o parte de una alerta: no se corrige, para conservar la trazabilidad. Registra una lectura nueva o, si es una referencia, aprueba otra en el plan.']);
            }
            $afectadas = LecturaMedidor::query()->whereKey($original->id)
                ->whereIn('estado', [EstadoLectura::Valida->value, EstadoLectura::Devuelta->value])
                ->update(['estado' => EstadoLectura::Corregida->value, 'updated_at' => now()]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['valor' => 'La lectura cambió mientras la corregías. Actualiza la página.']);
            }
            $nueva = $this->registrar->insertar($actor, $medidor, $datos['valor'] ?? null, $datos['medido_at'] ?? null, OrigenLectura::Correccion,
                $original->operacion_id, null, isset($datos['observaciones']) && trim((string) $datos['observaciones']) !== '' ? trim((string) $datos['observaciones']) : null,
                corrige: $original->id, motivoCorreccion: $motivo, motivosHeredados: $this->obligacionHeredada($original));
            $this->auditoria->registrarMedicion('lectura_medidor.corregida', 'lectura_medidor', $original->id, $actor, ['estado', 'correccion'], [
                'lectura_id' => $nueva->id, 'corrige_lectura_id' => $original->id, 'medidor_id' => $medidor->id, 'motivo_correccion' => $motivo,
                'estado' => ['antes' => $original->estado->value, 'despues' => EstadoLectura::Corregida->value],
            ]);

            return $nueva;
        });
        $this->efectos->despuesDelCommit($nueva);

        return $nueva;
    }

    /**
     * @return list<string> Motivos que hereda la corrección: la original exigía revisión independiente si fue devuelta o
     *                      si nació con motivos de revisión (aunque después se validara). El atraso se conserva expresamente.
     */
    private function obligacionHeredada(LecturaMedidor $original): array
    {
        $motivos = $original->motivos_revision ?? [];
        if ($original->estado !== EstadoLectura::Devuelta && $motivos === []) {
            return [];
        }

        return in_array('atraso', $motivos, true) ? ['revision_heredada', 'atraso'] : ['revision_heredada'];
    }
}

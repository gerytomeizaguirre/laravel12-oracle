<?php

namespace App\Actions\Medicion;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoLectura;
use App\Enums\OrigenLectura;
use App\Models\CicloMantenimiento;
use App\Models\Medidor;
use App\Models\PlanMantenimiento;
use App\Models\User;
use App\Support\Medicion\Medida;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * D-03 §2.1: sustitución o reinicio de un medidor de uso acumulado, como evento formal del Supervisor del proceso:
 * 1. lectura final válida del medidor anterior (sin regresión);
 * 2. medidor nuevo con base = (lectura inicial del nuevo, uso equivalente al retirar el anterior);
 * 3. lectura inicial del nuevo, con el mismo uso equivalente: el uso acumulado continúa sin salto ni reinicio;
 * 4. el anterior queda retirado y los planes y ciclos vigentes pasan al nuevo con la misma referencia equivalente.
 * Todo en una transacción; nada se borra.
 */
class SustituirMedidor
{
    public function __construct(
        private RegistrarLectura $lecturas,
        private RegistrarAuditoria $auditoria,
        private ProcesarEfectosLectura $efectos,
    ) {}

    public function ejecutar(User $actor, Medidor $anterior, array $datos): Medidor
    {
        $motivo = trim((string) ($datos['motivo'] ?? ''));
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo de la sustitución o reinicio (al menos 5 caracteres).']);
        }

        [$nuevo, $inicial] = DB::transaction(function () use ($actor, $anterior, $datos, $motivo) {
            $anterior = Medidor::query()->with(['variable', 'activoMedido.proceso'])->lockForUpdate()->findOrFail($anterior->id);
            Gate::forUser($actor)->authorize('sustituir', $anterior);
            if (! $anterior->esUso()) {
                throw ValidationException::withMessages(['lectura_final' => 'Solo los medidores de uso acumulado se sustituyen con continuidad de uso. Un medidor de condición se retira y se crea otro.']);
            }
            $final = $this->lecturas->insertar($actor, $anterior, $datos['lectura_final'] ?? null, $datos['medido_final_at'] ?? null,
                OrigenLectura::SustitucionFinal, null, null, $motivo);
            if ($final->estado !== EstadoLectura::Valida) {
                throw ValidationException::withMessages(['lectura_final' => 'La lectura final no es coherente con el historial ('.implode(' ', $final->textosMotivos()).') Revísala antes de sustituir el medidor.']);
            }
            $inicialValor = Medida::valor($datos['lectura_inicial'] ?? null, false);
            if ($inicialValor === null) {
                throw ValidationException::withMessages(['lectura_inicial' => 'Indica la lectura inicial del medidor nuevo (cero o positiva).']);
            }
            $instalado = Medida::instante($datos['instalado_at'] ?? null);
            if ($instalado === null || $instalado->lessThan($final->medido_at)) {
                throw ValidationException::withMessages(['instalado_at' => 'La instalación del medidor nuevo debe ser posterior o igual a la lectura final del anterior.']);
            }
            $acumulado = (string) $final->valor_equivalente;
            Medidor::query()->whereKey($anterior->id)->update(['activo' => false, 'retirado_at' => now(), 'retirado_por_id' => $actor->id, 'updated_at' => now()]);
            $nuevo = (new Medidor)->forceFill([
                'activo_id' => $anterior->activo_id, 'variable_medicion_id' => $anterior->variable_medicion_id,
                'nombre' => trim((string) ($datos['nombre'] ?? '')) ?: $anterior->nombre, 'activo' => true, 'instalado_at' => $instalado,
                'reemplaza_medidor_id' => $anterior->id, 'base_valor' => $inicialValor, 'base_acumulado' => $acumulado, 'creado_por_id' => $actor->id,
            ]);
            $nuevo->save();
            $nuevo->load(['variable', 'activoMedido.proceso']);
            $inicial = $this->lecturas->insertar($actor, $nuevo, $inicialValor, null, OrigenLectura::SustitucionInicial, null, null, $motivo,
                medidoUtc: $instalado);
            $planes = PlanMantenimiento::query()->where('medidor_id', $anterior->id)->lockForUpdate()->pluck('id');
            PlanMantenimiento::query()->whereKey($planes)->update(['medidor_id' => $nuevo->id, 'updated_at' => now()]);
            CicloMantenimiento::query()->where('medidor_id', $anterior->id)->whereNotNull('abierto_plan_id')->update(['medidor_id' => $nuevo->id, 'updated_at' => now()]);
            foreach (PlanMantenimiento::query()->whereKey($planes)->get() as $plan) {
                $this->auditoria->registrarPlan('plan_mantenimiento.medidor_sustituido', $plan, $actor, ['medidor_id'], ['medidor_id' => ['antes' => $anterior->id, 'despues' => $nuevo->id]]);
            }
            $this->auditoria->registrarMedicion('medidor.sustituido', 'medidor', $anterior->id, $actor, ['activo', 'sustitucion'], [
                'medidor_anterior_id' => $anterior->id, 'medidor_nuevo_id' => $nuevo->id, 'lectura_final_id' => $final->id, 'lectura_inicial_id' => $inicial->id,
                'base_valor' => $inicialValor, 'base_acumulado' => $acumulado, 'planes_trasladados' => $planes->count(), 'activo' => ['antes' => true, 'despues' => false],
            ]);

            return [$nuevo, $inicial];
        });
        $this->efectos->despuesDelCommit($inicial);

        return $nuevo;
    }
}

<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\TipoEjecucion;
use App\Models\AsignacionEjecutor;
use App\Models\Contrato;
use App\Models\EntregableProyecto;
use App\Models\HitoProyecto;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M8.3: asignación trazable de ejecutores a un entregable vigente, con el proyecto en borrador (planificar).
 *
 * - Interna: usuario activo, Supervisor u Operador, con acceso vigente al proceso y del área de la orden (misma regla
 *   que el coordinador). Nunca un proveedor.
 * - Externa: proveedor activo, parte (contrato_partes) de un contrato del mismo proyecto que no esté terminado ni
 *   cancelado, con vigencia que cubra la participación. Nunca un usuario. No se inventan personas externas.
 * - El tipo debe coincidir con la parte que ejecuta el entregable; el mismo ejecutor no se repite en un entregable
 *   (clave_activa única). Las filas no se editan: se retiran con motivo y se registra otra.
 * - La participación es [inicio, fin] explícitos o, si faltan, [inicio del hito, fecha comprometida], siempre dentro del hito.
 */
class GestionAsignaciones
{
    public function __construct(private RegistrarCambioCronograma $cambios, private RegistrarEnvioUnico $envio) {}

    public function asignar(User $actor, EntregableProyecto $entregable, array $datos): AsignacionEjecutor
    {
        $asignacion = $this->envio->ejecutar(AsignacionEjecutor::class, $actor, $datos['token_envio'], fn () => DB::transaction(function () use ($actor, $entregable, $datos) {
            $proyecto = $this->cambios->bloquear($actor, $entregable->proyecto_id);
            $entregable = EntregableProyecto::query()->where('proyecto_id', $proyecto->id)->lockForUpdate()->findOrFail($entregable->id);
            $hito = HitoProyecto::query()->where('proyecto_id', $proyecto->id)->findOrFail($entregable->hito_id);
            if (! $entregable->vigente() || ! $hito->vigente()) {
                throw ValidationException::withMessages(['entregable' => 'El entregable o su hito están retirados: no admiten asignaciones.']);
            }
            $tipo = TipoEjecucion::from($datos['tipo']);
            if ($tipo !== $entregable->tipo_ejecucion) {
                throw ValidationException::withMessages(['tipo' => "El entregable {$entregable->codigo} es de ".mb_strtolower($entregable->tipo_ejecucion->etiqueta())
                    .': la asignación debe ser del mismo tipo.']);
            }
            [$inicio, $fin] = $this->participacion($hito, $entregable, $datos);

            $atributos = $tipo === TipoEjecucion::Interna
                ? $this->interna($proyecto, $datos)
                : $this->externa($proyecto, $datos, $inicio, $fin);
            $clave = AsignacionEjecutor::clave($entregable, $tipo, $atributos['usuario_id'] ?? $atributos['proveedor_id'], $atributos['contrato_id'] ?? null);
            if (AsignacionEjecutor::query()->where('clave_activa', $clave)->exists()) {
                throw ValidationException::withMessages(['ejecutor' => 'Ese ejecutor ya tiene una asignación activa en este entregable.']);
            }

            $asignacion = new AsignacionEjecutor;
            $asignacion->forceFill($atributos + [
                'proyecto_id' => $proyecto->id, 'entregable_id' => $entregable->id, 'token_envio' => $datos['token_envio'],
                'tipo' => $tipo, 'responsabilidad' => trim($datos['responsabilidad']),
                'fecha_inicio' => $datos['fecha_inicio'] ?? null, 'fecha_fin' => $datos['fecha_fin'] ?? null,
                'activa' => true, 'clave_activa' => $clave, 'creado_por_id' => $actor->id,
            ])->save();
            $this->cambios->registrar('asignacion.creada', $asignacion, $actor, 1, null,
                ['entregable_id', 'tipo', 'usuario_id', 'proveedor_id', 'contrato_id', 'responsabilidad', 'fecha_inicio', 'fecha_fin', 'activa', 'version']);

            return $asignacion;
        }));
        if ($asignacion->entregable_id !== $entregable->id) {
            throw ValidationException::withMessages(['token_envio' => 'El formulario corresponde a otro entregable. Vuelve a abrirlo.']);
        }

        return $asignacion;
    }

    public function retirar(User $actor, AsignacionEjecutor $asignacion, string $motivo): AsignacionEjecutor
    {
        return DB::transaction(function () use ($actor, $asignacion, $motivo) {
            $proyecto = $this->cambios->bloquear($actor, $asignacion->proyecto_id);
            $asignacion = AsignacionEjecutor::query()->where('proyecto_id', $proyecto->id)->lockForUpdate()->findOrFail($asignacion->id);
            if (! $asignacion->activa) {
                throw ValidationException::withMessages(['asignacion' => 'La asignación ya estaba retirada.']);
            }
            $asignacion->forceFill(['activa' => false, 'clave_activa' => null, 'motivo_retiro' => trim($motivo),
                'retirada_por_id' => $actor->id, 'retirada_at' => now()])->save();
            $this->cambios->registrar('asignacion.retirada', $asignacion, $actor, 2, $motivo, ['activa', 'motivo', 'version']);

            return $asignacion;
        });
    }

    /** @return array{0: string, 1: string} */
    public static function periodo(HitoProyecto $hito, EntregableProyecto $entregable, ?string $inicio, ?string $fin): array
    {
        return [$inicio ?? $hito->getAttributes()['fecha_inicio'], $fin ?? $entregable->getAttributes()['fecha_comprometida']];
    }

    /** @return array{0: string, 1: string} */
    private function participacion(HitoProyecto $hito, EntregableProyecto $entregable, array $datos): array
    {
        [$inicio, $fin] = self::periodo($hito, $entregable, $datos['fecha_inicio'] ?? null, $datos['fecha_fin'] ?? null);
        if ($inicio < $hito->getAttributes()['fecha_inicio'] || $fin > $hito->getAttributes()['fecha_fin'] || $fin < $inicio) {
            throw ValidationException::withMessages(['fecha_inicio' => "La participación debe estar dentro del hito {$hito->codigo} ("
                .$hito->fecha_inicio->format('d/m/Y').' – '.$hito->fecha_fin->format('d/m/Y').') y terminar después de empezar.']);
        }

        return [$inicio, $fin];
    }

    private function interna(Proyecto $proyecto, array $datos): array
    {
        $usuario = isset($datos['usuario_id']) ? User::query()->lockForUpdate()->find($datos['usuario_id']) : null;
        if (! ValidarCoordinadorProyecto::apto($usuario, $proyecto->operacion)) {
            throw ValidationException::withMessages(['usuario_id' => 'Selecciona un supervisor u operador activo del área de la orden con acceso vigente al proceso del proyecto.']);
        }

        return ['usuario_id' => $usuario->id];
    }

    private function externa(Proyecto $proyecto, array $datos, string $inicio, string $fin): array
    {
        $contrato = isset($datos['contrato_id']) ? Contrato::query()->lockForUpdate()->find($datos['contrato_id']) : null;
        if ($contrato === null || (int) $contrato->proyecto_id !== $proyecto->id) {
            throw ValidationException::withMessages(['contrato_id' => 'Selecciona un contrato registrado en este proyecto.']);
        }
        if (! $contrato->admiteAsignaciones()) {
            throw ValidationException::withMessages(['contrato_id' => "El contrato {$contrato->codigo} está ".mb_strtolower($contrato->estado->etiqueta()).' y no admite asignaciones.']);
        }
        $proveedor = isset($datos['proveedor_id']) ? Proveedor::query()->lockForUpdate()->find($datos['proveedor_id']) : null;
        if ($proveedor === null || ! $contrato->proveedores()->whereKey($proveedor->id)->exists()) {
            throw ValidationException::withMessages(['proveedor_id' => "Selecciona un proveedor que sea parte del contrato {$contrato->codigo}."]);
        }
        if (! $proveedor->activo) {
            throw ValidationException::withMessages(['proveedor_id' => 'El proveedor está inactivo: no admite asignaciones nuevas.']);
        }
        if (! $contrato->cubre($inicio, $fin)) {
            throw ValidationException::withMessages(['contrato_id' => "La vigencia del contrato {$contrato->codigo} ("
                .$contrato->fecha_inicio->format('d/m/Y').' – '.$contrato->fecha_vencimiento->format('d/m/Y').') no cubre la participación prevista.']);
        }

        return ['proveedor_id' => $proveedor->id, 'contrato_id' => $contrato->id];
    }
}

<?php

namespace App\Actions\Mantenimientos;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoReportePublico;
use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use App\Models\EventoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\ReportePublico;
use App\Models\User;
use App\Support\ArchivosPrivados;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reporte público por QR: recepción sin sesión y revisión del Supervisor. Aceptar no crea nada por sí solo: el
 * Supervisor crea explícitamente el correctivo y asigna Operador. No hay compromiso presupuestario automático.
 */
class GestionReportesPublicos
{
    public function __construct(private GestionMantenimientos $mantenimientos) {}

    public static function generarToken(Activo $activo): string
    {
        $token = Str::random(40);
        $activo->forceFill(['token_publico' => $token, 'token_publico_revocado_at' => null])->save();

        return $token;
    }

    public static function revocarToken(Activo $activo): void
    {
        $activo->forceFill(['token_publico_revocado_at' => now()])->save();
    }

    public function recibir(Activo $activo, string $descripcion, ?string $contacto, ?UploadedFile $foto, string $huella): ReportePublico
    {
        $archivo = $foto ? ArchivosPrivados::guardar($foto, 'reportes-publicos', 'foto') : null;
        if ($archivo && $archivo['mime'] === 'application/pdf') {
            ArchivosPrivados::eliminar([$archivo['ruta']]);
            throw ValidationException::withMessages(['foto' => 'La foto debe ser JPG o PNG.']);
        }
        try {
            return DB::transaction(function () use ($activo, $descripcion, $contacto, $archivo, $huella) {
                $reporte = new ReportePublico;
                $reporte->forceFill(['activo_id' => $activo->id, 'descripcion' => $descripcion, 'contacto' => $contacto,
                    'foto_ruta' => $archivo['ruta'] ?? null, 'foto_mime' => $archivo['mime'] ?? null,
                    'estado' => EstadoReportePublico::Recibido, 'huella_origen' => $huella])->save();
                $reporte->forceFill(['codigo' => sprintf('RPQ-%06d', $reporte->id)])->save();

                return $reporte;
            });
        } catch (\Throwable $e) {
            ArchivosPrivados::eliminar($archivo ? [$archivo['ruta']] : []);
            throw $e;
        }
    }

    public function decidir(User $actor, ReportePublico $reporte, string $decision, ?string $motivo, ?int $duplicadoDe): ReportePublico
    {
        Gate::forUser($actor)->authorize('atender', $reporte);

        return DB::transaction(function () use ($actor, $reporte, $decision, $motivo, $duplicadoDe) {
            $actual = ReportePublico::query()->lockForUpdate()->findOrFail($reporte->id);
            if ($actual->estado !== EstadoReportePublico::Recibido) {
                throw ValidationException::withMessages(['decision' => 'El reporte ya fue revisado.']);
            }
            $estado = EstadoReportePublico::from($decision);
            if (! in_array($estado, [EstadoReportePublico::Aceptado, EstadoReportePublico::Rechazado, EstadoReportePublico::Duplicado], true)) {
                throw ValidationException::withMessages(['decision' => 'Decisión no válida.']);
            }
            if ($estado === EstadoReportePublico::Rechazado && trim((string) $motivo) === '') {
                throw ValidationException::withMessages(['motivo' => 'Indica el motivo del rechazo.']);
            }
            if ($estado === EstadoReportePublico::Duplicado) {
                $original = ReportePublico::query()->where('activo_id', $actual->activo_id)->whereKeyNot($actual->id)->find($duplicadoDe);
                if (! $original) {
                    throw ValidationException::withMessages(['duplicado_de_id' => 'Selecciona el reporte original del mismo activo.']);
                }
            }
            $actual->forceFill(['estado' => $estado, 'motivo_decision' => $motivo, 'duplicado_de_id' => $estado === EstadoReportePublico::Duplicado ? $duplicadoDe : null,
                'revisado_por_id' => $actor->id, 'revisado_at' => now()])->save();

            return $actual;
        });
    }

    /** Crea el mantenimiento correctivo de un reporte aceptado y asigna al Operador (paso explícito del Supervisor). */
    public function crearCorrectivo(User $actor, ReportePublico $reporte, array $datos): Mantenimiento
    {
        Gate::forUser($actor)->authorize('atender', $reporte);

        return DB::transaction(function () use ($actor, $reporte, $datos) {
            $actual = ReportePublico::query()->lockForUpdate()->findOrFail($reporte->id);
            if ($actual->estado !== EstadoReportePublico::Aceptado || $actual->mantenimiento_id !== null) {
                throw ValidationException::withMessages(['responsable_id' => 'Solo un reporte aceptado y sin correctivo genera un mantenimiento.']);
            }
            $mantenimiento = $this->mantenimientos->crear($actor, [
                'activo_id' => $actual->activo_id, 'tipo' => TipoMantenimiento::Correctivo->value,
                'nombre' => 'Correctivo por reporte '.$actual->codigo, 'descripcion' => $actual->descripcion,
                'fecha_programada' => $datos['fecha_programada'], 'responsable_id' => $datos['responsable_id'] ?? null,
                'reporte_publico_id' => $actual->id,
            ]);
            $actual->forceFill(['mantenimiento_id' => $mantenimiento->id, 'estado' => EstadoReportePublico::EnAtencion])->save();
            EventoMantenimiento::registrar($actor, 'reporte_publico.vinculado', 'Origen: reporte '.$actual->codigo, ['mantenimiento_id' => $mantenimiento->id]);

            return $mantenimiento;
        });
    }

    public function verificar(User $actor, ReportePublico $reporte, ?string $comentario): ReportePublico
    {
        Gate::forUser($actor)->authorize('atender', $reporte);

        return DB::transaction(function () use ($actor, $reporte, $comentario) {
            $actual = ReportePublico::query()->with('mantenimiento')->lockForUpdate()->findOrFail($reporte->id);
            if ($actual->estado !== EstadoReportePublico::EnAtencion || $actual->mantenimiento?->estado !== EstadoMantenimiento::Finalizado) {
                throw ValidationException::withMessages(['comentario' => 'Se verifica cuando el correctivo está finalizado.']);
            }
            $actual->forceFill(['estado' => EstadoReportePublico::Verificado, 'verificado_por_id' => $actor->id, 'verificado_at' => now(),
                'motivo_decision' => $comentario ?: $actual->motivo_decision])->save();
            EventoMantenimiento::registrar($actor, 'reporte_publico.verificado', $comentario, ['mantenimiento_id' => $actual->mantenimiento_id]);

            return $actual;
        });
    }
}

<?php

namespace App\Models;

use App\Enums\EstadoOcurrencia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M6.2: fecha programada de un plan preventivo y su resultado. Única por (plan, fecha) en la base. La orden
 * vinculada es una operación M5 normal; no se borra desde la aplicación.
 */
class OcurrenciaMantenimiento extends Model
{
    protected $table = 'ocurrencias_mantenimiento';

    protected $guarded = ['*'];

    /** Textos de las claves de motivo (la base guarda claves estables, no mensajes). */
    public const MOTIVOS = [
        'proceso_id' => 'Proceso inactivo o no disponible.',
        'subarea_id' => 'Subárea inactiva o fuera del proceso.',
        'activo_id' => 'Activo inhabilitado o fuera del alcance del plan.',
        'catalogo_actividad_id' => 'Plantilla inactiva o sin regla vigente para el alcance.',
        'version_catalogo_actividad_id' => 'La versión fijada ya no corresponde a la plantilla.',
        'responsable_id' => 'Responsable del plan sin cuenta activa o sin acceso al proceso.',
        'periodicidad' => 'Periodicidad no programable (D-08).',
        'area_id' => 'El proceso no tiene un área responsable activa.',
        'supervisor_id' => 'Falta un supervisor activo a cargo del área y con acceso al proceso.',
        'ejecutor_id' => 'Falta un operador ejecutor activo del área y con acceso al proceso.',
        'prioridad' => 'Falta la prioridad de las órdenes.',
        'plazo_dias' => 'Falta el plazo de ejecución.',
        'fecha_inicio' => 'Fechas de la orden no válidas.',
        'error' => 'Error inesperado al generar; la transacción se revirtió.',
        'plan_modificado' => 'El plan cambió su serie de fechas.',
    ];

    protected function casts(): array
    {
        return [
            'estado' => EstadoOcurrencia::class,
            'fecha_programada' => 'date',
            'motivos' => 'array',
            'intentos' => 'integer',
            'primer_intento_at' => 'datetime',
            'ultimo_intento_at' => 'datetime',
            'generada_at' => 'datetime',
            'revisada_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PlanMantenimiento, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PlanMantenimiento::class, 'plan_mantenimiento_id');
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    /** @return BelongsTo<VersionCatalogoActividad, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VersionCatalogoActividad::class, 'version_catalogo_actividad_id');
    }

    /** @return BelongsTo<User, $this> */
    public function revisadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisada_por_id');
    }

    /** @return list<string> */
    public function textosMotivos(): array
    {
        return array_values(array_map(fn ($clave) => self::MOTIVOS[$clave] ?? 'Configuración no válida.', $this->motivos ?? []));
    }
}

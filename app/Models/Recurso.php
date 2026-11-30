<?php

namespace App\Models;

use App\Enums\CategoriaRecurso;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoTecnico;
use App\Enums\Rol;
use App\Enums\TipoRecurso;
use Database\Factories\RecursoFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Recurso extends Model
{
    /** @use HasFactory<RecursoFactory> */
    use HasFactory;

    protected $table = 'recursos';

    /** Sin asignación masiva: las acciones usan forceFill con datos validados explícitos. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'categoria' => CategoriaRecurso::class,
            'tipo' => TipoRecurso::class,
            'estado' => EstadoRecurso::class,
            'cantidad_total' => 'integer',
            'version' => 'integer',
            'inactivado_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Area, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /** @return BelongsTo<Proceso, $this> */
    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class, 'proceso_id');
    }

    /** @return BelongsTo<Subarea, $this> */
    public function subarea(): BelongsTo
    {
        return $this->belongsTo(Subarea::class, 'subarea_id');
    }

    /**
     * M9.1: activo individual M3 que este recurso representa (la ficha técnica sigue en M3).
     *
     * @return BelongsTo<Activo, $this>
     */
    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class, 'activo_id');
    }

    /** @return BelongsTo<User, $this> */
    public function inactivadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inactivado_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /** @return HasMany<Reserva, $this> */
    public function reservas(): HasMany
    {
        return $this->hasMany(Reserva::class, 'recurso_id');
    }

    /**
     * Limita la consulta a lo que la cuenta puede ver (mismo criterio que RecursoPolicy::view).
     * Administrador: todos. Auditor: solo procesos asignados. Supervisor: los custodiados por sus áreas a cargo y, si el recurso tiene
     * proceso (M9.1), solo de procesos con asignación explícita vigente.
     * Operador: los reservados para actividades de las que es responsable.
     */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $rol = $usuario->tienePermiso('recursos.consultar') ? $usuario->rolDefinido() : null;

        match ($rol) {
            Rol::Administrador => null,
            Rol::Auditor => $consulta->whereIn($this->qualifyColumn('proceso_id'), $usuario->consultaProcesosAsignados()),
            Rol::Supervisor => $consulta->whereIn($this->qualifyColumn('area_id'), $usuario->idsAreasSupervisadas() ?: [0])
                ->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('proceso_id'))
                    ->orWhereIn($this->qualifyColumn('proceso_id'), $usuario->consultaProcesosAsignados())),
            Rol::Operador => $consulta->whereIn($this->qualifyColumn('id'), Reserva::query()->select('recurso_id')
                ->whereIn('actividad_id', Actividad::query()->select('id')->where('responsable_id', $usuario->id))),
            default => $consulta->whereRaw('1 = 0'),
        };
    }

    /** M9.1: proceso al alcance del usuario (sin proceso, decide el área). Restringe, nunca amplía. */
    public function procesoAlAlcance(User $usuario): bool
    {
        if ($usuario->rolDefinido() === Rol::Auditor) {
            return $this->proceso_id !== null && $usuario->tieneProcesoAsignado((int) $this->proceso_id);
        }

        return $this->proceso_id === null || $usuario->rolDefinido() === Rol::Administrador
            || $usuario->tieneProcesoAsignado((int) $this->proceso_id);
    }

    /**
     * M9.1: restricción técnica del activo M3 vinculado. Solo un activo habilitado y «operativo» admite reservas
     * nuevas y entregas; liberar y cancelar siguen permitidos. No sustituye el flujo de mantenimiento (M6/M9.3):
     * evita que el estado administrativo del recurso contradiga en silencio el estado técnico del equipo.
     */
    public function impedimentoTecnico(): ?string
    {
        if ($this->activo_id === null) {
            return null;
        }
        $activo = $this->relationLoaded('activo') ? $this->activo : $this->activo()->first(['id', 'codigo', 'estado_tecnico', 'activo']);
        if ($activo === null) {
            return 'El activo M3 vinculado no está disponible: el recurso no admite reservas ni entregas.';
        }
        if (! $activo->activo) {
            return "El activo M3 {$activo->codigo} está inhabilitado: el recurso no admite reservas ni entregas.";
        }
        if ($activo->estado_tecnico !== EstadoTecnico::Operativo) {
            return "El activo M3 {$activo->codigo} está «".mb_strtolower($activo->estado_tecnico->etiqueta()).'»: el recurso no admite reservas ni entregas.';
        }

        return null;
    }

    public function inactivo(): bool
    {
        return $this->estado === EstadoRecurso::Inactivo;
    }

    public function esIndividual(): bool
    {
        return $this->tipo === TipoRecurso::Individual;
    }

    /** Cantidad con su unidad («3 de 10 m», «1 de 1»). */
    public function formatearCantidad(int $cantidad): string
    {
        if (! $this->unidad || $this->esIndividual()) {
            return (string) $cantidad;
        }

        return $cantidad.' '.($cantidad === 1 ? self::unidadSingular($this->unidad) : $this->unidad);
    }

    /**
     * Singulares conocidos de unidades frecuentes (coincidencia exacta, sin distinguir mayúsculas). La unidad es
     * texto libre: lo que no figura aquí se muestra tal cual, para no fabricar formas incorrectas por sufijos.
     */
    private const SINGULARES = [
        'unidades' => 'unidad', 'cuerpos' => 'cuerpo', 'juegos' => 'juego', 'piezas' => 'pieza', 'cajas' => 'caja',
        'rollos' => 'rollo', 'metros' => 'metro', 'litros' => 'litro', 'kits' => 'kit', 'pares' => 'par',
        'paquetes' => 'paquete', 'bolsas' => 'bolsa', 'sacos' => 'saco', 'galones' => 'galón', 'láminas' => 'lámina',
        'tramos' => 'tramo', 'equipos' => 'equipo', 'herramientas' => 'herramienta', 'conos' => 'cono', 'vallas' => 'valla',
    ];

    public static function unidadSingular(string $unidad): string
    {
        $singular = self::SINGULARES[mb_strtolower(trim($unidad))] ?? null;
        if ($singular === null) {
            return $unidad;
        }

        // Conserva la capitalización inicial escrita por el usuario («Cuerpos» → «Cuerpo»).
        return mb_substr($unidad, 0, 1) !== mb_strtolower(mb_substr($unidad, 0, 1)) ? mb_strtoupper(mb_substr($singular, 0, 1)).mb_substr($singular, 1) : $singular;
    }
}

<?php

namespace App\Models;

use App\Enums\Rol;
use App\Notifications\RestablecerContrasena;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'telefono',
        'cargo',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'dos_pasos_secreto',
        'dos_pasos_recuperacion',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'activo' => 'boolean',
            'ultimo_acceso_at' => 'datetime',
            'contrasena_pendiente' => 'boolean',
            'invitacion_enviada_at' => 'datetime',
            // Verificación en 2 pasos (D-35): secreto y hashes de recuperación cifrados con la clave de la aplicación.
            'dos_pasos_secreto' => 'encrypted',
            'dos_pasos_recuperacion' => 'encrypted:array',
            'dos_pasos_confirmado_at' => 'datetime',
            'dos_pasos_ultimo_paso' => 'integer',
            'supervisor_financiero' => 'boolean',
        ];
    }

    /** Versión reducida: infraestructura base del operador (una sola; para trabajar en otra se usa el préstamo). */
    public function infraestructuraBase(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_base_id');
    }

    /** Supervisor financiero: designación exclusiva sobre un Supervisor activo, nunca titular de una infraestructura. */
    public function esSupervisorFinanciero(): bool
    {
        return $this->supervisor_financiero && $this->rol === Rol::Supervisor->value && $this->activo;
    }

    /** @return BelongsTo<User, $this> */
    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /** @return BelongsTo<Area, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /** @return BelongsToMany<Area, $this> */
    /** Especialidades técnicas del personal de campo. */
    public function especialidades(): BelongsToMany
    {
        return $this->belongsToMany(Especialidad::class, 'especialidad_usuario');
    }

    public function areasSupervisadas(): BelongsToMany
    {
        return $this->belongsToMany(Area::class, 'area_supervisor')->withTimestamps();
    }

    public function procesos(): BelongsToMany
    {
        return $this->belongsToMany(Proceso::class, 'proceso_usuario')->withPivot('activo')->withTimestamps();
    }

    /**
     * Áreas que la cuenta puede consultar: null significa todas solo para Administrador.
     * Supervisor: las que tiene a cargo y su área principal. Operador: su área principal.
     *
     * @return list<int>|null
     */
    public function idsAreasVisibles(): ?array
    {
        if (! $this->tienePermiso('areas.consultar')) {
            return [];
        }

        return match ($this->rolDefinido()) {
            Rol::Administrador => null,
            Rol::Auditor => DB::table('procesos')
                ->whereIn('id', $this->consultaProcesosAsignados())
                ->whereNotNull('area_id')
                ->distinct()
                ->pluck('area_id')
                ->map(fn ($id) => (int) $id)
                ->all(),
            Rol::Supervisor => array_values(array_unique(array_filter([
                ...$this->areasSupervisadas()->pluck('areas.id')->map(fn ($id) => (int) $id)->all(),
                $this->area_id === null ? null : (int) $this->area_id,
            ]))),
            Rol::Operador => $this->area_id === null ? [] : [(int) $this->area_id],
            default => [],
        };
    }

    public function supervisaArea(Area|int $area): bool
    {
        return $this->rol === Rol::Supervisor->value
            && $this->areasSupervisadas()->whereKey($area instanceof Area ? $area->getKey() : $area)->exists();
    }

    /** @return list<int> áreas a cargo (relación explícita de supervisión); vacío si no es supervisor. */
    public function idsAreasSupervisadas(): array
    {
        if ($this->rol !== Rol::Supervisor->value) {
            return [];
        }

        return $this->areasSupervisadas()->pluck('areas.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Procesos con asignación explícita vigente (F1.1), estén o no activos: la inactivación conserva la
     * consulta histórica. Subconsulta para whereIn; no aplica la excepción del Administrador.
     */
    public function consultaProcesosAsignados(): QueryBuilder
    {
        return DB::table('proceso_usuario')->select('proceso_id')->where('user_id', $this->id)->where('activo', true);
    }

    public function tieneProcesoAsignado(int $procesoId): bool
    {
        return $this->consultaProcesosAsignados()->where('proceso_id', $procesoId)->exists();
    }

    /** M5.3: designación vigente como aprobador técnico de órdenes del área (capacidad, no rol). */
    public function esAprobadorDeArea(int $areaId): bool
    {
        return DB::table('aprobadores_area')->where('area_id', $areaId)->where('user_id', $this->id)->where('activo', true)->exists();
    }

    /** @return HasMany<Operacion, $this> */
    public function operacionesSupervisadas(): HasMany
    {
        return $this->hasMany(Operacion::class, 'supervisor_id');
    }

    /** @return HasMany<Actividad, $this> */
    public function actividadesAsignadas(): HasMany
    {
        return $this->hasMany(Actividad::class, 'responsable_id');
    }

    public function iniciales(): string
    {
        $partes = preg_split('/\s+/u', trim($this->name), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];

        return mb_strtoupper(mb_substr($partes[0], 0, 1).(count($partes) > 1 ? mb_substr(end($partes), 0, 1) : ''));
    }

    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => mb_strtolower(trim($value)));
    }

    public function rolDefinido(): ?Rol
    {
        return Rol::tryFrom((string) $this->rol);
    }

    /** Verificación en 2 pasos activa (confirmada con un código válido). */
    public function tieneDosPasos(): bool
    {
        return $this->dos_pasos_confirmado_at !== null && $this->dos_pasos_secreto !== null;
    }

    public function puedeAcceder(): bool
    {
        return $this->activo && $this->rolDefinido() !== null;
    }

    public function tienePermiso(string $permiso): bool
    {
        return $this->puedeAcceder() && ($this->rolDefinido()?->permite($permiso) ?? false);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new RestablecerContrasena($token));
    }
}

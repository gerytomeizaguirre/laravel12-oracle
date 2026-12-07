<?php

namespace App\Models;

use App\Enums\Rol;
use App\Notifications\RestablecerContrasena;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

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

    /** Infraestructuras que supervisa (un Supervisor puede tener varias y una infraestructura varios Supervisores). */
    public function infraestructurasSupervisadas(): BelongsToMany
    {
        return $this->belongsToMany(InfraestructuraCritica::class, 'infraestructura_supervisor', 'user_id', 'infraestructura_id')
            ->withTimestamps()->orderBy('infraestructuras_criticas.codigo');
    }

    /** Versión reducida: infraestructuras donde trabaja el operador (puede ser más de una; las asigna el Administrador). */
    public function infraestructuras(): BelongsToMany
    {
        return $this->belongsToMany(InfraestructuraCritica::class, 'infraestructura_operador', 'user_id', 'infraestructura_id')
            ->withTimestamps()->orderBy('infraestructuras_criticas.codigo');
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

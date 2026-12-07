<?php

namespace App\Actions\Organizacion;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Rol;
use App\Models\InfraestructuraCritica;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Versión reducida (ajuste del asesor): el Administrador asigna los Supervisores de cada infraestructura (pueden ser
 * varios, todos con las mismas facultades) y las infraestructuras de cada operador (puede trabajar en varias). Cada
 * cambio queda en la auditoría.
 */
class GestionOrganizacion
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param list<int> $supervisores Supervisores de la infraestructura (puede quedar sin ninguno). */
    public function asignarSupervisores(User $actor, InfraestructuraCritica $infraestructura, array $supervisores): void
    {
        $this->sincronizar($actor, $infraestructura->supervisores(), $infraestructura->id, $supervisores, Rol::Supervisor,
            'infraestructura.supervisores_asignados', 'supervisores', 'Selecciona Supervisores activos.');
    }

    /** @param list<int> $infraestructuras infraestructuras donde trabajará el operador (puede quedar sin ninguna). */
    public function asignarInfraestructuras(User $actor, User $operador, array $infraestructuras): void
    {
        $this->exigirAdministrador($actor);
        if ($operador->rol !== Rol::Operador->value) {
            throw ValidationException::withMessages(['infraestructuras' => 'Solo los operadores se asignan a infraestructuras.']);
        }
        $nuevas = collect($infraestructuras)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        if (InfraestructuraCritica::query()->whereKey($nuevas)->count() !== count($nuevas)) {
            throw ValidationException::withMessages(['infraestructuras' => 'Selecciona infraestructuras existentes.']);
        }
        DB::transaction(function () use ($actor, $operador, $nuevas) {
            $operador = User::query()->lockForUpdate()->findOrFail($operador->id);
            $anteriores = $operador->infraestructuras()->pluck('infraestructuras_criticas.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($anteriores === $nuevas) {
                return;
            }
            $operador->infraestructuras()->sync(collect($nuevas)->mapWithKeys(fn (int $id) => [$id => ['asignado_por_id' => $actor->id]])->all());
            $this->auditoria->registrarOrganizacionInfraestructura('usuario.infraestructuras_asignadas', 'responsable_infraestructura',
                $operador->id, $actor, $operador, ['infraestructuras'], ['infraestructuras' => ['antes' => $anteriores, 'despues' => $nuevas]]);
        });
    }

    /** @param list<int> $ids */
    private function sincronizar(User $actor, $relacion, int $infraestructuraId, array $ids, Rol $rol, string $accion, string $campo, string $error): void
    {
        $this->exigirAdministrador($actor);
        $nuevos = collect($ids)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        if (User::query()->whereKey($nuevos)->where('activo', true)->where('rol', $rol->value)->count() !== count($nuevos)) {
            throw ValidationException::withMessages([$campo => $error]);
        }
        DB::transaction(function () use ($actor, $relacion, $infraestructuraId, $nuevos, $accion, $campo) {
            InfraestructuraCritica::query()->lockForUpdate()->findOrFail($infraestructuraId);
            $anteriores = $relacion->pluck('users.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($anteriores === $nuevos) {
                return;
            }
            $relacion->sync(collect($nuevos)->mapWithKeys(fn (int $id) => [$id => ['asignado_por_id' => $actor->id]])->all());
            $this->auditoria->registrarOrganizacionInfraestructura($accion, 'responsable_infraestructura', $infraestructuraId, $actor, null,
                [$campo], [$campo => ['antes' => $anteriores, 'despues' => $nuevos]]);
        });
    }

    private function exigirAdministrador(User $actor): void
    {
        if (! $actor->activo || $actor->rol !== Rol::Administrador->value) {
            throw new AuthorizationException('Solo el Administrador gestiona la organización.');
        }
    }
}

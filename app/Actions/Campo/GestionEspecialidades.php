<?php

namespace App\Actions\Campo;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Especialidad;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Especialidades técnicas (docs/PLANIFICADOR.md): catálogo del Administrador (código permanente; se desactiva, no se
 * borra) y asignación a cada persona por un Supervisor suyo o el Administrador. Solo se asignan especialidades activas;
 * las inactivas ya asignadas se conservan.
 */
class GestionEspecialidades
{
    public const PATRON_CODIGO = '/^[A-Z0-9](?:[A-Z0-9-]{0,18}[A-Z0-9])?$/';

    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array<string, mixed>  $datos  codigo, nombre */
    public function crear(User $actor, array $datos): Especialidad
    {
        Gate::forUser($actor)->authorize('create', Especialidad::class);
        $codigo = is_string($datos['codigo'] ?? null) ? mb_strtoupper(trim($datos['codigo'])) : '';
        if (! preg_match(self::PATRON_CODIGO, $codigo)) {
            throw ValidationException::withMessages(['codigo' => 'El código debe tener de 1 a 20 letras mayúsculas, cifras o guiones.']);
        }
        $nombre = trim((string) ($datos['nombre'] ?? ''));
        if (mb_strlen($nombre) < 3 || mb_strlen($nombre) > 100) {
            throw ValidationException::withMessages(['nombre' => 'Indica el nombre (de 3 a 100 caracteres).']);
        }
        if (Especialidad::query()->where('codigo', $codigo)->exists()) {
            throw ValidationException::withMessages(['codigo' => 'Ya existe una especialidad con ese código.']);
        }

        return DB::transaction(function () use ($actor, $codigo, $nombre) {
            $especialidad = (new Especialidad)->forceFill(['codigo' => $codigo, 'nombre' => $nombre, 'activo' => true, 'creado_por_id' => $actor->id]);
            $especialidad->save();
            $this->auditoria->registrarEspecialidad('especialidad.creada', $especialidad, $actor, ['codigo', 'nombre', 'activo'],
                ['codigo' => ['antes' => null, 'despues' => $codigo], 'activo' => ['antes' => null, 'despues' => true]]);

            return $especialidad;
        });
    }

    public function cambiarEstado(User $actor, Especialidad $especialidad, bool $activo): void
    {
        Gate::forUser($actor)->authorize('create', Especialidad::class);
        DB::transaction(function () use ($actor, $especialidad, $activo) {
            $especialidad = Especialidad::query()->lockForUpdate()->findOrFail($especialidad->id);
            if ($especialidad->activo !== $activo) {
                $especialidad->forceFill(['activo' => $activo])->save();
                $this->auditoria->registrarEspecialidad($activo ? 'especialidad.activada' : 'especialidad.desactivada', $especialidad, $actor, ['activo'],
                    ['activo' => ['antes' => ! $activo, 'despues' => $activo]]);
            }
        });
    }

    /** @param  list<mixed>  $ids  especialidades activas que tendrá la persona (las inactivas asignadas se conservan) */
    public function asignar(User $actor, User $persona, array $ids): void
    {
        Gate::forUser($actor)->authorize('asignarA', [Especialidad::class, $persona]);
        $ids = array_values(array_unique(array_map('intval', array_filter($ids, fn ($v) => is_numeric($v)))));
        $activas = Especialidad::query()->where('activo', true)->whereIn('id', $ids ?: [0])->pluck('id')->all();
        if (count($activas) !== count($ids)) {
            throw ValidationException::withMessages(['especialidades' => 'Elige solo especialidades activas del catálogo.']);
        }

        DB::transaction(function () use ($actor, $persona, $activas) {
            User::query()->whereKey($persona->id)->lockForUpdate()->first();
            $actuales = DB::table('especialidad_usuario')->join('especialidades', 'especialidades.id', '=', 'especialidad_usuario.especialidad_id')
                ->where('especialidad_usuario.user_id', $persona->id)->where('especialidades.activo', true)->pluck('especialidades.id')->all();
            $quitar = array_diff($actuales, $activas);
            $agregar = array_diff($activas, $actuales);
            if ($quitar === [] && $agregar === []) {
                return;
            }
            DB::table('especialidad_usuario')->where('user_id', $persona->id)->whereIn('especialidad_id', $quitar ?: [0])->delete();
            foreach ($agregar as $id) {
                DB::table('especialidad_usuario')->insert(['especialidad_id' => $id, 'user_id' => $persona->id, 'asignado_por_id' => $actor->id, 'created_at' => now()]);
            }
            $this->auditoria->registrar('usuario.especialidades_actualizadas', $persona, ['especialidades'], $actor);
        });
    }
}

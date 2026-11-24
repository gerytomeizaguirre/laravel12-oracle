<?php

namespace App\Actions\Catalogo;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\CatalogoActividad;
use App\Models\User;
use App\Models\VersionCatalogoActividad;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Alta de una plantilla (versión 1) o publicación de una nueva versión. Las versiones son inmutables:
 * editar nunca reescribe la anterior, de modo que trabajos y planes futuros que referencien una versión
 * conservan su significado. Una edición sin cambios no crea versión.
 *
 * Concurrencia: se bloquea la identidad de la plantilla y se exige la versión sobre la que se editó
 * (version_base); si otra persona publicó entretanto, se rechaza en lugar de sobrescribir en silencio.
 */
class GuardarPlantilla
{
    public const INACTIVA = 'Esta plantilla está inactiva. Reactívala para editarla y publicar una nueva versión.';

    private const CAMPOS_PERIODICIDAD = ['periodicidad', 'tiempo_unidad', 'tiempo_intervalo', 'uso_unidad', 'uso_intervalo', 'combinacion'];

    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @return VersionCatalogoActividad|null la versión creada, o null si la edición no cambiaba nada */
    public function ejecutar(User $actor, array $datos, ?CatalogoActividad $actual = null): ?VersionCatalogoActividad
    {
        try {
            return DB::transaction(fn () => $this->guardar($actor, $datos, $actual));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => 'El código ya está registrado en el catálogo de actividades.']);
        }
    }

    private function guardar(User $actor, array $datos, ?CatalogoActividad $actual): ?VersionCatalogoActividad
    {
        Gate::forUser($actor)->authorize('create', CatalogoActividad::class);
        if ($actual) {
            $actual = CatalogoActividad::query()->lockForUpdate()->findOrFail($actual->id);
            Gate::forUser($actor)->authorize('update', $actual);
            // Una plantilla inactiva conserva su contenido: reactivarla es requisito para publicar otra versión.
            if (! $actual->activo) {
                throw ValidationException::withMessages(['estado' => self::INACTIVA]);
            }
        }
        $normalizados = ValidarPlantilla::normalizar($datos);
        $v = Validator::make($normalizados, ValidarPlantilla::reglasPlantilla($actual, $normalizados), ValidarPlantilla::mensajes())->validate();
        $definicion = self::definicion($v);

        $vigente = null;
        if ($actual) {
            $vigente = $actual->versiones()->with('criterios')->firstOrFail();
            if ((int) $v['version_base'] !== $vigente->numero) {
                throw ValidationException::withMessages(['estado' => "La plantilla cambió mientras la editabas: la versión vigente ahora es la {$vigente->numero}. Revisa su contenido antes de guardar."]);
            }
            if ($vigente->definicion() === $definicion) {
                return null;
            }
            $plantilla = $actual;
            $plantilla->touch();
        } else {
            $plantilla = new CatalogoActividad;
            $plantilla->forceFill(['codigo' => $v['codigo'], 'activo' => (bool) $v['activo'], 'creado_por_id' => $actor->id])->save();
        }

        $version = new VersionCatalogoActividad;
        $version->forceFill(array_diff_key($definicion, ['criterios' => true]) + [
            'catalogo_actividad_id' => $plantilla->id, 'numero' => ($vigente?->numero ?? 0) + 1, 'creado_por_id' => $actor->id,
        ])->save();
        foreach ($definicion['criterios'] as $indice => $criterio) {
            $version->criterios()->forceCreate($criterio + ['orden' => $indice + 1]);
        }

        $this->auditar($actor, $plantilla, $version, $definicion, $vigente?->definicion(), $vigente?->numero);

        return $version;
    }

    /** Definición normalizada (mismos tipos que VersionCatalogoActividad::definicion). */
    private static function definicion(array $v): array
    {
        $definicion = [];
        foreach (VersionCatalogoActividad::CAMPOS_DEFINICION as $campo) {
            $definicion[$campo] = $v[$campo] ?? null;
        }
        $definicion['evidencia_requerida'] = (bool) $definicion['evidencia_requerida'];
        foreach (['tiempo_intervalo', 'uso_intervalo'] as $campo) {
            $definicion[$campo] = $definicion[$campo] === null ? null : (int) $definicion[$campo];
        }
        $definicion['criterios'] = array_map(fn (array $c) => ['descripcion' => $c['descripcion'], 'obligatorio' => (bool) $c['obligatorio']],
            array_values($v['criterios']));

        return $definicion;
    }

    private function auditar(User $actor, CatalogoActividad $plantilla, VersionCatalogoActividad $version, array $nueva, ?array $anterior, ?int $numeroAnterior): void
    {
        $campos = [];
        $valores = ['version' => ['antes' => $numeroAnterior, 'despues' => $version->numero]];
        foreach ($nueva as $campo => $valor) {
            $antes = $anterior[$campo] ?? null;
            if ($anterior !== null && $antes === $valor) {
                continue;
            }
            if ($anterior === null && ($valor === null || $valor === false)) {
                continue;
            }
            $campos[] = in_array($campo, self::CAMPOS_PERIODICIDAD, true) ? 'periodicidad' : $campo;
            if (in_array($campo, self::CAMPOS_PERIODICIDAD, true) || $campo === 'evidencia_requerida') {
                $valores[$campo] = ['antes' => $antes, 'despues' => $valor];
            } elseif ($campo === 'criterios') {
                $valores['criterios'] = ['antes' => $anterior === null ? null : count($antes), 'despues' => count($valor)];
            }
        }
        if ($anterior === null) {
            array_push($campos, 'codigo', 'activo');
            $valores += ['codigo' => ['antes' => null, 'despues' => $plantilla->codigo], 'activo' => ['antes' => null, 'despues' => $plantilla->activo]];
        }
        $this->auditoria->registrarCatalogo($anterior === null ? 'catalogo_actividad.creada' : 'catalogo_actividad.versionada',
            $plantilla, $actor, array_values(array_unique($campos)), $valores);
    }
}

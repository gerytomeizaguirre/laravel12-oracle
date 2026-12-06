<?php

namespace App\Actions\Inventario;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoInfraestructura;
use App\Enums\Rol;
use App\Models\Almacen;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\Proceso;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Inventario de consumo: alta y edición de los datos de un material (nunca su existencia ni su costo, que solo cambian
 * con movimientos). Autoriza y valida aunque se invoque sin Form Request. El código es permanente; la moneda se fija al
 * crearlo (config moneda.predeterminada) para que el costo promedio no mezcle monedas. `token_envio` evita el doble alta.
 */
class GuardarMaterial
{
    public const PATRON_CODIGO = '/^[A-Z0-9](?:[A-Z0-9-]{0,18}[A-Z0-9])?$/';

    /** Letras (con tildes), espacios y puntos: «unidades», «litros», «m», «kg». */
    public const PATRON_UNIDAD = '/^\p{L}[\p{L} .]{0,19}$/u';

    private const CAMPOS = ['nombre', 'unidad', 'area_id', 'proceso_id', 'almacen_id', 'infraestructura_id', 'controla_lotes', 'ubicacion', 'descripcion', 'stock_minimo', 'punto_reorden'];

    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param  array<string, mixed>  $datos */
    public function crear(User $actor, array $datos): Material
    {
        Gate::forUser($actor)->authorize('create', Material::class);
        $token = is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
        $codigo = is_string($datos['codigo'] ?? null) ? mb_strtoupper(trim($datos['codigo'])) : '';
        if (! preg_match(self::PATRON_CODIGO, $codigo)) {
            throw ValidationException::withMessages(['codigo' => 'El código debe tener de 1 a 20 letras mayúsculas, cifras o guiones, sin empezar ni terminar en guion.']);
        }
        $atributos = $this->normalizar($datos);
        $moneda = Moneda::query()->where('codigo', config('moneda.predeterminada'))->where('activo', true)->first()
            ?? Moneda::query()->where('activo', true)->orderBy('id')->first()
            ?? throw ValidationException::withMessages(['codigo' => 'No hay una moneda activa para valorar el inventario.']);

        try {
            return DB::transaction(function () use ($actor, $token, $codigo, $atributos, $moneda) {
                $previo = Material::query()->where('token_envio', $token)->first();
                if ($previo !== null) {
                    return (int) $previo->creado_por_id === $actor->id ? $previo
                        : throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página e inténtalo de nuevo.']);
                }
                if (Material::query()->where('codigo', $codigo)->exists()) {
                    throw ValidationException::withMessages(['codigo' => 'Ya existe un material con ese código. Usa otro identificador.']);
                }
                $this->validarContexto($actor, $atributos['area_id'], $atributos['proceso_id']);
                $this->validarAlmacen($atributos['almacen_id'], $atributos['area_id']);
                $this->validarInfraestructura($atributos['infraestructura_id'], $atributos['area_id']);
                $material = (new Material)->forceFill($atributos + [
                    'codigo' => $codigo, 'existencia' => '0.000', 'moneda_id' => $moneda->id, 'activo' => true, 'version' => 1,
                    'token_envio' => $token, 'creado_por_id' => $actor->id,
                ]);
                $material->save();
                $this->auditoria->registrarMaterial('material.creado', $material, $actor, array_merge(['codigo'], self::CAMPOS), [
                    'codigo' => ['antes' => null, 'despues' => $codigo], 'area_id' => ['antes' => null, 'despues' => $material->area_id],
                    'proceso_id' => ['antes' => null, 'despues' => $material->proceso_id], 'version' => ['antes' => null, 'despues' => 1],
                ]);

                return $material;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => 'Ya existe un material con ese código. Usa otro identificador.']);
        }
    }

    /** @param  array<string, mixed>  $datos  incluye version (bloqueo optimista) */
    public function actualizar(User $actor, Material $material, array $datos): Material
    {
        Gate::forUser($actor)->authorize('update', $material);
        $atributos = $this->normalizar($datos);

        return DB::transaction(function () use ($actor, $material, $atributos, $datos) {
            $material = Material::query()->lockForUpdate()->findOrFail($material->id);
            Gate::forUser($actor)->authorize('update', $material);
            if ((string) ($datos['version'] ?? '') !== (string) $material->version) {
                throw ValidationException::withMessages(['version' => 'Otra persona modificó este material mientras lo editabas. Revisa los datos actuales.']);
            }
            if ($atributos['area_id'] !== (int) $material->area_id || $atributos['proceso_id'] !== ($material->proceso_id === null ? null : (int) $material->proceso_id)) {
                $this->validarContexto($actor, $atributos['area_id'], $atributos['proceso_id']);
            }
            if ($atributos['almacen_id'] !== ($material->almacen_id === null ? null : (int) $material->almacen_id) || $atributos['area_id'] !== (int) $material->area_id) {
                $this->validarAlmacen($atributos['almacen_id'], $atributos['area_id']);
            }
            $this->validarInfraestructura($atributos['infraestructura_id'], $atributos['area_id']);
            if ($atributos['controla_lotes'] !== (bool) $material->controla_lotes && Cantidades::mayorQue($material->existencia, 0)) {
                throw ValidationException::withMessages(['controla_lotes' => 'El control de lotes solo se cambia con existencia cero: así la existencia coincide siempre con la suma de sus lotes.']);
            }
            $cambios = array_keys(array_filter($atributos, fn ($valor, $campo) => (string) (is_bool($valor) ? (int) $valor : $valor) !== (string) $material->getRawOriginal($campo), ARRAY_FILTER_USE_BOTH));
            if ($cambios === []) {
                return $material;
            }
            $antes = collect(['area_id', 'proceso_id', 'almacen_id', 'controla_lotes', 'stock_minimo', 'punto_reorden', 'version'])
                ->mapWithKeys(fn (string $campo) => [$campo => $material->getRawOriginal($campo)])->all();
            $material->forceFill($atributos + ['version' => $material->version + 1])->save();
            $valores = [];
            foreach ($antes as $campo => $valor) {
                if ((string) $valor !== (string) $material->getRawOriginal($campo)) {
                    $valores[$campo] = ['antes' => $valor, 'despues' => $material->getRawOriginal($campo)];
                }
            }
            $this->auditoria->registrarMaterial('material.actualizado', $material, $actor, $cambios, $valores);

            return $material;
        });
    }

    /** Inactivar (deja de admitir movimientos y no se ofrece para consumir) o reactivar; conserva existencia e historia. */
    public function cambiarEstado(User $actor, Material $material, bool $activo, ?string $motivo): Material
    {
        $motivo = $motivo === null ? '' : trim($motivo);
        if (! $activo && (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000)) {
            throw ValidationException::withMessages(['motivo' => 'Explica por qué se inactiva el material (de 10 a 1000 caracteres).']);
        }

        return DB::transaction(function () use ($actor, $material, $activo) {
            $material = Material::query()->lockForUpdate()->findOrFail($material->id);
            Gate::forUser($actor)->authorize('cambiarEstado', $material);
            if ($material->activo === $activo) {
                return $material;
            }
            if ($activo) {
                $this->validarContexto($actor, (int) $material->area_id, $material->proceso_id === null ? null : (int) $material->proceso_id);
            }
            $version = $material->version;
            $material->forceFill([
                'activo' => $activo, 'inactivado_at' => $activo ? null : now(), 'inactivado_por_id' => $activo ? null : $actor->id,
                'version' => $version + 1,
            ])->save();
            $this->auditoria->registrarMaterial($activo ? 'material.reactivado' : 'material.inactivado', $material, $actor,
                $activo ? ['activo'] : ['activo', 'motivo'], [
                    'activo' => ['antes' => ! $activo, 'despues' => $activo], 'version' => ['antes' => $version, 'despues' => $version + 1],
                ]);

            return $material;
        });
    }

    /** Versión reducida: la infraestructura dueña del inventario, vigente y del área custodia (transición). */
    private function validarInfraestructura(?int $infraestructuraId, int $areaId): void
    {
        if ($infraestructuraId === null) {
            return;
        }
        $valida = InfraestructuraCritica::query()->whereKey($infraestructuraId)->where('area_id', $areaId)
            ->where('estado', '!=', EstadoInfraestructura::DadaDeBaja->value)->exists();
        if (! $valida) {
            throw ValidationException::withMessages(['infraestructura_id' => 'Selecciona una infraestructura vigente del área custodia.']);
        }
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array{nombre: string, unidad: string, area_id: int, proceso_id: ?int, almacen_id: ?int, controla_lotes: bool, ubicacion: ?string, descripcion: ?string, stock_minimo: ?string, punto_reorden: ?string}
     */
    private function normalizar(array $datos): array
    {
        $texto = fn (string $campo) => is_string($datos[$campo] ?? null) && trim($datos[$campo]) !== '' ? trim($datos[$campo]) : null;
        $nombre = $texto('nombre');
        if ($nombre === null || mb_strlen($nombre) < 3 || mb_strlen($nombre) > 150) {
            throw ValidationException::withMessages(['nombre' => 'Indica el nombre del material (de 3 a 150 caracteres).']);
        }
        $unidad = $texto('unidad');
        if ($unidad === null || ! preg_match(self::PATRON_UNIDAD, $unidad)) {
            throw ValidationException::withMessages(['unidad' => 'Indica la unidad de medida (por ejemplo, «unidades», «litros» o «metros»), sin cifras ni símbolos.']);
        }
        foreach (['ubicacion' => 150, 'descripcion' => 2000] as $campo => $maximo) {
            if (($valor = $texto($campo)) !== null && mb_strlen($valor) > $maximo) {
                throw ValidationException::withMessages([$campo => "Máximo {$maximo} caracteres."]);
            }
        }
        $cantidad = function (string $campo) use ($texto): ?string {
            $valor = $texto($campo);
            if ($valor === null) {
                return null;
            }
            if ($valor === '0' || preg_match('/^0(\.0{1,3})?$/', $valor)) {
                return '0.000';
            }

            return Dinero::cantidad($valor) ?? throw ValidationException::withMessages([$campo => 'Usa una cantidad con punto decimal y hasta 3 decimales (por ejemplo, 10 o 2.5).']);
        };
        $minimo = $cantidad('stock_minimo');
        $reorden = $cantidad('punto_reorden');
        if ($minimo !== null && $reorden !== null && Cantidades::mayorQue($minimo, $reorden)) {
            throw ValidationException::withMessages(['punto_reorden' => 'El punto de reorden no puede ser menor que el mínimo: el aviso debe llegar antes de quedar por debajo del mínimo.']);
        }
        $id = fn (string $campo): ?int => (is_int($datos[$campo] ?? null) || (is_string($datos[$campo] ?? null) && ctype_digit($datos[$campo]) && $datos[$campo] !== ''))
            ? (int) $datos[$campo] : null;

        return [
            'nombre' => $nombre,
            'unidad' => $unidad,
            'area_id' => $id('area_id') ?? throw ValidationException::withMessages(['area_id' => 'Selecciona el área que custodia el material.']),
            'proceso_id' => $id('proceso_id'),
            'almacen_id' => $id('almacen_id'),
            'infraestructura_id' => $id('infraestructura_id'),
            'controla_lotes' => filter_var($datos['controla_lotes'] ?? false, FILTER_VALIDATE_BOOL),
            'ubicacion' => $texto('ubicacion'),
            'descripcion' => $texto('descripcion'),
            'stock_minimo' => $minimo,
            'punto_reorden' => $reorden,
        ];
    }

    /** Almacén opcional: activo y de la misma área custodia. */
    private function validarAlmacen(?int $almacenId, int $areaId): void
    {
        if ($almacenId !== null && ! Almacen::query()->whereKey($almacenId)->where('area_id', $areaId)->where('activo', true)->exists()) {
            throw ValidationException::withMessages(['almacen_id' => 'Selecciona un almacén activo del área custodia, o deja el material sin almacén.']);
        }
    }

    /** Área activa a cargo del Supervisor (o cualquiera para el Administrador en revisión); proceso activo de esa área. */
    private function validarContexto(User $actor, int $areaId, ?int $procesoId): void
    {
        $area = Area::query()->find($areaId);
        if ($area === null || ! $area->activo) {
            throw ValidationException::withMessages(['area_id' => 'Selecciona un área activa.']);
        }
        // Versión reducida: también el Supervisor en funciones de una infraestructura vigente de esa área.
        $porInfraestructura = InfraestructuraCritica::query()->where('area_id', $area->id)->where('estado', '!=', EstadoInfraestructura::DadaDeBaja->value)
            ->whereIn('id', app(AlcanceInfraestructura::class)->gestionadas($actor) ?: [0])->exists();
        if ($actor->rolDefinido() !== Rol::Administrador && ! $actor->supervisaArea($area) && ! $porInfraestructura) {
            throw ValidationException::withMessages(['area_id' => 'Solo puedes custodiar materiales en las áreas o infraestructuras que tienes a cargo.']);
        }
        if ($procesoId === null) {
            return;
        }
        $proceso = Proceso::query()->whereKey($procesoId)->seleccionablesPara($actor)->first();
        if ($proceso === null || (int) $proceso->area_id !== $areaId) {
            throw ValidationException::withMessages(['proceso_id' => 'Selecciona un proceso activo del área custodia al que tengas acceso, o deja el material sin proceso.']);
        }
    }
}

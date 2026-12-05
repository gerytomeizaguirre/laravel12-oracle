<?php

namespace App\Actions\Inspecciones;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\Prioridad;
use App\Enums\ResultadoInspeccion;
use App\Enums\TipoPreguntaInspeccion;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\FotoInspeccion;
use App\Models\HallazgoInspeccion;
use App\Models\Inspeccion;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\PlantillaInspeccion;
use App\Models\PreguntaInspeccion;
use App\Models\Proceso;
use App\Models\RespuestaInspeccion;
use App\Models\Subarea;
use App\Models\User;
use App\Models\VersionPlantillaInspeccion;
use App\Support\ArchivosPrivados;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Fase 5 (mejora 2): registra y confirma una inspección en un solo paso, de forma idempotente por `token_envio`.
 *
 * - Contexto: proceso de su alcance → subárea opcional → activo opcional (D-01 §5); orden visible del mismo proceso
 *   y, opcionalmente, una actividad visible de esa orden (el Operador, solo las suyas).
 * - Versión: solo la versión vigente de una plantilla activa; si se publicó otra, se pide reabrir el formulario.
 * - Confirmación: actor de la sesión, instante del servidor y SHA-256 del contenido confirmado. No es firma
 *   manuscrita ni electrónica avanzada (pendiente de definir).
 * - No crea órdenes, tickets, sanciones ni cambia estados técnicos: los hallazgos son informativos.
 */
class RegistrarInspeccion
{
    public function __construct(private RegistrarAuditoria $auditoria, private RegistrarEnvioUnico $envios) {}

    /** @param array<int|string, list<UploadedFile>> $fotos fotos por id de pregunta */
    public function ejecutar(User $actor, array $datos, array $fotos): Inspeccion
    {
        return $this->envios->ejecutar(Inspeccion::class, $actor, $datos['token_envio'], function () use ($actor, $datos, $fotos) {
            $guardadas = [];
            try {
                return DB::transaction(fn () => $this->registrar($actor, $datos, $fotos, $guardadas));
            } catch (Throwable $e) {
                // Compensación: los archivos guardados de una transacción fallida no quedan huérfanos.
                ArchivosPrivados::eliminar(array_column($guardadas, 'ruta'));
                throw $e;
            }
        });
    }

    /** @param list<array<string, mixed>> $guardadas */
    private function registrar(User $actor, array $datos, array $fotos, array &$guardadas): Inspeccion
    {
        Gate::forUser($actor)->authorize('create', Inspeccion::class);
        [$proceso, $subarea, $activo] = $this->ubicacion($actor, $datos);
        [$operacion, $actividad] = $this->trabajo($actor, $datos, $proceso);
        $version = $this->version($datos, $activo);
        $mantenimiento = $this->mantenimiento($actor, $datos, $activo);
        $preguntas = $version->preguntas->keyBy('id');

        $respuestas = $this->respuestas($datos['respuestas'] ?? [], $preguntas, $fotos);
        $hallazgos = $this->hallazgos($datos['hallazgos'] ?? [], $respuestas);
        $noConformes = count(array_filter($respuestas, fn (array $r) => $r['conforme'] === false));
        $resultado = $noConformes > 0 || $hallazgos !== [] ? ResultadoInspeccion::NoConforme : ResultadoInspeccion::Conforme;

        foreach ($fotos as $preguntaId => $lista) {
            foreach ($lista as $archivo) {
                $sha256 = hash_file('sha256', $archivo->getRealPath());
                $guardadas[] = ArchivosPrivados::guardar($archivo, 'inspecciones/'.now()->format('Y/m'), "fotos.{$preguntaId}")
                    + ['pregunta_id' => (int) $preguntaId, 'sha256' => $sha256];
            }
        }

        $firmadaAt = CarbonImmutable::now('UTC')->startOfSecond();
        $inspeccion = (new Inspeccion)->forceFill([
            'codigo' => 'INS-'.strtoupper((string) Str::ulid()),
            'token_envio' => $datos['token_envio'],
            'plantilla_inspeccion_id' => $version->plantilla_inspeccion_id,
            'version_plantilla_inspeccion_id' => $version->id,
            'proceso_id' => $proceso->id, 'subarea_id' => $subarea?->id, 'activo_id' => $activo?->id,
            'operacion_id' => $operacion?->id, 'actividad_id' => $actividad?->id,
            'resultado' => $resultado,
            'observaciones' => filled($datos['observaciones'] ?? null) ? trim($datos['observaciones']) : null,
            'creado_por_id' => $actor->id,
            'firmada_at' => $firmadaAt,
        ]);
        $inspeccion->forceFill(['firma_hash' => self::huella($inspeccion, $respuestas, $hallazgos, $guardadas)])->save();
        if ($mantenimiento !== null) {
            // Permiso de trabajo (D-36): vínculo en tabla aparte; `inspecciones` es inmutable.
            DB::table('inspecciones_mantenimiento')->insert(['inspeccion_id' => $inspeccion->id, 'mantenimiento_id' => $mantenimiento->id, 'created_at' => now()]);
        }

        $idsRespuesta = [];
        foreach ($respuestas as $preguntaId => $respuesta) {
            $fila = (new RespuestaInspeccion)->forceFill(['inspeccion_id' => $inspeccion->id, 'pregunta_inspeccion_id' => $preguntaId]
                + array_intersect_key($respuesta, array_flip(['valor_si_no', 'valor_numero', 'valor_texto', 'conforme', 'comentario'])));
            $fila->save();
            $idsRespuesta[$preguntaId] = $fila->id;
        }
        foreach ($guardadas as $foto) {
            (new FotoInspeccion)->forceFill(['inspeccion_id' => $inspeccion->id, 'respuesta_inspeccion_id' => $idsRespuesta[$foto['pregunta_id']] ?? null,
                'ruta' => $foto['ruta'], 'nombre_original' => $foto['nombre_original'], 'mime' => $foto['mime'],
                'tamano' => $foto['tamano'], 'sha256' => $foto['sha256']])->save();
        }
        foreach ($hallazgos as $hallazgo) {
            (new HallazgoInspeccion)->forceFill(['inspeccion_id' => $inspeccion->id,
                'respuesta_inspeccion_id' => $hallazgo['pregunta_id'] ? ($idsRespuesta[$hallazgo['pregunta_id']] ?? null) : null,
                'descripcion' => $hallazgo['descripcion'], 'prioridad' => $hallazgo['prioridad']])->save();
        }

        $this->auditoria->registrarInspeccion('inspeccion.registrada', 'inspeccion', $inspeccion->id, $actor,
            ['codigo', 'plantilla_inspeccion_id', 'version', 'proceso_id', 'subarea_id', 'activo_id', 'operacion_id', 'actividad_id',
                'resultado', 'respuestas', 'hallazgos', 'fotos', 'firma'],
            ['codigo' => $inspeccion->codigo, 'plantilla_inspeccion_id' => $version->plantilla_inspeccion_id,
                'version_plantilla_id' => $version->id, 'version' => $version->numero, 'proceso_id' => $proceso->id,
                'subarea_id' => $subarea?->id, 'activo_id' => $activo?->id, 'operacion_id' => $operacion?->id,
                'actividad_id' => $actividad?->id, 'resultado' => $resultado->value, 'respuestas' => count($respuestas),
                'no_conformes' => $noConformes, 'hallazgos' => count($hallazgos), 'fotos' => count($guardadas),
                'firma_hash' => $inspeccion->firma_hash]);

        return $inspeccion;
    }

    /** @return array{0: Proceso, 1: ?Subarea, 2: ?Activo} */
    private function ubicacion(User $actor, array $datos): array
    {
        $proceso = Proceso::query()->seleccionablesPara($actor)->lockForUpdate()->find($datos['proceso_id']);
        if (! $proceso) {
            throw ValidationException::withMessages(['proceso_id' => 'Selecciona un proceso activo de tu alcance.']);
        }
        $subarea = null;
        if (($datos['subarea_id'] ?? null) !== null) {
            $subarea = Subarea::query()->seleccionablesPara($actor, $proceso)->lockForUpdate()->find($datos['subarea_id']);
            if (! $subarea) {
                throw ValidationException::withMessages(['subarea_id' => 'La subárea no pertenece al proceso o está inactiva.']);
            }
        }
        $activo = null;
        if (($datos['activo_id'] ?? null) !== null) {
            $activo = Activo::query()->seleccionablesPara($actor, $proceso)->lockForUpdate()->find($datos['activo_id']);
            if (! $activo || ($subarea && $activo->subarea_id !== null && (int) $activo->subarea_id !== (int) $subarea->id)) {
                throw ValidationException::withMessages(['activo_id' => 'El activo no está habilitado o no corresponde al proceso y la subárea.']);
            }
            if ($subarea === null && $activo->subarea_id !== null) {
                $subarea = Subarea::query()->seleccionablesPara($actor, $proceso)->find($activo->subarea_id);
                if (! $subarea) {
                    throw ValidationException::withMessages(['activo_id' => 'La subárea del activo no está disponible.']);
                }
            }
        }

        return [$proceso, $subarea, $activo];
    }

    /** @return array{0: ?Operacion, 1: ?Actividad} */
    private function trabajo(User $actor, array $datos, Proceso $proceso): array
    {
        $actividad = null;
        $operacionId = $datos['operacion_id'] ?? null;
        if (($datos['actividad_id'] ?? null) !== null) {
            $actividad = Actividad::query()->visiblePara($actor)->find($datos['actividad_id']);
            if (! $actividad || ($operacionId !== null && (int) $actividad->operacion_id !== (int) $operacionId)) {
                throw ValidationException::withMessages(['actividad_id' => 'La actividad no está disponible para tu cuenta o no pertenece a la orden.']);
            }
            $operacionId = $actividad->operacion_id;
        }
        if ($operacionId === null) {
            return [null, null];
        }
        $operacion = Operacion::query()->visiblePara($actor)->find($operacionId);
        if (! $operacion || (int) $operacion->proceso_id !== $proceso->id) {
            throw ValidationException::withMessages([$actividad ? 'actividad_id' : 'operacion_id' => 'La orden no está disponible para tu cuenta o no pertenece al proceso seleccionado.']);
        }

        return [$operacion, $actividad];
    }

    /**
     * Permiso de trabajo (D-36): la inspección puede vincularse a un mantenimiento abierto del mismo activo que el actor
     * puede ejecutar. El vínculo no forma parte de la huella de integridad.
     */
    private function mantenimiento(User $actor, array $datos, ?Activo $activo): ?Mantenimiento
    {
        if (($datos['mantenimiento_id'] ?? null) === null) {
            return null;
        }
        $mantenimiento = Mantenimiento::query()->lockForUpdate()->find($datos['mantenimiento_id']);
        if (! $mantenimiento || $activo === null || (int) $mantenimiento->activo_id !== (int) $activo->id
            || $mantenimiento->estado->cerrado() || ! Gate::forUser($actor)->allows('ejecutar', $mantenimiento)) {
            throw ValidationException::withMessages(['mantenimiento_id' => 'El mantenimiento no está disponible para tu cuenta, ya cerró o no corresponde al activo inspeccionado.']);
        }

        return $mantenimiento;
    }

    private function version(array $datos, ?Activo $activo): VersionPlantillaInspeccion
    {
        $version = VersionPlantillaInspeccion::query()->with('preguntas')->find($datos['version_plantilla_id']);
        $plantilla = $version ? PlantillaInspeccion::query()->lockForUpdate()->find($version->plantilla_inspeccion_id) : null;
        if (! $plantilla || ! $plantilla->activa) {
            throw ValidationException::withMessages(['version_plantilla_id' => 'La plantilla de inspección no está disponible.']);
        }
        if ($plantilla->version_actual !== $version->numero) {
            throw ValidationException::withMessages(['version_plantilla_id' => "La plantilla se actualizó a la versión {$plantilla->version_actual}. Vuelve a abrir el formulario para usar la versión vigente."]);
        }
        if ($plantilla->tipo_activo_id !== null && (int) $activo?->tipo_activo_id !== (int) $plantilla->tipo_activo_id) {
            throw ValidationException::withMessages(['activo_id' => 'Esta plantilla exige un activo de su tipo.']);
        }

        return $version;
    }

    /**
     * @param  Collection<int, PreguntaInspeccion>  $preguntas
     * @return array<int, array<string, mixed>>
     */
    private function respuestas(array $entrada, $preguntas, array $fotos): array
    {
        $ajenas = array_diff(array_map('intval', array_keys($entrada + $fotos)), $preguntas->keys()->all());
        if ($ajenas !== []) {
            throw ValidationException::withMessages(['respuestas' => 'Hay respuestas que no corresponden a la versión de la plantilla. Vuelve a abrir el formulario.']);
        }
        $errores = [];
        $resultado = [];
        foreach ($preguntas as $id => $pregunta) {
            $texto = trim((string) ($entrada[$id]['valor'] ?? ''));
            $valor = null;
            $campo = ['valor_si_no' => null, 'valor_numero' => null, 'valor_texto' => null];
            if ($texto !== '') {
                switch ($pregunta->tipo) {
                    case TipoPreguntaInspeccion::SiNo:
                        if (! in_array($texto, ['si', 'no'], true)) {
                            $errores["respuestas.{$id}.valor"] = 'Responde Sí o No.';
                            break;
                        }
                        $valor = $campo['valor_si_no'] = $texto === 'si';
                        break;
                    case TipoPreguntaInspeccion::Medicion:
                        $numero = str_replace(',', '.', $texto);
                        if (! is_numeric($numero) || abs((float) $numero) > 9999999999 || preg_match('/\.\d{5,}$/', $numero)) {
                            $errores["respuestas.{$id}.valor"] = 'Indica un número con hasta 4 decimales.';
                            break;
                        }
                        $valor = $campo['valor_numero'] = $numero;
                        break;
                    case TipoPreguntaInspeccion::Texto:
                        $valor = $campo['valor_texto'] = $texto;
                        break;
                }
            } elseif ($pregunta->obligatoria) {
                $errores["respuestas.{$id}.valor"] = 'Esta pregunta es obligatoria.';
            }
            $nFotos = count($fotos[$id] ?? []);
            if ($pregunta->requiere_foto && $valor !== null && $nFotos === 0) {
                $errores["fotos.{$id}"] = 'Esta pregunta requiere al menos una foto.';
            }
            if ($valor === null && $nFotos > 0) {
                $errores["fotos.{$id}"] = 'Responde la pregunta antes de adjuntar fotos.';
            }
            $comentario = trim((string) ($entrada[$id]['comentario'] ?? ''));
            if ($valor !== null || $comentario !== '') {
                $resultado[$id] = $campo + ['conforme' => $pregunta->evaluar($valor), 'comentario' => $comentario === '' ? null : $comentario];
            }
        }
        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }

        return $resultado;
    }

    /** @return list<array{descripcion: string, prioridad: Prioridad, pregunta_id: ?int}> */
    private function hallazgos(array $entrada, array $respuestas): array
    {
        return array_map(function (array $fila, int $i) use ($respuestas) {
            $preguntaId = isset($fila['pregunta_id']) && $fila['pregunta_id'] !== null ? (int) $fila['pregunta_id'] : null;
            if ($preguntaId !== null && ! array_key_exists($preguntaId, $respuestas)) {
                throw ValidationException::withMessages(["hallazgos.{$i}.pregunta_id" => 'Asocia el hallazgo a una pregunta respondida de esta plantilla, o déjalo sin pregunta.']);
            }

            return ['descripcion' => trim($fila['descripcion']), 'prioridad' => Prioridad::from($fila['prioridad']), 'pregunta_id' => $preguntaId];
        }, array_values($entrada), array_keys(array_values($entrada)));
    }

    /**
     * Huella SHA-256 del contenido confirmado: contexto, versión, respuestas, hallazgos, fotos (por su SHA-256), actor e
     * instante. Permite comprobar después que el registro no cambió; no es un sello criptográfico externo.
     */
    public static function huella(Inspeccion $inspeccion, array $respuestas, array $hallazgos, array $fotos): string
    {
        ksort($respuestas);
        $contenido = [
            'codigo' => $inspeccion->codigo,
            'version_plantilla_inspeccion_id' => $inspeccion->version_plantilla_inspeccion_id,
            'contexto' => [$inspeccion->proceso_id, $inspeccion->subarea_id, $inspeccion->activo_id, $inspeccion->operacion_id, $inspeccion->actividad_id],
            'respuestas' => array_map(fn (array $r) => [$r['valor_si_no'], $r['valor_numero'] === null ? null : PreguntaInspeccion::numero($r['valor_numero']),
                $r['valor_texto'], $r['conforme'], $r['comentario']], $respuestas),
            'hallazgos' => array_map(fn (array $h) => [$h['descripcion'], $h['prioridad'] instanceof Prioridad ? $h['prioridad']->value : $h['prioridad'], $h['pregunta_id']], $hallazgos),
            'fotos' => array_map(fn (array $f) => [$f['pregunta_id'], $f['sha256']], $fotos),
            'observaciones' => $inspeccion->observaciones,
            'resultado' => $inspeccion->resultado instanceof ResultadoInspeccion ? $inspeccion->resultado->value : $inspeccion->resultado,
            'actor' => $inspeccion->creado_por_id,
            'firmada_at' => CarbonImmutable::parse($inspeccion->firmada_at)->utc()->format('Y-m-d\TH:i:s\Z'),
        ];

        return hash('sha256', json_encode($contenido, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Recalcula la huella desde lo persistido; para comprobar la integridad en la ficha. */
    public static function huellaPersistida(Inspeccion $inspeccion): string
    {
        $inspeccion->loadMissing(['respuestas', 'hallazgos.respuesta', 'fotos.respuesta']);
        $respuestas = $inspeccion->respuestas->mapWithKeys(fn (RespuestaInspeccion $r) => [$r->pregunta_inspeccion_id => [
            'valor_si_no' => $r->valor_si_no, 'valor_numero' => $r->valor_numero, 'valor_texto' => $r->valor_texto,
            'conforme' => $r->conforme, 'comentario' => $r->comentario]])->all();
        $hallazgos = $inspeccion->hallazgos->sortBy('id')->map(fn (HallazgoInspeccion $h) => ['descripcion' => $h->descripcion,
            'prioridad' => $h->prioridad, 'pregunta_id' => $h->respuesta?->pregunta_inspeccion_id])->values()->all();
        $fotos = $inspeccion->fotos->sortBy('id')->map(fn (FotoInspeccion $f) => ['pregunta_id' => $f->respuesta?->pregunta_inspeccion_id,
            'sha256' => $f->sha256])->values()->all();

        return self::huella($inspeccion, $respuestas, $hallazgos, $fotos);
    }
}

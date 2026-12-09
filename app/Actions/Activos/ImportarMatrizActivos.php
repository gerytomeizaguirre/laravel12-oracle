<?php

namespace App\Actions\Activos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Criticidad;
use App\Enums\DisparadorMantenimiento;
use App\Enums\EstadoInfraestructura;
use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\EstadoTecnico;
use App\Enums\PeriodicidadMantenimiento;
use App\Enums\Rol;
use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use App\Models\EventoMantenimiento;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\TareaTrabajo;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * Plan v4: importa la «Matriz de activos críticos» (planilla .xlsx, hoja «Ruta de trabajo»).
 *
 * Lectura por contenido, no por celdas combinadas: la columna A abre un proceso crítico (→ infraestructura crítica), la B
 * un activo, la C es una actividad (→ tarea) y la D su período. Las actividades que empiezan por Control, Recepción,
 * Verificación, Registro, Archivo, Análisis o Reunión son pasos de apoyo: se suman al plan de la actividad principal
 * anterior y toman su período (uno solo, decisión del usuario). Cada actividad principal es un mantenimiento preventivo
 * «Planificado» (sin responsable: el Supervisor lo asigna y lo aprueba). Sin período → «Pendiente información».
 *
 * Volver a importar reutiliza por nombre lo que ya existe (infraestructura, tipo, activo, plan y tarea): no duplica.
 * Solo el Administrador; todo en una transacción y auditado.
 */
class ImportarMatrizActivos
{
    public const APOYO = '/^(control|recepci[oó]n|verificaci[oó]n|registro|archivo|an[aá]lisis|reuni[oó]n)\b/iu';

    public function __construct(private RegistrarAuditoria $auditoria) {}

    /**
     * @return array{procesos: list<array{nombre: string, activos: list<array{nombre: string, planes: list<array{nombre: string, periodo: string, pasos: list<string>}>}>}>,
     *     advertencias: list<string>, conteos: array<string, int>}
     */
    public function leer(string $ruta): array
    {
        $lector = new Reader;
        try {
            $lector->open($ruta);
        } catch (Throwable) {
            throw ValidationException::withMessages(['archivo' => 'No se pudo leer el archivo: sube una planilla .xlsx válida.']);
        }
        $procesos = [];
        $advertencias = [];
        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                $encabezado = false;
                $p = $a = null;
                $numero = 0;
                foreach ($hoja->getRowIterator() as $fila) {
                    $numero++;
                    $v = array_map(fn ($c) => trim(preg_replace('/\s+/u', ' ', (string) $c)), array_slice(array_pad($fila->toArray(), 5, ''), 0, 5));
                    if (! $encabezado) {
                        $encabezado = mb_strtoupper($v[0]) === 'PROCESOS CRÍTICOS' || mb_strtoupper($v[0]) === 'PROCESOS CRITICOS';

                        continue;
                    }
                    if (implode('', $v) === '' || ctype_digit(str_replace(' ', '', $v[0].$v[1].$v[2]))) {
                        continue; // filas vacías y la fila de semanas 1–4
                    }
                    if ($v[0] !== '') {
                        $procesos[] = ['nombre' => mb_substr($v[0], 0, 150), 'activos' => []];
                        $p = array_key_last($procesos);
                        $a = null;
                    }
                    if ($p === null) {
                        $advertencias[] = "Fila {$numero}: actividad sin proceso crítico, se omite.";

                        continue;
                    }
                    if ($v[1] !== '') {
                        $procesos[$p]['activos'][] = ['nombre' => mb_substr($v[1], 0, 150), 'planes' => []];
                        $a = array_key_last($procesos[$p]['activos']);
                    }
                    if ($a === null || $v[2] === '') {
                        continue;
                    }
                    $planes = &$procesos[$p]['activos'][$a]['planes'];
                    if (preg_match(self::APOYO, $v[2]) && $planes !== []) {
                        $planes[array_key_last($planes)]['pasos'][] = mb_substr($v[2], 0, 255);
                    } else {
                        $planes[] = ['nombre' => mb_substr($v[2], 0, 150), 'periodo' => mb_substr($v[3], 0, 120), 'pasos' => []];
                    }
                    unset($planes);
                }
                break; // solo la primera hoja («Ruta de trabajo»)
            }
        } finally {
            $lector->close();
        }
        if ($procesos === []) {
            throw ValidationException::withMessages(['archivo' => 'No se encontró la matriz: la primera hoja debe tener el encabezado «PROCESOS CRÍTICOS».']);
        }

        $conteos = ['infraestructuras' => count($procesos), 'activos' => 0, 'planes' => 0, 'tareas' => 0, 'pendientes' => 0];
        foreach ($procesos as $proceso) {
            foreach ($proceso['activos'] as $activo) {
                $conteos['activos']++;
                $pasos = array_sum(array_map(fn ($pl) => count($pl['pasos']), $activo['planes']));
                if ($activo['planes'] === []) {
                    $advertencias[] = "«{$activo['nombre']}» no tiene actividades.";
                } elseif ($pasos < 7) {
                    $advertencias[] = "«{$activo['nombre']}» tiene {$pasos} paso(s) de apoyo (los demás activos tienen 7).";
                }
                foreach ($activo['planes'] as $plan) {
                    $conteos['planes']++;
                    $conteos['tareas'] += 1 + count($plan['pasos']);
                    if (self::periodo($plan['periodo'])['periodicidad'] === PeriodicidadMantenimiento::Pendiente) {
                        $conteos['pendientes']++;
                    }
                }
            }
        }

        return ['procesos' => $procesos, 'advertencias' => $advertencias, 'conteos' => $conteos];
    }

    /**
     * Período de la planilla → periodicidad del sistema (el texto se conserva tal cual para la matriz).
     *
     * @return array{periodicidad: PeriodicidadMantenimiento, dias_semana: ?string, disparador: DisparadorMantenimiento, intervalo_uso: ?string}
     */
    public static function periodo(string $texto): array
    {
        $t = mb_strtolower(trim($texto));
        $r = ['periodicidad' => PeriodicidadMantenimiento::Pendiente, 'dias_semana' => null, 'disparador' => DisparadorMantenimiento::Tiempo, 'intervalo_uso' => null];
        if ($t === '' || str_contains($t, 'pendiente')) {
            return $r;
        }
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(hrs?|horas?|km|kil[oó]metros?)/u', $t, $uso)) {
            $r['disparador'] = DisparadorMantenimiento::TiempoOUso;
            $r['intervalo_uso'] = str_replace(',', '.', $uso[1]);
        }
        $r['periodicidad'] = match (true) {
            str_contains($t, 'dos veces por semana') => PeriodicidadMantenimiento::DiasSemana,
            str_contains($t, 'quincenal') => PeriodicidadMantenimiento::Quincenal,
            str_contains($t, 'semanal') => PeriodicidadMantenimiento::Semanal,
            // «Cuatrimestral / Mensual» (aires acondicionados): solo mensual, por decisión del usuario.
            str_contains($t, 'mensual') && ! str_contains($t, 'bimensual') && ! str_contains($t, 'trimestral') && ! str_contains($t, 'semestral') => PeriodicidadMantenimiento::Mensual,
            str_contains($t, 'bimensual') || str_contains($t, 'bimestral') || str_contains($t, 'cada dos meses') || str_contains($t, 'cada 2 meses') => PeriodicidadMantenimiento::Bimestral,
            str_contains($t, 'cuatrimestral') => PeriodicidadMantenimiento::Cuatrimestral,
            str_contains($t, 'trimestral') => PeriodicidadMantenimiento::Trimestral,
            str_contains($t, 'semestral') || str_contains($t, 'cada 6 meses') || str_contains($t, 'cada seis meses') => PeriodicidadMantenimiento::Semestral,
            str_contains($t, 'anual') => PeriodicidadMantenimiento::Anual,
            default => PeriodicidadMantenimiento::Pendiente,
        };
        if (str_contains($t, 'cuatrimestral') && str_contains($t, 'mensual') && ! str_contains($t, 'bimensual')) {
            $r['periodicidad'] = PeriodicidadMantenimiento::Mensual;
        }
        if ($r['periodicidad'] === PeriodicidadMantenimiento::DiasSemana) {
            $r['dias_semana'] = '1,4'; // lunes y jueves (editable en el plan)
        }

        return $r;
    }

    /** @return array<string, int> creados y reutilizados */
    public function importar(User $actor, array $estructura): array
    {
        if (! $actor->puedeAcceder() || $actor->rolDefinido() !== Rol::Administrador) {
            throw new AuthorizationException('Solo el Administrador importa la matriz de activos críticos.');
        }

        return DB::transaction(function () use ($actor, $estructura) {
            $r = ['infraestructuras' => 0, 'activos' => 0, 'tipos' => 0, 'planes' => 0, 'tareas' => 0, 'reutilizados' => 0];
            $hoy = CarbonImmutable::now(Zona::ZONA)->startOfDay();
            foreach ($estructura['procesos'] as $proceso) {
                $infra = InfraestructuraCritica::query()->where('nombre', $proceso['nombre'])->lockForUpdate()->first();
                if ($infra === null) {
                    $infra = (new InfraestructuraCritica)->forceFill(['codigo' => $this->codigoLibre(InfraestructuraCritica::class, 'INF-', 2),
                        'nombre' => $proceso['nombre'], 'criticidad' => Criticidad::Alta->value, 'estado' => EstadoInfraestructura::Operativa->value,
                        'descripcion' => 'Proceso crítico importado de la matriz de activos críticos.', 'creado_por_id' => $actor->id]);
                    $infra->save();
                    $this->auditoria->registrarInfraestructura('infraestructura.importada', $infra, $actor, ['estado'], ['estado' => ['antes' => null, 'despues' => $infra->estado]]);
                    $r['infraestructuras']++;
                } else {
                    $r['reutilizados']++;
                }
                foreach ($proceso['activos'] as $datosActivo) {
                    $nombreTipo = trim(preg_split('/\s+-\s+/u', $datosActivo['nombre'])[0]);
                    $tipo = TipoActivo::query()->where('nombre', $nombreTipo)->first();
                    if ($tipo === null) {
                        $tipo = (new TipoActivo)->forceFill(['codigo' => $this->codigoLibre(TipoActivo::class, 'TA-', 3), 'nombre' => mb_substr($nombreTipo, 0, 150),
                            'activo' => true, 'creado_por_id' => $actor->id]);
                        $tipo->save();
                        $this->auditoria->registrarActivos('tipo_activo.importado', $tipo, $actor, ['codigo', 'nombre']);
                        $r['tipos']++;
                    }
                    $activo = Activo::query()->where('infraestructura_id', $infra->id)->where('nombre', $datosActivo['nombre'])->first();
                    if ($activo === null) {
                        $activo = (new Activo)->forceFill(['codigo' => $this->codigoLibre(Activo::class, 'ACT-', 4), 'nombre' => $datosActivo['nombre'],
                            'tipo_activo_id' => $tipo->id, 'infraestructura_id' => $infra->id, 'estado_tecnico' => EstadoTecnico::Operativo->value,
                            'activo' => true, 'creado_por_id' => $actor->id]);
                        $activo->save();
                        $this->auditoria->registrarActivos('activo.importado', $activo, $actor, ['codigo', 'nombre', 'tipo_activo_id', 'infraestructura_id'],
                            ['codigo' => ['antes' => null, 'despues' => $activo->codigo], 'infraestructura_id' => ['antes' => null, 'despues' => $infra->id]]);
                        $r['activos']++;
                    }
                    foreach ($datosActivo['planes'] as $plan) {
                        $this->plan($actor, $activo, $plan, $hoy, $r);
                    }
                }
            }

            return $r;
        });
    }

    private function plan(User $actor, Activo $activo, array $plan, CarbonImmutable $hoy, array &$r): void
    {
        $periodo = self::periodo($plan['periodo']);
        $texto = $periodo['periodicidad'] === PeriodicidadMantenimiento::Pendiente ? 'Pendiente información' : $plan['periodo'];
        $m = Mantenimiento::query()->where('activo_id', $activo->id)->where('nombre', $plan['nombre'])->where('tipo', TipoMantenimiento::Preventivo->value)
            ->orderByDesc('id')->first();
        if ($m === null) {
            $inicio = $periodo['periodicidad'] === PeriodicidadMantenimiento::DiasSemana
                ? ($periodo['periodicidad']->fechas($hoy, $hoy->addDays(7), 1, [1, 4])[0] ?? $hoy) : $hoy;
            $m = (new Mantenimiento)->forceFill([
                'activo_id' => $activo->id, 'tipo' => TipoMantenimiento::Preventivo, 'nombre' => $plan['nombre'],
                'descripcion' => 'Plan importado de la matriz de activos críticos.', 'periodicidad' => $periodo['periodicidad'],
                'periodo_texto' => $texto, 'dias_semana' => $periodo['dias_semana'], 'disparador' => $periodo['disparador'],
                'intervalo_uso' => $periodo['intervalo_uso'], 'fecha_programada' => $inicio->toDateString(),
                // Planificado: el Supervisor de la infraestructura asigna responsables y lo aprueba.
                'supervisor_id' => $actor->id, 'responsable_id' => null, 'estado' => EstadoMantenimiento::Programado, 'creado_por_id' => $actor->id,
            ]);
            $m->save();
            $m->forceFill(['codigo' => sprintf('MNT-%06d', $m->id)])->save();
            EventoMantenimiento::registrar($actor, 'mantenimiento.programado', 'Importado de la matriz de activos críticos · '.$texto, ['mantenimiento_id' => $m->id]);
            $r['planes']++;
        } else {
            $r['reutilizados']++;
        }
        foreach ([$plan['nombre'], ...$plan['pasos']] as $descripcion) {
            if (TareaTrabajo::query()->where('mantenimiento_id', $m->id)->where('descripcion', $descripcion)->exists()) {
                continue;
            }
            $tarea = (new TareaTrabajo)->forceFill(['mantenimiento_id' => $m->id, 'descripcion' => $descripcion, 'responsable_id' => null,
                'fecha_prevista' => $m->fecha_programada->toDateString(), 'estado' => EstadoTareaTrabajo::Pendiente, 'creado_por_id' => $actor->id,
                'ejecutor' => 'propio', 'periodo_texto' => $texto]);
            $tarea->save();
            $r['tareas']++;
        }
    }

    /** Primer código libre con prefijo y ancho fijos (nunca count()+1: los huecos y los ya usados se respetan). */
    private function codigoLibre(string $modelo, string $prefijo, int $ancho): string
    {
        $usados = $modelo::query()->where('codigo', 'like', $prefijo.'%')->pluck('codigo')->flip();
        for ($n = 1; ; $n++) {
            $codigo = $prefijo.str_pad((string) $n, $ancho, '0', STR_PAD_LEFT);
            if (! isset($usados[$codigo])) {
                return $codigo;
            }
        }
    }
}

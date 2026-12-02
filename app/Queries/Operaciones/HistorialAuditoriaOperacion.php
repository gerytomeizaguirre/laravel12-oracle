<?php

namespace App\Queries\Operaciones;

use App\Enums\EstadoAutorizacion;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\OrigenCorrectivo;
use App\Enums\Prioridad;
use App\Enums\ResultadoIntervencion;
use App\Enums\TipoAutorizacion;
use App\Enums\TipoIntervencion;
use App\Models\Activo;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use App\Support\Seguridad\ProyeccionAuditoriaEconomica;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class HistorialAuditoriaOperacion
{
    public const ETIQUETAS = [
        'operacion.creada' => 'Operación registrada',
        'operacion.actualizada' => 'Datos de la operación modificados',
        'operacion.estado_cambiado' => 'Cambio de estado',
        'operacion.autorizacion_solicitada' => 'Autorización solicitada',
        'operacion.autorizacion_decidida' => 'Decisión de autorización',
        'operacion.recepcion_solicitada' => 'Recepción técnica solicitada',
        'operacion.recepcion_decidida' => 'Decisión de recepción técnica',
        'operacion.recepcion_anulada' => 'Recepción técnica anulada al cancelar',
        'operacion.intervencion_registrada' => 'Intervención técnica registrada',
        'operacion.intervencion_corregida' => 'Intervención técnica corregida',
        'operacion.correctivo_registrado' => 'Mantenimiento correctivo registrado',
    ];

    /** M6.3: nombres legibles de los campos de la intervención (los textos se consultan en la propia intervención). */
    private const CAMPOS_INTERVENCION = [
        'activo_id' => 'activo', 'tipo' => 'tipo', 'resultado' => 'resultado', 'inicio_real' => 'inicio real', 'fin_real' => 'finalización real',
        'ejecutor_id' => 'responsable de ejecución', 'indisponibilidad_minutos' => 'indisponibilidad', 'falla_detectada' => 'falla detectada', 'diagnostico' => 'diagnóstico',
        'trabajo_realizado' => 'trabajo realizado', 'observaciones' => 'observaciones', 'recomendaciones' => 'recomendaciones',
        'periodo_indisponibilidad_id' => 'período de indisponibilidad',
    ];

    private const CAMPOS = [
        'nombre' => 'nombre', 'objetivo' => 'objetivo', 'descripcion' => 'descripción',
    ];

    /**
     * M5.2: con $lector, el contexto (proceso, subárea, activo) se resuelve solo para procesos que el lector
     * puede consultar; si no, se indica sin nombres. Sin $lector no se muestra el contexto.
     *
     * @return Collection<int, object{etiqueta: string, detalle: ?string, actor: ?string, fecha: Carbon}>
     */
    public function recientes(Operacion $operacion, int $limite = 15, ?User $lector = null): Collection
    {
        $eventos = DB::table('eventos_auditoria as e')
            ->leftJoin('users as a', 'a.id', '=', 'e.actor_id')
            ->where('e.entidad_tipo', 'operacion')->where('e.entidad_id', $operacion->id)
            ->orderByDesc('e.created_at')->orderByDesc('e.id')
            ->limit($limite)
            ->get(['e.accion', 'e.campos', 'e.valores', 'e.created_at', 'a.name as actor'])
            ->map(fn (object $e) => $lector ? app(ProyeccionAuditoriaEconomica::class)->para($lector, $e) : $e);

        // Nombres resueltos al mostrar; la bitácora solo guarda identificadores.
        $valores = $eventos->map(fn (object $e) => json_decode((string) $e->valores, true) ?: []);
        $idsUsuarios = $valores->flatMap(fn (array $v) => array_values($v['supervisor_id'] ?? []))->filter(fn ($id) => is_int($id))->unique();
        $idsAreas = $valores->flatMap(fn (array $v) => array_values($v['area_id'] ?? []))->filter(fn ($id) => is_int($id))->unique();
        $personas = $idsUsuarios->isEmpty() ? collect() : User::query()->whereKey($idsUsuarios)->pluck('name', 'id');
        $areas = $idsAreas->isEmpty() ? collect() : Area::query()->whereKey($idsAreas)->get(['id', 'codigo', 'nombre'])->mapWithKeys(fn (Area $a) => [$a->id => $a->etiqueta()]);
        $contexto = $lector ? $this->contexto($valores, $lector) : null;

        return $eventos->map(fn (object $e) => (object) [
            'etiqueta' => $e->accion === 'economia.actividad' ? 'Actuación económica' : (self::ETIQUETAS[$e->accion] ?? $e->accion),
            'detalle' => $this->detalle($e, $personas, $areas, $contexto),
            'actor' => $e->actor,
            'fecha' => Carbon::parse($e->created_at),
        ]);
    }

    /**
     * Etiquetas del contexto citado en los eventos: código y nombre si el proceso es visible para el lector
     * (aunque esté inactivo); en otro caso, un texto genérico sin nombres.
     *
     * @return array{proceso_id: array<int, string>, subarea_id: array<int, string>, activo_id: array<int, string>}
     */
    private function contexto(Collection $valores, User $lector): array
    {
        $ids = fn (string $campo) => $valores->flatMap(fn (array $v) => array_values($v[$campo] ?? []))->filter(fn ($id) => is_int($id))->unique()->all();
        $visibles = Proceso::query()->visiblePara($lector)->pluck('id')->flip();
        $etiquetar = fn ($fila, int $proceso) => isset($visibles[$proceso]) ? $fila->codigo.' · '.$fila->nombre : 'fuera de tu alcance';

        return [
            'proceso_id' => Proceso::query()->whereKey($ids('proceso_id'))->get(['id', 'codigo', 'nombre'])->mapWithKeys(fn ($p) => [$p->id => $etiquetar($p, $p->id)])->all(),
            'subarea_id' => Subarea::query()->whereKey($ids('subarea_id'))->get(['id', 'proceso_id', 'codigo', 'nombre'])->mapWithKeys(fn ($s) => [$s->id => $etiquetar($s, (int) $s->proceso_id)])->all(),
            'activo_id' => Activo::query()->whereKey($ids('activo_id'))->get(['id', 'proceso_id', 'codigo', 'nombre'])->mapWithKeys(fn ($a) => [$a->id => $etiquetar($a, (int) $a->proceso_id)])->all(),
        ];
    }

    private function detalle(object $evento, Collection $personas, Collection $areas, ?array $contexto = null): ?string
    {
        $v = json_decode((string) $evento->valores, true) ?: [];
        $creada = $evento->accion === 'operacion.creada';
        $partes = [];
        $cambio = fn (string $campo, callable $texto) => $creada
            ? $texto($v[$campo]['despues'] ?? null)
            : $texto($v[$campo]['antes'] ?? null).' → '.$texto($v[$campo]['despues'] ?? null);

        if (isset($v['estado'])) {
            $partes[] = 'Estado: '.$cambio('estado', fn ($e) => EstadoOperacion::tryFrom((string) $e)?->etiqueta() ?? 'sin estado');
        }
        if (isset($v['area_id'])) {
            $partes[] = 'Área: '.$cambio('area_id', fn ($id) => $areas[$id] ?? 'sin área');
        }
        if (isset($v['supervisor_id'])) {
            $partes[] = 'Supervisor: '.$cambio('supervisor_id', fn ($id) => $personas[$id] ?? 'sin supervisor');
        }
        if (isset($v['prioridad'])) {
            $partes[] = 'Prioridad: '.$cambio('prioridad', fn ($p) => Prioridad::tryFrom((string) $p)?->etiqueta() ?? '—');
        }
        if ($contexto !== null) {
            foreach (['proceso_id' => ['Proceso', 'sin proceso'], 'subarea_id' => ['Subárea', 'sin subárea'], 'activo_id' => ['Activo', 'sin activo']] as $campo => [$texto, $vacio]) {
                if (array_key_exists($campo, $v)) {
                    $partes[] = $texto.': '.$cambio($campo, fn ($id) => $id === null ? $vacio : ($contexto[$campo][$id] ?? 'no disponible'));
                }
            }
        }
        foreach (['fecha_inicio' => 'Inicio', 'fecha_limite' => 'Fecha límite'] as $campo => $texto) {
            if (isset($v[$campo])) {
                $partes[] = $texto.': '.$cambio($campo, fn ($f) => $f ? Carbon::parse($f)->format('d/m/Y') : '—');
            }
        }
        // M5.3: solicitudes y decisiones de autorización (identificadores y estados; motivos en la propia solicitud).
        if (isset($v['solicitud_numero'])) {
            $tipo = TipoAutorizacion::tryFrom((string) ($v['solicitud_tipo'] ?? ''))?->etiqueta() ?? 'Autorización';
            $partes[] = $tipo.', solicitud n.º '.$v['solicitud_numero'];
        }
        if (isset($v['autorizacion'])) {
            $partes[] = 'Estado de autorización: '.$cambio('autorizacion', fn ($e) => EstadoAutorizacion::tryFrom((string) $e)?->etiqueta() ?? '—');
        }
        if (isset($v['solicitud_estado'])) {
            $partes[] = 'Resultado: '.(EstadoSolicitudAutorizacion::tryFrom((string) ($v['solicitud_estado']['despues'] ?? ''))?->etiqueta() ?? '—');
        }
        // M5.4: recepciones técnicas (número y resultado; observaciones y motivos en la propia recepción).
        if (isset($v['recepcion_numero'])) {
            $partes[] = 'Recepción n.º '.$v['recepcion_numero'];
        }
        if (isset($v['recepcion_estado'])) {
            $partes[] = 'Resultado: '.(EstadoRecepcion::tryFrom((string) ($v['recepcion_estado']['despues'] ?? ''))?->etiqueta() ?? '—');
        }
        // M6.3: intervención (revisión, tipo y resultado; diagnóstico, trabajo y motivo quedan en la propia revisión).
        if (isset($v['intervencion_revision'])) {
            $registro = $evento->accion === 'operacion.intervencion_registrada';
            $partes[] = 'Revisión '.($v['intervencion_revision']['despues'] ?? '—');
            $texto = fn (string $clave, callable $etiqueta) => $registro
                ? $etiqueta($v[$clave]['despues'] ?? null)
                : $etiqueta($v[$clave]['antes'] ?? null).' → '.$etiqueta($v[$clave]['despues'] ?? null);
            if (isset($v['tipo_intervencion'])) {
                $partes[] = 'Tipo: '.$texto('tipo_intervencion', fn ($t) => TipoIntervencion::tryFrom((string) $t)?->etiqueta() ?? '—');
            }
            if (isset($v['resultado_intervencion'])) {
                $partes[] = 'Resultado: '.$texto('resultado_intervencion', fn ($r) => ResultadoIntervencion::tryFrom((string) $r)?->etiqueta() ?? '—');
            }
            if (! $registro) {
                $corregidos = array_intersect_key(self::CAMPOS_INTERVENCION, array_flip(json_decode((string) $evento->campos, true) ?: []));
                if ($corregidos !== []) {
                    $partes[] = 'Campos corregidos: '.implode(', ', $corregidos);
                }
            }
        }
        // M6.4: reporte correctivo (origen e instante; el texto de la falla queda en el propio reporte).
        if (isset($v['origen_correctivo'])) {
            $partes[] = 'Origen: '.(OrigenCorrectivo::tryFrom((string) $v['origen_correctivo'])?->etiqueta() ?? '—');
            if (isset($v['fecha_reporte'])) {
                $partes[] = 'Falla reportada el '.Carbon::parse($v['fecha_reporte'], 'UTC')->timezone(Operacion::ZONA)->format('d/m/Y H:i');
            }
        }
        if ($evento->accion === 'operacion.actualizada') {
            $otros = array_intersect_key(self::CAMPOS, array_flip(json_decode((string) $evento->campos, true) ?: []));
            if ($otros !== []) {
                $partes[] = 'Campos: '.implode(', ', $otros);
            }
        }

        return $partes === [] ? null : implode('. ', $partes);
    }
}

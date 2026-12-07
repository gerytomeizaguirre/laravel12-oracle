<?php

namespace Database\Seeders;

use App\Actions\Mantenimientos\GestionReportesPublicos;
use App\Actions\Presupuestos\GestionPresupuestoAnual;
use App\Actions\Tickets\GestionTickets;
use App\Models\Activo;
use App\Models\Area;
use App\Models\EventoMantenimiento;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\MovimientoPresupuesto;
use App\Models\Proceso;
use App\Models\ReportePublico;
use App\Models\Ticket;
use App\Models\TipoActivo;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Cobertura académica aditiva: nunca modifica ni elimina expedientes anteriores. */
class DemoCoberturaSeeder extends Seeder
{
    use CreaProyectosDemo;

    public function run(): void
    {
        if (app()->environment('production') || ! config('demo.seed_autorizado')) {
            throw new RuntimeException('La carga demostrativa requiere un entorno no productivo y autorización explícita.');
        }
        $hoy = CarbonImmutable::now('America/Tegucigalpa')->startOfDay();
        $admin = User::query()->where('email', 'admin@demo.sigo')->firstOrFail();
        $supervisor = User::query()->where('email', 'supervisor@demo.sigo')->firstOrFail();
        $operador = User::query()->where('email', 'operador@demo.sigo')->firstOrFail();
        $carlos = User::query()->where('email', 'supervisor2@demo.sigo')->firstOrFail();
        $obras = Proceso::query()->where('codigo', 'DEMO-OBRAS')->firstOrFail();
        $tic = Proceso::query()->where('codigo', 'DEMO-TIC')->firstOrFail();
        $areaC = Area::query()->where('codigo', 'DEMO-C')->firstOrFail();
        $areaE = Area::query()->where('codigo', 'DEMO-E')->firstOrFail();

        foreach ([
            ['DEMO-INF-TRANSP', 'Transporte interno', $areaC, $obras, 'DEMO-PUERTA', 'Puerta motorizada', 'DEMO-PUE-01'],
            ['DEMO-INF-COM', 'Comunicaciones de emergencia', $areaE, $tic, 'DEMO-RADIO', 'Radioenlace', 'DEMO-RAD-01'],
        ] as [$codigo, $nombre, $area, $proceso, $codigoTipo, $nombreTipo, $codigoActivo]) {
            $infra = InfraestructuraCritica::query()->where('codigo', $codigo)->first() ?? tap(new InfraestructuraCritica, fn ($i) => $i->forceFill([
                'codigo' => $codigo,
                'nombre' => $nombre.' (demo)', 'area_id' => $area->id, 'ubicacion' => 'Zona académica de demostración',
                'descripcion' => 'Infraestructura ficticia para SIGO', 'criticidad' => 'media', 'estado' => 'operativa', 'creado_por_id' => $admin->id,
                // Versión reducida: cada infraestructura tiene un Supervisor titular.
                'supervisor_id' => $area->is($areaC) ? $supervisor->id : $carlos->id,
            ])->save());
            $tipo = TipoActivo::query()->where('codigo', $codigoTipo)->first()
                ?? tap(new TipoActivo, fn ($t) => $t->forceFill(['codigo' => $codigoTipo, 'nombre' => $nombreTipo.' (demo)', 'activo' => true])->save());
            $tipo->procesos()->syncWithoutDetaching([$proceso->id => ['activo' => true]]);
            Activo::query()->where('codigo', $codigoActivo)->first() ?? tap(new Activo, fn ($a) => $a->forceFill([
                'codigo' => $codigoActivo,
                'nombre' => $nombreTipo.' de demostración', 'proceso_id' => $proceso->id, 'tipo_activo_id' => $tipo->id,
                'infraestructura_id' => $infra->id, 'ubicacion' => $infra->ubicacion, 'estado_tecnico' => 'operativo',
                'activo' => true, 'descripcion' => 'Equipo ficticio de infraestructura crítica',
            ])->save());
        }

        // El QR conserva el token existente; la URL se construye con APP_URL del sitio HTTPS.
        $activos = Activo::query()->where('codigo', 'like', 'DEMO-%')->orderBy('codigo')->get();
        foreach ($activos as $indice => $activo) {
            if ($activo->token_publico === null) {
                GestionReportesPublicos::generarToken($activo);
            }
            $this->historialCorrectivo($activo, $supervisor, $operador, $hoy, $indice);
        }

        $this->proyectos($supervisor, $carlos, $operador, $obras, $tic, $hoy);
        $this->movimientos($supervisor, $hoy);
        if (! Ticket::query()->where('titulo', 'DEMO-SIGO: inspección del radioenlace')->exists()) {
            $radio = Activo::query()->where('codigo', 'DEMO-RAD-01')->firstOrFail();
            app(GestionTickets::class)->registrar($carlos, [
                'token_envio' => (string) Str::uuid(), 'tipo' => 'falla', 'titulo' => 'DEMO-SIGO: inspección del radioenlace',
                'descripcion' => 'Pérdida intermitente de señal en el radioenlace ficticio.', 'activo_id' => $radio->id,
            ]);
        }
        if (! ReportePublico::query()->where('descripcion', 'Interferencia de señal en el radioenlace académico (demo).')->exists()) {
            $radio = Activo::query()->where('codigo', 'DEMO-RAD-01')->firstOrFail();
            app(GestionReportesPublicos::class)->recibir($radio,
                'Interferencia de señal en el radioenlace académico (demo).', null, null, hash('sha256', 'demo-radioenlace'));
        }
    }

    private function historialCorrectivo(Activo $activo, User $supervisor, User $operador, CarbonImmutable $hoy, int $indice): void
    {
        foreach ([264, 221, 177, 134, 91, 47, 4] as $numero => $diasAtras) {
            $nombre = sprintf('DEMO-SIGO · correctivo histórico %s · %02d', $activo->codigo, $numero + 1);
            if (Mantenimiento::query()->where('activo_id', $activo->id)->where('nombre', $nombre)->exists()) {
                continue;
            }
            $fecha = $hoy->subDays($diasAtras + $indice % 3);
            $inicio = $fecha->setTime(10, 0)->utc();
            $fin = $fecha->setTime(14 + $numero % 3, 0)->utc();
            DB::transaction(function () use ($activo, $supervisor, $operador, $nombre, $fecha, $inicio, $fin): void {
                // Importación de hechos ficticios anteriores al registro en SIGO: fecha de carga y fecha del trabajo son distintas.
                $m = new Mantenimiento;
                $m->forceFill([
                    'activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => $nombre,
                    'descripcion' => 'Falla detectada y reparación documentada en el historial académico del activo.',
                    'periodicidad' => 'unica', 'fecha_programada' => $fecha->toDateString(),
                    'supervisor_id' => $supervisor->id, 'responsable_id' => $operador->id,
                    'estado' => 'finalizado', 'iniciado_at' => $inicio, 'finalizado_at' => $fin,
                    'resultado' => 'Diagnóstico, sustitución del componente y prueba funcional satisfactorios (demo).',
                    'recursos_utilizados' => 'Herramientas y repuesto ficticios de demostración', 'creado_por_id' => $supervisor->id,
                ])->save();
                $m->forceFill(['codigo' => sprintf('MNT-%06d', $m->id)])->save();
                EventoMantenimiento::registrar($supervisor, 'mantenimiento.historial_importado',
                    'Registro académico importado; no representa una actuación observada en SIGO.', ['mantenimiento_id' => $m->id]);
            });
        }
    }

    private function proyectos(User $supervisor, User $carlos, User $operador, Proceso $obras, Proceso $tic, CarbonImmutable $hoy): void
    {
        foreach ([
            ['DEMO-SIGO · construcción de centro de control', 'DEMO-INF-TRANSP', $supervisor, 'interna'],
            ['DEMO-SIGO · ampliación de comunicaciones de emergencia', 'DEMO-INF-COM', $carlos, 'hibrida'],
        ] as [$nombre, $codigoInfra, $gestor, $modalidad]) {
            $this->proyectoDemo($gestor, $nombre, $modalidad, InfraestructuraCritica::query()->where('codigo', $codigoInfra)->firstOrFail(),
                [['DEMO-SIGO · verificar especificaciones de obra', 1]], $operador, $hoy);
        }
    }

    private function movimientos(User $supervisor, CarbonImmutable $hoy): void
    {
        $presupuestos = app(GestionPresupuestoAnual::class);
        foreach ([
            ['DEMO-A', 'Preventivo de planta eléctrica de emergencia', 'compromiso', 'DEMO-SIGO · repuestos de transferencia', '2500'],
            ['DEMO-A', 'Preventivo de transformadores', 'gasto', 'DEMO-SIGO · ensayo dieléctrico', '1800'],
            ['DEMO-B', 'Preventivo de aires acondicionados', 'compromiso', 'DEMO-SIGO · filtros de climatización', '2100'],
            ['DEMO-B', 'Preventivo de cuartos fríos', 'gasto', 'DEMO-SIGO · calibración de termostato', '1700'],
            ['DEMO-B', 'Preventivo de aires acondicionados', 'gasto', 'DEMO-SIGO · limpieza de evaporador', '1300'],
            ['DEMO-B', 'Preventivo de cuartos fríos', 'compromiso', 'DEMO-SIGO · repuesto de compresor', '2800'],
        ] as [$area, $origen, $tipo, $descripcion, $monto]) {
            if (MovimientoPresupuesto::query()->where('descripcion', $descripcion)->exists()) {
                continue;
            }
            $modelo = Mantenimiento::query()->where('nombre', $origen)->firstOrFail();
            $presupuestos->registrarMovimiento($supervisor, $modelo, [
                'tipo' => $tipo, 'descripcion' => $descripcion, 'fecha' => $hoy->toDateString(), 'monto' => $monto,
            ]);
        }
    }
}

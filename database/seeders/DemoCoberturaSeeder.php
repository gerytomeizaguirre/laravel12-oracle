<?php

namespace Database\Seeders;

use App\Actions\Mantenimientos\GestionReportesPublicos;
use App\Actions\Mantenimientos\GestionTareasTrabajo;
use App\Actions\Presupuestos\GestionPresupuestoAnual;
use App\Actions\Proyectos\CrearProyecto;
use App\Actions\Proyectos\GestionContratos;
use App\Actions\Tickets\RegistrarTicket;
use App\Models\Activo;
use App\Models\Area;
use App\Models\Contrato;
use App\Models\EventoMantenimiento;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\MovimientoPresupuesto;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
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
            app(RegistrarTicket::class)->ejecutar($operador, [
                'token_envio' => (string) Str::uuid(), 'tipo' => 'falla', 'titulo' => 'DEMO-SIGO: inspección del radioenlace',
                'descripcion' => 'Pérdida intermitente de señal en el radioenlace ficticio.', 'proceso_id' => $tic->id,
                'subarea_id' => null, 'activo_id' => $radio->id,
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
            ['DEMO-SIGO · construcción de centro de control', $obras, 'interna'],
            ['DEMO-SIGO · ampliación de comunicaciones de emergencia', $tic, 'mixta'],
        ] as [$nombre, $proceso, $modalidad]) {
            $gestor = $proceso->id === $tic->id ? $carlos : $supervisor;
            $proyecto = Proyecto::query()->whereHas('operacion', fn ($q) => $q->where('nombre', $nombre))->first();
            if ($proyecto === null) {
                $proyecto = app(CrearProyecto::class)->ejecutar($gestor, [
                    'nombre' => $nombre, 'objetivo' => 'Crear nueva infraestructura de apoyo académico.',
                    'alcance' => 'Diseño, construcción, pruebas y entrega de infraestructura ficticia.',
                    'modalidad' => $modalidad, 'proceso_id' => $proceso->id, 'subarea_id' => null, 'activo_id' => null,
                    'supervisor_id' => $gestor->id, 'coordinador_id' => null, 'prioridad' => 'media',
                    'fecha_inicio' => $hoy->toDateString(), 'fecha_limite' => $hoy->addMonths(4)->toDateString(),
                ], (string) Str::uuid());
                app(GestionTareasTrabajo::class)->crearEnProyecto($gestor, $proyecto, [
                    'descripcion' => 'DEMO-SIGO · verificar especificaciones de obra', 'responsable_id' => $operador->id,
                    'fecha_prevista' => $hoy->addDay()->toDateString(),
                ]);
            }
        }
        foreach ([
            ['CT-DEMO-06', 'DEMO-SIGO · estudio de la red hidráulica', 'Ampliación de la red de agua potable (demo)', $carlos, 'Hidráulica Centroamericana (demo)'],
            ['CT-DEMO-07', 'DEMO-SIGO · instalación del radioenlace', 'DEMO-SIGO · ampliación de comunicaciones de emergencia', $carlos, 'Seguridad Integral Andina (demo)'],
        ] as [$ref, $objeto, $nombreProyecto, $gestor, $razon]) {
            $proyecto = Proyecto::query()->whereHas('operacion', fn ($q) => $q->where('nombre', $nombreProyecto))->firstOrFail();
            if (! Contrato::query()->where('proyecto_id', $proyecto->id)->where('referencia', $ref)->exists()) {
                $proveedor = Proveedor::query()->where('razon_social', $razon)->firstOrFail();
                app(GestionContratos::class)->crear($gestor, $proyecto, [
                    'token_envio' => (string) Str::uuid(), 'proveedor_ids' => [$proveedor->id], 'referencia' => $ref,
                    'objeto' => $objeto, 'alcance' => 'Contrato ficticio en preparación, sin formalización ni obligación automática.',
                    'valor' => '12000', 'moneda' => 'HNL', 'fecha_inicio' => $hoy->toDateString(),
                    'fecha_vencimiento' => $hoy->addMonths(3)->toDateString(), 'requiere_garantia' => false,
                ]);
            }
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
            ['DEMO-C', 'Construcción de subestación eléctrica (demo)', 'compromiso', 'DEMO-SIGO · planos de subestación', '3200'],
            ['DEMO-C', 'Construcción de subestación eléctrica (demo)', 'gasto', 'DEMO-SIGO · estudio de suelo', '2400'],
            ['DEMO-C', 'Remodelación de laboratorios de química (demo)', 'compromiso', 'DEMO-SIGO · materiales de laboratorio', '3600'],
            ['DEMO-C', 'Remodelación de laboratorios de química (demo)', 'gasto', 'DEMO-SIGO · levantamiento de obra', '1900'],
        ] as [$area, $origen, $tipo, $descripcion, $monto]) {
            if (MovimientoPresupuesto::query()->where('descripcion', $descripcion)->exists()) {
                continue;
            }
            $modelo = $area === 'DEMO-C'
                ? Proyecto::query()->whereHas('operacion', fn ($q) => $q->where('nombre', $origen))->firstOrFail()
                : Mantenimiento::query()->where('nombre', $origen)->firstOrFail();
            $presupuestos->registrarMovimiento($supervisor, $modelo, [
                'tipo' => $tipo, 'descripcion' => $descripcion, 'fecha' => $hoy->toDateString(), 'monto' => $monto,
            ]);
        }
    }
}

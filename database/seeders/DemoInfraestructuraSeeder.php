<?php

namespace Database\Seeders;

use App\Actions\Mantenimientos\GestionMantenimientos;
use App\Actions\Mantenimientos\GestionReportesPublicos;
use App\Actions\Mantenimientos\GestionTareasTrabajo;
use App\Actions\Presupuestos\GestionPresupuestoAnual;
use App\Actions\Proyectos\CrearInfraestructuraDesdeProyecto;
use App\Actions\Proyectos\CrearProyecto;
use App\Enums\EstadoTareaTrabajo;
use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\Operacion;
use App\Models\PresupuestoAnual;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\ReportePublico;
use App\Models\TipoActivo;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * DATOS DEMOSTRATIVOS para la presentación académica (sin datos institucionales). Solo para una base local de
 * desarrollo: se niega a ejecutarse en producción. Idempotente: puede repetirse sin duplicar; nunca borra nada.
 *
 * Cuentas: admin@demo.sigo · supervisor@demo.sigo · operador@demo.sigo · auditor@demo.sigo (y las de la ampliación). La
 * contraseña no se versiona: ver contrasena().
 */
class DemoInfraestructuraSeeder extends Seeder
{
    private static ?string $contrasena = null;

    /**
     * Contraseña común de las cuentas demo NUEVAS (las existentes conservan la suya): la de config('demo.contrasena')
     * (variable de proceso SIGO_DEMO_CONTRASENA) o una aleatoria de 24 caracteres, escrita solo en un archivo privado
     * ignorado por Git. Nunca se imprime ni se guarda en el repositorio.
     */
    public static function contrasena(): string
    {
        if (self::$contrasena === null) {
            $configurada = config('demo.contrasena');
            self::$contrasena = is_string($configurada) && mb_strlen($configurada) >= 12 ? $configurada : Str::password(24);
            if ($configurada !== self::$contrasena) {
                Storage::disk('local')->put('private/demo-credenciales.txt',
                    'Contraseña de las cuentas demo creadas el '.now()->toDateTimeString().': '.self::$contrasena.PHP_EOL);
            }
        }

        return self::$contrasena;
    }

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $auditor;

    public function run(): void
    {
        if (app()->environment('production') || ! config('demo.seed_autorizado')) {
            throw new RuntimeException('La carga demostrativa requiere un entorno no productivo y autorización explícita.');
        }
        $hoy = CarbonImmutable::now(Operacion::ZONA)->startOfDay();
        $anio = $hoy->year;

        // Cuentas y organización.
        $this->admin = $this->usuario('admin@demo.sigo', 'Ana Administradora', 'administrador');
        $this->supervisor = $this->usuario('supervisor@demo.sigo', 'Laura Gómez', 'supervisor');
        $this->operador = $this->usuario('operador@demo.sigo', 'Pedro Martínez', 'operador');
        $this->auditor = $this->usuario('auditor@demo.sigo', 'Sofía Auditora', 'auditor');
        $areaA = $this->area('DEMO-A', 'Área A · Mantenimiento eléctrico');
        $areaB = $this->area('DEMO-B', 'Área B · Climatización y refrigeración');
        $areaC = $this->area('DEMO-C', 'Área C · Obras e infraestructura');
        foreach ([$areaA, $areaB, $areaC] as $area) {
            $area->supervisores()->syncWithoutDetaching([$this->supervisor->id]);
        }
        foreach ([$this->supervisor, $this->operador] as $u) {
            $u->forceFill(['area_id' => $areaA->id])->save();
        }
        $elec = $this->proceso('DEMO-ELEC', 'Energía eléctrica', $areaA);
        $clima = $this->proceso('DEMO-CLIMA', 'Climatización', $areaB);
        $obras = $this->proceso('DEMO-OBRAS', 'Obras civiles', $areaC);
        foreach ([$elec, $clima, $obras] as $p) {
            foreach ([$this->supervisor, $this->operador, $this->auditor] as $u) {
                $p->usuarios()->syncWithoutDetaching([$u->id => ['activo' => true]]);
            }
        }
        $tPlanta = $this->tipo('DEMO-PLANTA', 'Planta eléctrica', [$elec]);
        $tTrafo = $this->tipo('DEMO-TRAFO', 'Transformador', [$elec]);
        $tTablero = $this->tipo('DEMO-TABLERO', 'Tablero eléctrico', [$elec]);
        $tAire = $this->tipo('DEMO-AIRE', 'Aire acondicionado', [$clima]);
        $tFrio = $this->tipo('DEMO-FRIO', 'Cuarto frío', [$clima]);
        $hnl = Moneda::query()->where('codigo', 'HNL')->first()
            ?? tap(new Moneda, fn ($m) => $m->forceFill(['codigo' => 'HNL', 'nombre' => 'Lempira', 'activo' => true, 'creado_por_id' => $this->admin->id])->save());

        // Infraestructura crítica y activos (estructura de la «Ruta de trabajo» de referencia).
        $infraElec = $this->infraestructura('DEMO-INF-ELEC', 'Infraestructura eléctrica', $areaA, 'Edificio central · sótano', 'alta');
        $infraFrio = $this->infraestructura('DEMO-INF-REFRI', 'Sistema de refrigeración', $areaB, 'Bloque de laboratorios', 'alta');
        $planta = $this->activo('DEMO-PLT-01', 'Planta eléctrica de emergencia', $elec, $tPlanta, $infraElec);
        $trafo = $this->activo('DEMO-TRF-01', 'Transformadores', $elec, $tTrafo, $infraElec);
        $this->activo('DEMO-TAB-01', 'Tableros eléctricos', $elec, $tTablero, $infraElec);
        $aire = $this->activo('DEMO-AAC-01', 'Aires acondicionados', $clima, $tAire, $infraFrio);
        $frio = $this->activo('DEMO-CF-01', 'Cuartos fríos', $clima, $tFrio, $infraFrio);
        foreach ([$planta, $aire, $frio] as $a) {
            if ($a->token_publico === null) {
                GestionReportesPublicos::generarToken($a);
            }
        }

        // Presupuesto anual: L 1,000,000 · A 40 % · B 35 % · C 25 %.
        $presupuestos = app(GestionPresupuestoAnual::class);
        $presupuesto = PresupuestoAnual::query()->where('anio', $anio)->first()
            ?? $presupuestos->crear($this->admin, ['anio' => $anio, 'moneda_id' => $hnl->id, 'monto_total' => '1000000', 'demostrativo' => true,
                'descripcion' => 'Presupuesto DEMOSTRATIVO para la presentación académica (sin valor institucional).']);
        if ($presupuesto->asignaciones()->count() === 0) {
            $presupuestos->distribuir($this->admin, $presupuesto, [$areaA->id => 40, $areaB->id => 35, $areaC->id => 25], 'Distribución inicial (demo)');
        }

        // Mantenimientos preventivos con su plan de ejecución, tareas y costos.
        $gestion = app(GestionMantenimientos::class);
        $tareas = app(GestionTareasTrabajo::class);
        $inicio = CarbonImmutable::create($anio, 1, 5);
        $mPlanta = $this->mantenimiento($gestion, $planta, 'Preventivo de planta eléctrica de emergencia', 'mensual', $inicio, [
            ['Control y supervisión durante los trabajos', $hoy->subDays(3), true],
            ['Recepción de reporte de trabajos realizados', $hoy, false],
            ['Verificación de reportes', $hoy, false],
            ['Registro en sistema de mantenimiento', $hoy->addDays(2), false],
            ['Análisis de costos de mantenimiento', $hoy->subDays(6), false],
        ], $tareas);
        $this->mantenimiento($gestion, $trafo, 'Preventivo de transformadores', 'semestral', $inicio->addDays(14), [
            ['Archivo de reportes e ingreso a base de datos', $hoy->addDays(4), false],
        ], $tareas);
        $this->mantenimiento($gestion, $aire, 'Preventivo de aires acondicionados', 'trimestral', $inicio->addDays(7), [
            ['Limpieza de filtros y serpentines', $hoy->addDay(), false],
        ], $tareas);
        $this->mantenimiento($gestion, $frio, 'Preventivo de cuartos fríos', 'cuatrimestral', $inicio->addDays(21), [
            ['Reunión de puntos estratégicos de acción', $hoy->addDays(5), false],
        ], $tareas);
        if ($mPlanta->fresh()->estado->value === 'programado') {
            $gestion->cambiarEstado($this->supervisor, $mPlanta, 'aprobado', 'Aprobado (demo)');
        }
        if ($mPlanta->fresh()->estado->value === 'aprobado') {
            $gestion->cambiarEstado($this->operador, $mPlanta, 'en_ejecucion', 'Inicio de la jornada (demo)');
        }
        if (! MovimientoPresupuesto::query()->where('mantenimiento_id', $mPlanta->id)->exists()) {
            $compromiso = $presupuestos->registrarMovimiento($this->supervisor, $mPlanta, ['tipo' => 'compromiso',
                'descripcion' => 'Orden de compra: filtros y aceite (demo)', 'fecha' => $hoy->subDays(10)->toDateString(), 'monto' => '18500']);
            $presupuestos->registrarMovimiento($this->supervisor, $mPlanta, ['tipo' => 'gasto', 'descripcion' => 'Factura de filtros y aceite (demo)',
                'fecha' => $hoy->subDays(4)->toDateString(), 'monto' => '18500', 'compromiso_origen_id' => $compromiso->id]);
        }

        // Reporte público por QR → correctivo con Operador asignado (estado en atención).
        $reportes = app(GestionReportesPublicos::class);
        if (! ReportePublico::query()->where('activo_id', $aire->id)->exists()) {
            $r = $reportes->recibir($aire->fresh(), 'El aire acondicionado del laboratorio 2 gotea agua y no enfría (demo).', 'Visitante · 9999-0000', null, hash('sha256', 'demo'));
            $reportes->decidir($this->supervisor, $r, 'aceptado', 'Falla confirmada por teléfono (demo)', null);
            $correctivo = $reportes->crearCorrectivo($this->supervisor, $r, ['responsable_id' => $this->operador->id, 'fecha_programada' => $hoy->toDateString()]);
            $tareas->crearEnMantenimiento($this->supervisor, $correctivo, ['descripcion' => 'Revisar drenaje y carga de refrigerante',
                'responsable_id' => $this->operador->id, 'fecha_prevista' => $hoy->toDateString()]);
        }
        if (! ReportePublico::query()->where('activo_id', $planta->id)->exists()) {
            $reportes->recibir($planta->fresh(), 'Ruido metálico al arrancar la planta durante la prueba semanal (demo).', null, null, hash('sha256', 'demo-2'));
        }
        // Historial de correctivos de la planta para el predictivo (intervalos ~60 días).
        if (Mantenimiento::query()->where('activo_id', $planta->id)->where('tipo', 'correctivo')->count() === 0) {
            foreach ([150, 90, 30] as $diasAtras) {
                $m = new Mantenimiento;
                $m->forceFill(['activo_id' => $planta->id, 'tipo' => 'correctivo', 'nombre' => 'Correctivo histórico: falla de arranque (demo)',
                    'periodicidad' => 'unica', 'fecha_programada' => $hoy->subDays($diasAtras)->toDateString(), 'supervisor_id' => $this->supervisor->id,
                    'responsable_id' => $this->operador->id, 'estado' => 'finalizado', 'resultado' => 'Batería sustituida (demo)',
                    'finalizado_at' => $hoy->subDays($diasAtras)->setTime(15, 0), 'creado_por_id' => $this->supervisor->id])->save();
                $m->forceFill(['codigo' => sprintf('MNT-%06d', $m->id)])->save();
            }
        }

        // Proyecto de construcción (modalidad mixta) con tareas y compromiso en el presupuesto del área C.
        $proyecto = Proyecto::query()->whereHas('operacion', fn ($q) => $q->where('nombre', 'Construcción de subestación eléctrica (demo)'))->first();
        if (! $proyecto) {
            $proyecto = app(CrearProyecto::class)->ejecutar($this->supervisor, [
                'nombre' => 'Construcción de subestación eléctrica (demo)', 'objetivo' => 'Construir una subestación para el nuevo bloque de aulas.',
                'alcance' => 'Obra civil, montaje electromecánico, pruebas y puesta en marcha.', 'modalidad' => 'mixta', 'proceso_id' => $obras->id,
                'subarea_id' => null, 'activo_id' => null, 'supervisor_id' => $this->supervisor->id, 'coordinador_id' => null, 'prioridad' => 'alta',
                'fecha_inicio' => $hoy->subDays(20)->toDateString(), 'fecha_limite' => $hoy->addMonths(5)->toDateString(),
            ], (string) Str::uuid());
            app(CrearInfraestructuraDesdeProyecto::class)->guardarUbicacion($this->supervisor, $proyecto, 'Lote norte del campus');
            foreach ([['Replanteo topográfico', $hoy->subDays(2)], ['Excavación de cimientos', $hoy], ['Pedido de transformador', $hoy->addDays(6)]] as [$d, $f]) {
                $tareas->crearEnProyecto($this->supervisor, $proyecto, ['descripcion' => $d.' (demo)', 'responsable_id' => $this->operador->id, 'fecha_prevista' => $f->toDateString()]);
            }
            $presupuestos->registrarMovimiento($this->supervisor, $proyecto, ['tipo' => 'compromiso', 'descripcion' => 'Contrato de obra civil (demo)',
                'fecha' => $hoy->subDays(15)->toDateString(), 'monto' => '120000']);
            $presupuestos->registrarMovimiento($this->supervisor, $proyecto, ['tipo' => 'gasto', 'descripcion' => 'Anticipo de obra civil (demo)',
                'fecha' => $hoy->subDays(5)->toDateString(), 'monto' => '40000']);
        }

        // Ampliación: al menos cinco registros en cada pantalla del menú.
        $this->call(DemoAmpliacionSeeder::class);
        $this->call(DemoCoberturaSeeder::class);
        // Agenda móvil: trabajo para hoy y las próximas semanas en las pantallas de ejecución.
        $this->call(DemoAgendaSeeder::class);
    }

    private function usuario(string $email, string $nombre, string $rol): User
    {
        $u = User::query()->firstOrNew(['email' => $email]);
        if (! $u->exists) {
            $u->forceFill(['password' => Hash::make(self::contrasena()), 'rol' => $rol, 'activo' => true, 'email_verified_at' => now()]);
        }
        // Nombre visible sin sufijos (las cuentas @demo.sigo ya identifican los datos demostrativos).
        $u->forceFill(['name' => $nombre])->save();

        return $u;
    }

    private function area(string $codigo, string $nombre): Area
    {
        return Area::query()->where('codigo', $codigo)->first()
            ?? tap(new Area, fn ($a) => $a->forceFill(['codigo' => $codigo, 'nombre' => $nombre, 'descripcion' => 'Área demostrativa', 'activo' => true])->save());
    }

    private function proceso(string $codigo, string $nombre, Area $area): Proceso
    {
        return Proceso::query()->where('codigo', $codigo)->first()
            ?? tap(new Proceso, fn ($p) => $p->forceFill(['codigo' => $codigo, 'nombre' => $nombre, 'area_id' => $area->id, 'activo' => true])->save());
    }

    private function tipo(string $codigo, string $nombre, array $procesos): TipoActivo
    {
        $tipo = TipoActivo::query()->where('codigo', $codigo)->first()
            ?? tap(new TipoActivo, fn ($t) => $t->forceFill(['codigo' => $codigo, 'nombre' => $nombre, 'activo' => true])->save());
        foreach ($procesos as $p) {
            $tipo->procesos()->syncWithoutDetaching([$p->id => ['activo' => true]]);
        }

        return $tipo;
    }

    private function infraestructura(string $codigo, string $nombre, Area $area, string $ubicacion, string $criticidad): InfraestructuraCritica
    {
        return InfraestructuraCritica::query()->where('codigo', $codigo)->first()
            ?? tap(new InfraestructuraCritica, fn ($i) => $i->forceFill(['codigo' => $codigo, 'nombre' => $nombre, 'area_id' => $area->id,
                'ubicacion' => $ubicacion, 'descripcion' => 'Infraestructura demostrativa', 'criticidad' => $criticidad, 'estado' => 'operativa',
                'creado_por_id' => $this->admin->id])->save());
    }

    private function activo(string $codigo, string $nombre, Proceso $proceso, TipoActivo $tipo, InfraestructuraCritica $infra): Activo
    {
        return Activo::query()->where('codigo', $codigo)->first()
            ?? tap(new Activo, fn ($a) => $a->forceFill(['codigo' => $codigo, 'nombre' => $nombre, 'proceso_id' => $proceso->id, 'tipo_activo_id' => $tipo->id,
                'infraestructura_id' => $infra->id, 'ubicacion' => $infra->ubicacion, 'estado_tecnico' => 'operativo', 'activo' => true,
                'descripcion' => 'Activo demostrativo'])->save());
    }

    /** @param list<array{0:string,1:CarbonImmutable,2:bool}> $listaTareas */
    private function mantenimiento(GestionMantenimientos $gestion, Activo $activo, string $nombre, string $periodicidad, CarbonImmutable $inicio,
        array $listaTareas, GestionTareasTrabajo $tareas): Mantenimiento
    {
        $m = Mantenimiento::query()->where('activo_id', $activo->id)->where('nombre', $nombre)->first();
        if ($m) {
            return $m;
        }
        $m = $gestion->crear($this->supervisor, ['activo_id' => $activo->id, 'tipo' => 'preventivo', 'nombre' => $nombre, 'periodicidad' => $periodicidad,
            'fecha_programada' => $inicio->toDateString(), 'responsable_id' => $this->operador->id,
            'descripcion' => 'Plan de ejecución demostrativo ('.$periodicidad.').', 'recursos_utilizados' => 'Herramienta básica, EPP, insumos de limpieza']);
        if (collect($listaTareas)->contains(fn ($x) => $x[2])) {
            $gestion->cambiarEstado($this->supervisor, $m, 'aprobado', 'Aprobado (demo)');
        }
        foreach ($listaTareas as [$descripcion, $fecha, $completada]) {
            $t = $tareas->crearEnMantenimiento($this->supervisor, $m, ['descripcion' => $descripcion, 'responsable_id' => $this->operador->id,
                'fecha_prevista' => $fecha->toDateString()]);
            if ($completada) {
                $tareas->avanzar($this->operador, $t, EstadoTareaTrabajo::Completada->value, 'Realizado sin novedades (demo)', null);
            }
        }

        return $m;
    }
}

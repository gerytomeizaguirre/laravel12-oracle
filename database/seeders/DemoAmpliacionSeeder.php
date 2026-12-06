<?php

namespace Database\Seeders;

use App\Actions\Mantenimientos\GestionMantenimientos;
use App\Actions\Mantenimientos\GestionReportesPublicos;
use App\Actions\Mantenimientos\GestionTareasTrabajo;
use App\Actions\Presupuestos\GestionPresupuestoAnual;
use App\Actions\Proyectos\CrearProyecto;
use App\Actions\Proyectos\GestionarDesignacionContractual;
use App\Actions\Proyectos\GestionContratos;
use App\Actions\Proyectos\GestionProveedores;
use App\Actions\Tickets\RegistrarTicket;
use App\Enums\EstadoTareaTrabajo;
use App\Models\Activo;
use App\Models\Area;
use App\Models\CategoriaPresupuestaria;
use App\Models\Contrato;
use App\Models\DesignacionContractual;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\Operacion;
use App\Models\PresupuestoAnual;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\ReportePublico;
use App\Models\Subarea;
use App\Models\Ticket;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Mantenimientos\AvisosTareas;
use App\Support\Presupuestos\AvisosPresupuesto;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * DATOS DEMOSTRATIVOS (ampliación): al menos cinco registros en cada pantalla del menú. Se ejecuta después de
 * DemoInfraestructuraSeeder. Idempotente (cada registro se identifica por código o nombre) y nunca borra nada.
 * Las fechas se reparten alrededor de hoy y mañana para que el calendario, «¿Qué vas a trabajar hoy?» y la campana
 * tengan contenido el día de la presentación.
 */
class DemoAmpliacionSeeder extends Seeder
{
    private User $admin;

    private User $laura;

    private User $carlos;

    private User $pedro;

    private User $maria;

    private User $jose;

    private CarbonImmutable $hoy;

    public function run(): void
    {
        if (app()->environment('production') || ! config('demo.seed_autorizado')) {
            throw new RuntimeException('La carga demostrativa requiere un entorno no productivo y autorización explícita.');
        }
        $this->hoy = CarbonImmutable::now(Operacion::ZONA)->startOfDay();
        $this->admin = User::query()->where('email', 'admin@demo.sigo')->firstOrFail();
        $this->laura = User::query()->where('email', 'supervisor@demo.sigo')->firstOrFail();
        $this->pedro = User::query()->where('email', 'operador@demo.sigo')->firstOrFail();
        $auditor = User::query()->where('email', 'auditor@demo.sigo')->firstOrFail();
        $this->carlos = $this->usuario('supervisor2@demo.sigo', 'Carlos Rivera', 'supervisor');
        $this->maria = $this->usuario('operador2@demo.sigo', 'María López', 'operador');
        $this->jose = $this->usuario('operador3@demo.sigo', 'José Hernández', 'operador');
        $this->usuario('auditor2@demo.sigo', 'Daniel Castro', 'auditor');

        // Organización: cinco áreas, cinco procesos y subáreas.
        $areaD = $this->area('DEMO-D', 'Área D · Agua potable y saneamiento');
        $areaE = $this->area('DEMO-E', 'Área E · Seguridad y tecnología');
        foreach ([$areaD, $areaE] as $area) {
            $area->supervisores()->syncWithoutDetaching([$this->laura->id, $this->carlos->id]);
        }
        foreach (['DEMO-A', 'DEMO-B', 'DEMO-C'] as $codigo) {
            Area::query()->where('codigo', $codigo)->firstOrFail()->supervisores()->syncWithoutDetaching([$this->carlos->id]);
        }
        $this->maria->forceFill(['area_id' => $areaD->id])->save();
        $this->jose->forceFill(['area_id' => $areaE->id])->save();
        $hidro = $this->proceso('DEMO-HIDRO', 'Agua potable y bombeo', $areaD);
        $tic = $this->proceso('DEMO-TIC', 'Seguridad electrónica y redes', $areaE);
        $elec = Proceso::query()->where('codigo', 'DEMO-ELEC')->firstOrFail();
        $clima = Proceso::query()->where('codigo', 'DEMO-CLIMA')->firstOrFail();
        $obras = Proceso::query()->where('codigo', 'DEMO-OBRAS')->firstOrFail();
        foreach ([$elec, $clima, $obras, $hidro, $tic] as $p) {
            foreach ([$this->laura, $this->carlos, $this->pedro, $this->maria, $this->jose, $auditor] as $u) {
                $p->usuarios()->syncWithoutDetaching([$u->id => ['activo' => true]]);
            }
        }
        foreach ([[$elec, 'DEMO-ELEC-AT', 'Alta tensión'], [$elec, 'DEMO-ELEC-BT', 'Baja tensión'], [$clima, 'DEMO-CLIMA-LAB', 'Laboratorios'],
            [$clima, 'DEMO-CLIMA-OFI', 'Oficinas administrativas'], [$hidro, 'DEMO-HIDRO-BMB', 'Estaciones de bombeo'],
            [$tic, 'DEMO-TIC-CCTV', 'Videovigilancia']] as [$proceso, $codigo, $nombre]) {
            Subarea::query()->where('codigo', $codigo)->exists() || (new Subarea)->forceFill(['proceso_id' => $proceso->id, 'codigo' => $codigo,
                'nombre' => $nombre, 'descripcion' => 'Subárea demostrativa', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();
        }

        // Finanzas: monedas y categorías presupuestarias.
        foreach ([['MAT', 'Materiales e insumos'], ['SER', 'Servicios contratados'], ['MOB', 'Mano de obra'], ['EQP', 'Equipos y repuestos'], ['OBR', 'Obras civiles']] as [$c, $n]) {
            CategoriaPresupuestaria::query()->where('codigo', 'DEMO-'.$c)->exists() || (new CategoriaPresupuestaria)->forceFill(['codigo' => 'DEMO-'.$c,
                'nombre' => $n, 'descripcion' => 'Categoría demostrativa', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();
        }

        // Infraestructura y activos nuevos.
        $tUps = $this->tipo('DEMO-UPS', 'UPS / respaldo de energía', $elec);
        $tBomba = $this->tipo('DEMO-BOMBA', 'Bomba de agua', $hidro);
        $tTanque = $this->tipo('DEMO-TANQUE', 'Tanque de almacenamiento', $hidro);
        $tCamara = $this->tipo('DEMO-CAMARA', 'Cámara de videovigilancia', $tic);
        $tServidor = $this->tipo('DEMO-SERVIDOR', 'Servidor y red', $tic);
        $infraHidro = $this->infraestructura('DEMO-INF-HIDRO', 'Sistema hidráulico', $areaD, 'Cisterna principal y casa de bombas', 'alta');
        $infraSeg = $this->infraestructura('DEMO-INF-SEG', 'Seguridad electrónica', $areaE, 'Garita y perímetro del campus', 'media');
        $infraRed = $this->infraestructura('DEMO-INF-RED', 'Red de datos y servidores', $areaE, 'Centro de datos · edificio central', 'alta');
        $infraElec = InfraestructuraCritica::query()->where('codigo', 'DEMO-INF-ELEC')->firstOrFail();
        $ups = $this->activo('DEMO-UPS-01', 'UPS del centro de datos', $elec, $tUps, $infraElec);
        $bomba = $this->activo('DEMO-BMB-01', 'Bomba centrífuga principal', $hidro, $tBomba, $infraHidro);
        $tanque = $this->activo('DEMO-TNQ-01', 'Tanque elevado de 50 m³', $hidro, $tTanque, $infraHidro);
        $camara = $this->activo('DEMO-CAM-01', 'Cámaras del perímetro norte', $tic, $tCamara, $infraSeg);
        $servidor = $this->activo('DEMO-SRV-01', 'Servidores y switches del núcleo', $tic, $tServidor, $infraRed);

        // Mantenimientos preventivos y correctivos con tareas hoy, mañana y la próxima semana.
        $gestion = app(GestionMantenimientos::class);
        $tareas = app(GestionTareasTrabajo::class);
        $h = $this->hoy;
        $this->mantenimiento($gestion, $tareas, $this->laura, $ups, 'Preventivo de UPS del centro de datos', 'preventivo', 'bimestral', $h->subMonths(3)->day(10), $this->pedro, [
            ['Prueba de autonomía de baterías', $h, false], ['Limpieza de ventilación y bornes', $h->addDay(), false], ['Registro de voltajes en bitácora', $h->subDays(8), true],
            ['Inspección visual de celdas', $h->subDays(5), false],
        ]);
        $this->mantenimiento($gestion, $tareas, $this->carlos, $bomba, 'Preventivo de bomba centrífuga', 'preventivo', 'mensual', $h->subMonths(4)->day(3), $this->maria, [
            ['Revisión de sello mecánico y rodamientos', $h, false], ['Medición de presión y caudal', $h->addDay(), false],
            ['Lubricación de rodamientos', $h->subDays(4), false], ['Limpieza de canastilla de succión', $h->subDays(2), false],
            ['Ajuste de prensaestopas', $h->addDays(3), false],
        ]);
        $this->mantenimiento($gestion, $tareas, $this->carlos, $tanque, 'Lavado y desinfección del tanque elevado', 'preventivo', 'semestral', $h->subMonths(5)->day(15), $this->maria, [
            ['Inspección de escalera y tapa sanitaria', $h->subDays(6), false], ['Vaciado y lavado interior', $h->addDays(6), false], ['Toma de muestra bacteriológica', $h->addDays(7), false],
        ]);
        $this->mantenimiento($gestion, $tareas, $this->carlos, $camara, 'Preventivo de cámaras del perímetro', 'preventivo', 'trimestral', $h->subMonths(2)->day(1), $this->jose, [
            ['Limpieza de lentes y domos', $h, false], ['Verificación de grabación en NVR', $h->addDay(), false], ['Ajuste de enfoque nocturno', $h->subDays(2), false],
        ]);
        $this->mantenimiento($gestion, $tareas, $this->carlos, $servidor, 'Preventivo de servidores y switches', 'preventivo', 'mensual', $h->subMonths(6)->day(20), $this->jose, [
            ['Respaldo y verificación de copias', $h, false], ['Revisión de registros del firewall', $h->subDays(3), false],
            ['Actualización de firmware de switches', $h->addDays(2), false], ['Limpieza de polvo en racks', $h->subDays(10), true],
        ]);
        $this->mantenimiento($gestion, $tareas, $this->laura, Activo::query()->where('codigo', 'DEMO-TAB-01')->firstOrFail(), 'Termografía de tableros eléctricos',
            'preventivo', 'trimestral', $h->subMonths(1)->day(5), $this->pedro, [
                ['Captura termográfica de tableros', $h->addDay(), false], ['Entrega del informe termográfico anterior', $h->subDays(7), false],
                ['Etiquetado de circuitos críticos', $h->subDays(1), false], ['Reapriete de conexiones calientes', $h->addDays(4), false],
            ]);
        $this->mantenimiento($gestion, $tareas, $this->carlos, $bomba, 'Correctivo: fuga en tubería de descarga', 'correctivo', 'unica', $h->subDays(1), $this->maria, [
            ['Cambio de empaque y brida', $h, false],
        ]);
        $this->mantenimiento($gestion, $tareas, $this->carlos, $servidor, 'Correctivo: switch de piso 3 sin enlace', 'correctivo', 'unica', $h->addDay(), $this->jose, [
            ['Sustituir transceptor SFP', $h->addDay(), false],
        ]);
        $this->mantenimiento($gestion, $tareas, $this->laura, $ups, 'Correctivo: alarma de batería baja en UPS', 'correctivo', 'unica', $h->subDays(3), $this->pedro, [
            ['Diagnóstico del banco de baterías', $h->subDays(1), false],
        ]);

        // Más movimientos del presupuesto 2026 (áreas con asignación).
        $presupuestos = app(GestionPresupuestoAnual::class);
        $mUps = Mantenimiento::query()->where('nombre', 'Preventivo de UPS del centro de datos')->firstOrFail();
        $mTermo = Mantenimiento::query()->where('nombre', 'Termografía de tableros eléctricos')->firstOrFail();
        $mAire = Mantenimiento::query()->where('nombre', 'Preventivo de aires acondicionados')->first();
        $mFrio = Mantenimiento::query()->where('nombre', 'Preventivo de cuartos fríos')->first();
        foreach ([[$mUps, 'compromiso', 'Orden de compra: banco de baterías (demo)', 9, '42000'], [$mTermo, 'gasto', 'Servicio de termografía (demo)', 6, '8500'],
            [$mAire, 'gasto', 'Filtros y gas refrigerante (demo)', 12, '15750'], [$mFrio, 'compromiso', 'Contrato de mantenimiento de cuartos fríos (demo)', 3, '36000'],
        ] as [$origen, $tipo, $descripcion, $dias, $monto]) {
            if ($origen && ! MovimientoPresupuesto::query()->where('descripcion', $descripcion)->exists()) {
                $presupuestos->registrarMovimiento($this->laura, $origen, ['tipo' => $tipo, 'descripcion' => $descripcion,
                    'fecha' => $h->subDays($dias)->toDateString(), 'monto' => $monto]);
            }
        }

        // Presupuestos de otros años (historial y año siguiente), todos demostrativos y distribuidos 40/35/25.
        // Un presupuesto de un año pasado es solo consulta (PresupuestoAnualPolicy::update), así que cada uno se crea y
        // distribuye con el reloj situado en su propio año, como habría ocurrido entonces; las reglas no se eluden.
        $hnl = Moneda::query()->where('codigo', 'HNL')->firstOrFail();
        $areasBase = Area::query()->whereIn('codigo', ['DEMO-A', 'DEMO-B', 'DEMO-C'])->orderBy('codigo')->pluck('id')->all();
        foreach ([[$h->year - 3, '820000'], [$h->year - 2, '880000'], [$h->year - 1, '950000'], [$h->year + 1, '1100000']] as [$anio, $monto]) {
            if (! PresupuestoAnual::query()->where('anio', $anio)->exists()) {
                $reloj = Carbon::getTestNow();
                if ($anio < $h->year) {
                    Carbon::setTestNow(CarbonImmutable::create($anio, 1, 15, 9, 0, 0, Operacion::ZONA));
                }
                try {
                    $p = $presupuestos->crear($this->admin, ['anio' => $anio, 'moneda_id' => $hnl->id, 'monto_total' => $monto, 'demostrativo' => true,
                        'descripcion' => 'Presupuesto DEMOSTRATIVO '.$anio.' (sin valor institucional).']);
                    $presupuestos->distribuir($this->admin, $p, array_combine($areasBase, [40, 35, 25]), 'Distribución demostrativa');
                } finally {
                    Carbon::setTestNow($reloj);
                }
            }
        }

        // Reportes por QR en distintos estados.
        $reportes = app(GestionReportesPublicos::class);
        foreach ([$bomba, $camara, $servidor, $tanque] as $a) {
            if ($a->fresh()->token_publico === null) {
                GestionReportesPublicos::generarToken($a);
            }
        }
        $qr = [
            [$bomba, 'Sale agua por la base de la bomba principal (demo).', null],
            [$camara, 'La cámara de la entrada norte no muestra imagen por la noche (demo).', 'rechazado'],
            [$camara, 'Cámara de la entrada norte sin imagen nocturna, mismo caso (demo).', 'duplicado'],
            [$tanque, 'El agua del bebedero del bloque B sale turbia (demo).', 'aceptado'],
        ];
        foreach ($qr as $i => [$a, $texto, $decision]) {
            if (ReportePublico::query()->where('descripcion', $texto)->exists()) {
                continue;
            }
            $r = $reportes->recibir($a->fresh(), $texto, $i % 2 ? 'Estudiante · 9888-1234' : null, null, hash('sha256', 'demo-qr-'.$i));
            if ($decision === 'rechazado') {
                $reportes->decidir($this->carlos, $r, 'rechazado', 'Se revisó en sitio: la iluminación infrarroja funciona (demo).', null);
            } elseif ($decision === 'duplicado') {
                $original = ReportePublico::query()->where('descripcion', $qr[1][1])->firstOrFail();
                $reportes->decidir($this->carlos, $r, 'duplicado', 'Mismo caso que el reporte anterior (demo).', $original->id);
            } elseif ($decision === 'aceptado') {
                $reportes->decidir($this->carlos, $r, 'aceptado', 'Se programa revisión del tanque (demo).', null);
            }
        }

        // Tickets internos (módulo de tickets).
        $registrar = app(RegistrarTicket::class);
        foreach ([
            [$this->pedro, $elec, Activo::query()->where('codigo', 'DEMO-PLT-01')->firstOrFail(), 'falla', 'Planta eléctrica no transfiere automáticamente'],
            [$this->pedro, $clima, Activo::query()->where('codigo', 'DEMO-AAC-01')->firstOrFail(), 'falla', 'Aire del laboratorio 2 con ruido excesivo'],
            [$this->maria, $hidro, $bomba, 'falla', 'Baja presión en el bloque de aulas'],
            [$this->jose, $tic, $camara, 'solicitud', 'Instalar cámara adicional en el parqueo'],
            [$this->laura, $obras, null, 'solicitud', 'Señalización provisional en la zona de obra'],
            [$this->jose, $tic, $servidor, 'falla', 'Corte intermitente de red en el piso 3'],
        ] as [$autor, $proceso, $activo, $tipo, $titulo]) {
            if (! Ticket::query()->where('titulo', $titulo.' (demo)')->exists()) {
                $registrar->ejecutar($autor, ['token_envio' => (string) Str::uuid(), 'tipo' => $tipo, 'titulo' => $titulo.' (demo)',
                    'descripcion' => $titulo.'. Reporte demostrativo registrado para la presentación.', 'proceso_id' => $proceso->id,
                    'subarea_id' => null, 'activo_id' => $activo?->id]);
            }
        }

        // Proyectos (cinco en total) con tareas de obra; algunos con compromiso en el presupuesto.
        $crearProyecto = app(CrearProyecto::class);
        $proyectos = [
            ['Ampliación de la red de agua potable (demo)', 'externa', $hidro, $this->carlos, -6, 4],
            ['Instalación de paneles solares en biblioteca (demo)', 'mixta', $elec, $this->laura, 2, 6],
            ['Modernización del sistema de videovigilancia (demo)', 'externa', $tic, $this->carlos, -3, 3],
            ['Remodelación de laboratorios de química (demo)', 'interna', $obras, $this->laura, 5, 8],
        ];
        foreach ($proyectos as [$nombre, $modalidad, $proceso, $sup, $inicioDias, $meses]) {
            if (Proyecto::query()->whereHas('operacion', fn ($q) => $q->where('nombre', $nombre))->exists()) {
                continue;
            }
            $proyecto = $crearProyecto->ejecutar($sup, ['nombre' => $nombre, 'objetivo' => 'Objetivo demostrativo: '.mb_strtolower($nombre),
                'alcance' => 'Diseño, adquisición, ejecución y puesta en marcha (demo).', 'modalidad' => $modalidad, 'proceso_id' => $proceso->id,
                'subarea_id' => null, 'activo_id' => null, 'supervisor_id' => $sup->id, 'coordinador_id' => null, 'prioridad' => 'media',
                'fecha_inicio' => $h->addDays($inicioDias)->toDateString(), 'fecha_limite' => $h->addMonths($meses)->toDateString()], (string) Str::uuid());
            $operador = match ($proceso->codigo) {
                'DEMO-HIDRO' => $this->maria, 'DEMO-TIC' => $this->jose, default => $this->pedro
            };
            foreach ([['Levantamiento en sitio', 0], ['Especificaciones técnicas', 1], ['Cotizaciones de proveedores', 5]] as [$d, $dias]) {
                $tareas->crearEnProyecto($sup, $proyecto, ['descripcion' => $d.' (demo)', 'responsable_id' => $operador->id, 'fecha_prevista' => $h->addDays($dias)->toDateString()]);
            }
            if ($proceso->codigo === 'DEMO-ELEC') {
                $presupuestos->registrarMovimiento($sup, $proyecto, ['tipo' => 'compromiso', 'descripcion' => 'Anticipo de paneles solares (demo)',
                    'fecha' => $h->toDateString(), 'monto' => '65000']);
            }
        }

        // Contratación: designación de gestor contractual, proveedores y contratos en proyectos no internos.
        $designaciones = app(GestionarDesignacionContractual::class);
        foreach ([[$this->laura, 'DEMO-C', $obras], [$this->laura, 'DEMO-A', $elec], [$this->carlos, 'DEMO-D', $hidro], [$this->carlos, 'DEMO-E', $tic]] as [$sup, $codigoArea, $proceso]) {
            $area = Area::query()->where('codigo', $codigoArea)->firstOrFail();
            $clave = implode('|', [$sup->id, 'gestor', $area->id, $proceso->id]);
            if (! DesignacionContractual::query()->where('clave_alcance', $clave)->exists()) {
                $designaciones->designar($this->admin, ['user_id' => $sup->id, 'facultad' => 'gestor', 'area_id' => $area->id, 'proceso_id' => $proceso->id,
                    'vigente_desde' => now()->format('Y-m-d H:i:s'), 'vigente_hasta' => now()->addYear()->format('Y-m-d H:i:s'),
                    'motivo' => 'Designación demostrativa para la presentación académica.']);
            }
        }
        $proveedores = app(GestionProveedores::class);
        $listaProveedores = [
            ['Constructora Valle Verde S. de R.L. (demo)', $this->laura, $obras, 'DEMO-C'],
            ['Electro Soluciones del Norte (demo)', $this->laura, $elec, 'DEMO-A'],
            ['Hidráulica Centroamericana (demo)', $this->carlos, $hidro, 'DEMO-D'],
            ['Seguridad Integral Andina (demo)', $this->carlos, $tic, 'DEMO-E'],
            ['Energía Solar Tropical (demo)', $this->laura, $elec, 'DEMO-A'],
        ];
        $prov = [];
        foreach ($listaProveedores as $i => [$razon, $sup, $proceso, $codigoArea]) {
            $prov[$razon] = Proveedor::query()->where('razon_social', $razon)->first()
                ?? $proveedores->crear($sup, ['token_envio' => (string) Str::uuid(), 'razon_social' => $razon, 'nombre_comercial' => null,
                    'identificador_registral' => 'RTN-DEMO-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), 'contacto_comercial' => 'Contacto demostrativo',
                    'correo' => 'contacto'.($i + 1).'@proveedor-demo.test', 'telefono' => '2200-00'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
                    'direccion' => 'Tegucigalpa (demo)', 'tipo' => 'empresa', 'area_id' => Area::query()->where('codigo', $codigoArea)->value('id'), 'proceso_id' => $proceso->id]);
        }
        $contratos = app(GestionContratos::class);
        $porNombre = fn (string $n) => Proyecto::query()->whereHas('operacion', fn ($q) => $q->where('nombre', $n))->firstOrFail();
        foreach ([
            ['CT-OBRA-01', 'Obra civil de la subestación', 'Construcción de subestación eléctrica (demo)', 'Constructora Valle Verde S. de R.L. (demo)', $this->laura, '120000', -15, 150],
            ['CT-ELEC-01', 'Suministro de transformador', 'Construcción de subestación eléctrica (demo)', 'Electro Soluciones del Norte (demo)', $this->laura, '85000', 3, 60],
            ['CT-HIDRO-01', 'Tubería y accesorios para red de agua', 'Ampliación de la red de agua potable (demo)', 'Hidráulica Centroamericana (demo)', $this->carlos, '64000', 1, 90],
            ['CT-SEG-01', 'Cámaras IP y grabador NVR', 'Modernización del sistema de videovigilancia (demo)', 'Seguridad Integral Andina (demo)', $this->carlos, '47000', 0, 45],
            ['CT-SOLAR-01', 'Paneles solares e inversores', 'Instalación de paneles solares en biblioteca (demo)', 'Energía Solar Tropical (demo)', $this->laura, '98000', 7, 120],
        ] as [$ref, $objeto, $nombreProyecto, $razon, $sup, $valor, $inicio, $duracion]) {
            $proyecto = $porNombre($nombreProyecto);
            if (Contrato::query()->where('proyecto_id', $proyecto->id)->where('referencia', $ref)->exists()) {
                continue;
            }
            $contratos->crear($sup, $proyecto, ['token_envio' => (string) Str::uuid(), 'proveedor_ids' => [$prov[$razon]->id], 'referencia' => $ref,
                'objeto' => $objeto.' (demo)', 'alcance' => 'Alcance demostrativo: '.mb_strtolower($objeto).', entrega e instalación.',
                'valor' => $valor, 'moneda' => 'HNL', 'fecha_inicio' => $h->addDays($inicio)->toDateString(),
                'fecha_vencimiento' => $h->addDays($inicio + $duracion)->toDateString(), 'requiere_garantia' => false]);
        }

        // Avisos de supervisión del presupuesto (administradores y auditores), también de los movimientos ya cargados.
        foreach (MovimientoPresupuesto::query()->whereIn('tipo', ['compromiso', 'gasto', 'ingreso'])->orderBy('id')->get() as $movimiento) {
            app(AvisosPresupuesto::class)->movimiento($movimiento);
        }
        // Avisos de la campana para los operadores y supervisores de la demo.
        foreach ([$this->pedro, $this->maria, $this->jose, $this->laura, $this->carlos] as $u) {
            app(AvisosTareas::class)->sincronizar($u->fresh());
        }
    }

    private function usuario(string $email, string $nombre, string $rol): User
    {
        $u = User::query()->firstOrNew(['email' => $email]);
        if (! $u->exists) {
            $u->forceFill(['password' => Hash::make(DemoInfraestructuraSeeder::contrasena()), 'rol' => $rol, 'activo' => true, 'email_verified_at' => now()]);
        }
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

    private function tipo(string $codigo, string $nombre, Proceso $proceso): TipoActivo
    {
        $tipo = TipoActivo::query()->where('codigo', $codigo)->first()
            ?? tap(new TipoActivo, fn ($t) => $t->forceFill(['codigo' => $codigo, 'nombre' => $nombre, 'activo' => true])->save());
        $tipo->procesos()->syncWithoutDetaching([$proceso->id => ['activo' => true]]);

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

    /** @param list<array{0:string,1:CarbonImmutable,2:bool}> $lista */
    private function mantenimiento(GestionMantenimientos $gestion, GestionTareasTrabajo $tareas, User $supervisor, Activo $activo, string $nombre,
        string $tipo, string $periodicidad, CarbonImmutable $inicio, User $responsable, array $lista): void
    {
        if (Mantenimiento::query()->where('activo_id', $activo->id)->where('nombre', $nombre)->exists()) {
            return;
        }
        $m = $gestion->crear($supervisor, ['activo_id' => $activo->id, 'tipo' => $tipo, 'nombre' => $nombre, 'periodicidad' => $periodicidad,
            'fecha_programada' => $inicio->toDateString(), 'responsable_id' => $responsable->id,
            'descripcion' => ucfirst($tipo).' demostrativo.', 'recursos_utilizados' => 'Herramienta básica, EPP e insumos']);
        if (collect($lista)->contains(fn ($x) => $x[2]) || ($tipo === 'preventivo' && collect($lista)->contains(fn ($x) => $x[1]->lte($this->hoy)))) {
            $gestion->cambiarEstado($supervisor, $m, 'aprobado', 'Aprobado (demo)');
        }
        foreach ($lista as [$descripcion, $fecha, $completada]) {
            $t = $tareas->crearEnMantenimiento($supervisor, $m, ['descripcion' => $descripcion, 'responsable_id' => $responsable->id,
                'fecha_prevista' => $fecha->toDateString()]);
            if ($completada) {
                $tareas->avanzar($responsable, $t, EstadoTareaTrabajo::Completada->value, 'Realizado sin novedades (demo)', null);
            }
        }
        if ($tipo === 'preventivo' && $lista !== [] && collect($lista)->contains(fn ($x) => $x[1]->lte($this->hoy))) {
            $gestion->cambiarEstado($responsable, $m, 'en_ejecucion', 'Trabajo iniciado (demo)');
        }
    }
}

<?php

namespace App\Actions\Seguridad;

use App\Models\Activo;
use App\Models\Almacen;
use App\Models\Area;
use App\Models\CategoriaPresupuestaria;
use App\Models\ConteoInventario;
use App\Models\DocumentoActivo;
use App\Models\InfraestructuraCritica;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\OrdenCompra;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\RegistroTiempo;
use App\Models\SolicitudCompra;
use App\Models\Subarea;
use App\Models\Ticket;
use App\Models\TipoActivo;
use App\Models\TrasladoMaterial;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RegistrarAuditoria
{
    /** Nombres de campos admitidos por entidad. Nunca se guardan sus valores, salvo VALORES. */
    private const CAMPOS = [
        // Versión reducida, etapa 1: responsable de infraestructura, base del operador y Supervisor financiero; sustitución
        // temporal del titular y préstamo temporal de operadores (identificadores, fechas y estados; los motivos no se copian).
        'responsable_infraestructura' => ['supervisor_id', 'infraestructura_base_id', 'supervisor_financiero'],
        'sustitucion_supervisor' => ['sustituto_id', 'inicio', 'fin', 'motivo', 'terminada_at'],
        'prestamo_operador' => ['estado', 'inicio', 'fin', 'prorroga_hasta', 'motivo'],
        // Fase 2: baja y reactivación de una infraestructura crítica (estado y motivo).
        'infraestructura' => ['estado', 'motivo'],
        // Adquisiciones: solicitud y orden de compra (nombres de campo; justificaciones, motivos y precios nunca se copian).
        'solicitud_compra' => ['codigo', 'infraestructura_id', 'justificacion', 'lineas', 'estado', 'motivo', 'version', 'origen',
            'cotizacion', 'proveedor_id', 'validez', 'documento'],
        'orden_compra' => ['codigo', 'solicitud_id', 'proveedor_id', 'fecha_entrega', 'condiciones', 'lineas', 'total', 'estado',
            'recepcion', 'movimiento', 'motivo', 'version', 'cotizacion', 'adjudicacion', 'factura', 'pago', 'documento'],
        // Inventario, etapa 2: almacenes, traslados y conteos físicos.
        'almacen' => ['codigo', 'nombre', 'infraestructura_id', 'ubicacion', 'activo', 'version'],
        'traslado_material' => ['codigo', 'material_origen_id', 'infraestructura_destino_id', 'material_destino_id', 'cantidad', 'estado', 'motivo', 'movimiento'],
        'conteo_inventario' => ['codigo', 'infraestructura_id', 'almacen_id', 'lineas', 'cantidades', 'estado', 'motivo', 'ajustes', 'version'],
        // Equipos de campo: tramos de tiempo trabajado (la nota y el motivo de anulación no se copian).
        'registro_tiempo' => ['user_id', 'tarea_trabajo_id', 'mantenimiento_id', 'proyecto_id', 'inicio', 'fin', 'nota', 'estado', 'motivo'],
        // Equipos de campo, etapa 2. El tipo de ausencia y su nota no se copian (dato personal).
        'ausencia' => ['user_id', 'tipo', 'desde', 'hasta', 'nota', 'estado', 'motivo'],
        // Plazos de atención (SLA, D-34 provisional).
        'politica_sla' => ['ambito', 'prioridad', 'horas_respuesta', 'horas_resolucion', 'vigente_desde', 'motivo'],
        // Documentos del activo: metadatos; nunca el contenido, la ruta ni el motivo.
        'documento_activo' => ['activo_id', 'tipo', 'titulo', 'vence', 'documento', 'estado', 'motivo'],
        // Encuesta de satisfacción: la calificación sí; el comentario no se copia.
        'encuesta_ticket' => ['ticket_id', 'calificacion', 'comentario'],
        // Inventario de consumo: material y movimientos de su libro (nombres de campo; motivos y referencias nunca se copian).
        'material' => ['codigo', 'nombre', 'unidad', 'infraestructura_id', 'ubicacion', 'descripcion', 'stock_minimo', 'punto_reorden',
            'activo', 'version', 'movimiento', 'tipo', 'cantidad', 'costo_unitario', 'actividad_id', 'mantenimiento_id', 'referencia', 'motivo',
            'almacen_id', 'controla_lotes', 'lotes', 'traslado', 'conteo'],
        'proceso' => ['codigo', 'nombre', 'descripcion', 'area_id', 'responsable_id', 'activo', 'accesos', 'motivo'],
        'subarea' => ['codigo', 'nombre', 'descripcion', 'proceso_id', 'responsable_id', 'activo', 'motivo'],
        'tipo_activo' => ['codigo', 'nombre', 'descripcion', 'activo', 'aplicabilidad'],
        'activo' => ['codigo', 'nombre', 'tipo_activo_id', 'proceso_id', 'subarea_id', 'ubicacion', 'marca', 'modelo', 'numero_serie',
            'descripcion', 'especificaciones', 'estado_tecnico', 'activo', 'fecha_puesta_servicio', 'responsable_id',
            // Fase 5 (D-09): generación, regeneración e invalidación del QR (el identificador nunca se copia).
            'qr'],
        'usuario' => ['name', 'email', 'telefono', 'cargo', 'rol', 'activo', 'area_id', 'designacion_economica', 'designacion_contractual',
            'dos_pasos', 'motivo', 'especialidades'],
        'area' => ['codigo', 'nombre', 'descripcion', 'responsable_id', 'activo', 'supervisores', 'aprobadores', 'motivo'],
        // Fase 4 (D-03/D-08): medición. Nunca observaciones, motivos ni textos libres.
        'medidor' => ['activo_id', 'variable_medicion_id', 'nombre', 'instalado_at', 'umbral_minimo', 'umbral_maximo', 'activo', 'sustitucion'],
        'lectura_medidor' => ['medidor_id', 'valor', 'medido_at', 'estado', 'motivos_revision', 'revision', 'correccion', 'observaciones'],
        'periodo_indisponibilidad' => ['activo_id', 'inicio_real_at', 'fin_real_at', 'programada', 'restablecido_por_id', 'causa', 'revision'],
        'variable_medicion' => ['codigo', 'nombre', 'unidad', 'tipo', 'decimales', 'descripcion', 'activo'],
        'alerta_condicion' => ['estado', 'decision', 'seguimiento', 'ticket_id', 'operacion_id', 'lecturas_asociadas'],
        'ticket' => ['codigo', 'tipo', 'titulo', 'descripcion', 'proceso_id', 'subarea_id', 'activo_id', 'infraestructura_id', 'prioridad',
            'mantenimiento_id', 'estado', 'responsable_id', 'asignacion', 'motivo', 'seguimiento', 'evidencia', 'resolucion', 'verificacion', 'rectificacion', 'proyecto_id',
            // B-19: ciclo de reapertura y vínculo con un ticket anterior (nombres de campo; el motivo nunca se copia).
            'reapertura', 'ticket_anterior_id'],
        // M8.1: ficha del proyecto (nombres de campo; nombre, objetivo, alcance y motivo nunca se copian).
        // B-31: el tipo (persona individual o empresa) es una clasificación, no un dato personal.
        'proveedor' => ['codigo', 'razon_social', 'nombre_comercial', 'identificador_registral', 'contacto_comercial', 'correo', 'telefono', 'direccion', 'activo', 'version', 'tipo', 'area_id', 'proceso_id'],
        // M10.1: presupuesto (nombres de campo; justificación, concepto y observaciones nunca se copian).
        'catalogo_presupuestario' => ['codigo', 'nombre', 'descripcion', 'activo'],
        // M10.2: compromisos económicos (nombres de campo; concepto, referencia y motivos nunca se copian).
        // M10.4: pagos (nombres de campo; referencia, observación y motivo nunca se copian como valor).
        // M10.5: conciliación (fotografía) y solicitud de cierre financiero.
        // M8.3: cronograma (nombres de campo; textos libres, responsabilidad y motivos nunca se copian).
        // M8.4: garantías contractuales (nombres de campo; coberturas, condiciones y motivos nunca se copian).
        // M11.3: una exportación no modifica campos.
        'reporte' => [],
        // Fase 5 (mejora 2): inspecciones dinámicas. Enunciados, respuestas, observaciones y fotos no se copian.
        'plantilla_inspeccion' => ['codigo', 'nombre', 'tipo_activo_id', 'activa', 'version', 'preguntas', 'permiso_trabajo'],
    ];

    /**
     * Valores no sensibles que pueden registrarse con antes/después: estados, roles, fechas e identificadores.
     * Textos libres (nombre, objetivo, descripción, motivos) nunca se copian a la bitácora.
     */
    private const VALORES = [
        'responsable_infraestructura' => ['supervisor_id', 'infraestructura_base_id', 'supervisor_financiero', 'usuario_id'],
        'sustitucion_supervisor' => ['infraestructura_id', 'titular_id', 'sustituto_id', 'inicio', 'fin', 'terminada_at'],
        'prestamo_operador' => ['operador_id', 'origen_id', 'destino_id', 'mantenimiento_id', 'proyecto_infraestructura_id', 'estado', 'inicio', 'fin', 'prorroga_hasta'],
        'infraestructura' => ['estado', 'motivo'],
        // Adquisiciones: identificadores y estados; nunca importes (B-23), justificaciones ni motivos.
        'solicitud_compra' => ['codigo', 'infraestructura_id', 'estado', 'version', 'cotizacion_id', 'proveedor_id'],
        'orden_compra' => ['codigo', 'solicitud_id', 'proveedor_id', 'estado', 'recepcion_id', 'movimiento_id', 'version',
            'cotizacion_id', 'factura_id', 'pago_id'],
        'almacen' => ['codigo', 'infraestructura_id', 'activo', 'version'],
        'traslado_material' => ['codigo', 'material_origen_id', 'infraestructura_destino_id', 'material_destino_id', 'cantidad', 'estado', 'movimiento_id'],
        'conteo_inventario' => ['codigo', 'infraestructura_id', 'almacen_id', 'estado', 'lineas', 'ajustes', 'version'],
        'registro_tiempo' => ['user_id', 'tarea_trabajo_id', 'mantenimiento_id', 'proyecto_id', 'estado'],
        'ausencia' => ['user_id', 'desde', 'hasta', 'estado'],
        'politica_sla' => ['ambito', 'prioridad', 'horas_respuesta', 'horas_resolucion'],
        'documento_activo' => ['activo_id', 'tipo', 'estado'],
        'encuesta_ticket' => ['ticket_id', 'calificacion'],
        // Identificadores, cantidades y existencias; nunca costos (B-23), motivos ni referencias.
        'material' => ['codigo', 'infraestructura_id', 'activo', 'stock_minimo', 'punto_reorden', 'version', 'movimiento_id', 'tipo',
            'cantidad', 'existencia_resultante', 'actividad_id', 'mantenimiento_id', 'almacen_id', 'controla_lotes', 'traslado_id', 'conteo_id'],
        'proceso' => ['codigo', 'area_id', 'responsable_id', 'activo', 'usuario_id', 'acceso_activo', 'motivo'],
        'subarea' => ['codigo', 'proceso_id', 'responsable_id', 'activo', 'motivo'],
        'tipo_activo' => ['codigo', 'activo', 'proceso_id', 'aplicable'],
        // Ubicación, marca, modelo, serie, descripción y especificaciones son texto libre: solo su nombre de campo.
        'activo' => ['codigo', 'tipo_activo_id', 'proceso_id', 'subarea_id', 'estado_tecnico', 'activo', 'fecha_puesta_servicio', 'responsable_id',
            // Fase 5 (D-09): solo identificadores internos del registro QR, nunca su token.
            'codigo_qr_id', 'codigo_qr_anterior_id'],
        'periodo_indisponibilidad' => ['activo_id', 'programada'],
        // Plantillas: número de versión, regla de periodicidad estructurada, número de criterios y alcance
        // de cada regla de aplicabilidad. Nombres, descripciones, indicaciones y criterios nunca se copian.
        // D-04 §2.4: parámetros de la designación económica como identificadores, fechas y estados; el motivo queda
        // en el evento de la designación, no en la bitácora.
        'usuario' => ['rol', 'activo', 'area_id', 'designacion_id', 'facultad', 'proceso_id', 'operacion_id', 'excepcional',
            'acto_tipo', 'acto_id', 'acto_version', 'vigente_desde', 'vigente_hasta', 'designacion_activa', 'causa'],
        // M5.3: designación de aprobadores como identificador y estado de la designación.
        'area' => ['codigo', 'activo', 'responsable_id', 'supervisores', 'aprobador_id', 'aprobador_activo', 'motivo'],
        // M5.1: contexto de la orden y plantilla/versión del catálogo solo como identificadores.
        // M5.3: solicitud (id, tipo, número) y estados de la solicitud y de la autorización; observaciones y
        // motivos nunca se copian (quedan en la propia solicitud).
        // Tareas, notas y evidencias se identifican por su id; títulos, contenidos y archivos nunca se copian.
        // Reservas: identificadores, cantidades, período y estado; el motivo de cancelación nunca se copia.
        // M6.1: alcance, plantilla/versión y responsable como identificadores; periodicidad estructurada y fechas.
        // Nombre y descripción del plan nunca se copian.
        'medidor' => ['activo_id', 'variable_medicion_id', 'instalado_at', 'umbral_minimo', 'umbral_maximo', 'activo', 'medidor_anterior_id',
            'medidor_nuevo_id', 'lectura_final_id', 'lectura_inicial_id', 'base_valor', 'base_acumulado', 'planes_trasladados'],
        'lectura_medidor' => ['medidor_id', 'activo_id', 'lectura_id', 'valor', 'valor_equivalente', 'medido_at', 'estado', 'motivos_revision',
            'origen', 'corrige_lectura_id', 'motivo_correccion', 'motivo_decision', 'operacion_id', 'intervencion_id'],
        'variable_medicion' => ['codigo', 'unidad', 'tipo', 'decimales', 'activo'],
        'alerta_condicion' => ['medidor_id', 'activo_id', 'lectura_id', 'condicion', 'estado', 'ticket_id', 'operacion_id', 'lecturas_asociadas'],
        'ticket' => ['codigo', 'tipo', 'proceso_id', 'subarea_id', 'activo_id', 'infraestructura_id', 'prioridad', 'estado', 'mantenimiento_id',
            'responsable_id', 'asignacion_id', 'seguimiento_id', 'evidencia_id', 'orden_correctiva_id', 'operacion_id',
            'resolucion_id', 'verificacion_id', 'rectificacion_id', 'decision', 'version', 'proyecto_id', 'vinculo_id',
            // B-19/B-20/B-28: identificadores del ciclo, del ticket anterior, la marca de cierre sin intervención y el
            // ciclo de verificación.
            'reapertura_id', 'ticket_anterior_id', 'sin_intervencion', 'evidencias', 'ciclo'],
        // M8.1: orden central, modalidad, coordinador, período y número de versión; textos libres no.
        // B-31: el alcance regularizado (identificadores de área y proceso, antes y después), nunca datos de contacto.
        'proveedor' => ['codigo', 'activo', 'version', 'tipo', 'area_id', 'proceso_id'],
        // M10.1: identificadores, números de versión, estados e importes exactos (texto); nunca textos libres.
        'catalogo_presupuestario' => ['tipo', 'codigo', 'activo'],
        // M10.2: identificadores, estados, importes exactos (texto) y versión autorizada aplicada; nunca motivos.
        // M10.5: identificadores, resultado, importes exactos (texto) y huella; nunca detalles de comprobantes,
        // nombres, rutas, referencias bancarias ni textos libres.
        // M11.3: metadatos de una exportación; nunca su contenido, filtros con datos ni rutas temporales.
        'reporte' => ['reporte', 'formato', 'filas', 'resultado', 'alcance'],
        'plantilla_inspeccion' => ['codigo', 'tipo_activo_id', 'activa', 'version', 'version_plantilla_id', 'preguntas', 'permiso_trabajo'],
        // La huella SHA-256 identifica el contenido confirmado sin copiarlo.
    ];

    /**
     * Evento sobre una cuenta de usuario.
     *
     * @param  User|null  $usuario  cuenta afectada
     * @param  list<string>  $campos  nombres de campos modificados; nunca sus valores
     * @param  array<string, array{antes: mixed, despues: mixed}>  $valores  solo rol, estado y área
     * @param  User|null  $actor  quien ejecuta la acción; por defecto, la misma cuenta afectada
     */
    public function registrar(string $accion, ?User $usuario = null, array $campos = [], ?User $actor = null, array $valores = []): void
    {
        $this->insertar($accion, 'usuario', $usuario?->id, $usuario?->id, ($actor ?? $usuario)?->id, $campos, $valores);
    }

    /**
     * Evento sobre un área. $usuario identifica a la cuenta afectada cuando la hay
     * (por ejemplo, un supervisor retirado), para que aparezca también en su historial.
     */
    public function registrarArea(string $accion, Area $area, ?User $actor, array $campos = [], array $valores = [], ?User $usuario = null): void
    {
        $this->insertar($accion, 'area', $area->id, $usuario?->id, $actor?->id, $campos, $valores);
    }

    /** Adquisiciones: actos sobre una solicitud o una orden de compra. */
    public function registrarCompra(string $accion, SolicitudCompra|OrdenCompra $compra, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, $compra instanceof SolicitudCompra ? 'solicitud_compra' : 'orden_compra', $compra->id, null, $actor->id, $campos, $valores);
    }

    /** Inventario de consumo: alta, cambios y movimientos del libro de un material. */
    public function registrarMaterial(string $accion, Material $material, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'material', $material->id, null, $actor->id, $campos, $valores);
    }

    /** Inventario, etapa 2: almacén, traslado o conteo físico. */
    public function registrarInventario(string $accion, Almacen|TrasladoMaterial|ConteoInventario $registro, User $actor, array $campos = [], array $valores = []): void
    {
        $entidad = match (true) {
            $registro instanceof Almacen => 'almacen',
            $registro instanceof TrasladoMaterial => 'traslado_material',
            default => 'conteo_inventario',
        };
        $this->insertar($accion, $entidad, $registro->id, null, $actor->id, $campos, $valores);
    }

    /** Equipos de campo: inicio, pausa o anulación de un tramo de tiempo trabajado. */
    public function registrarTiempo(string $accion, RegistroTiempo $registro, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'registro_tiempo', $registro->id, null, $actor->id, $campos, $valores);
    }

    /** Documentos del activo: alta o retiro. */
    public function registrarDocumentoActivo(string $accion, DocumentoActivo $documento, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'documento_activo', $documento->id, null, $actor->id, $campos, $valores);
    }

    public function registrarOrganizacion(string $accion, Proceso|Subarea $ficha, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, $ficha instanceof Proceso ? 'proceso' : 'subarea', $ficha->id, null, $actor->id, $campos, $valores);
    }

    /** Fase 2: baja o reactivación de una infraestructura crítica. */
    public function registrarInfraestructura(string $accion, InfraestructuraCritica $infraestructura, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'infraestructura', $infraestructura->id, null, $actor->id, $campos, $valores);
    }

    /** Evento sobre un tipo de activo (incluida su aplicabilidad a procesos) o sobre un activo individual. */
    public function registrarActivos(string $accion, TipoActivo|Activo $ficha, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, $ficha instanceof TipoActivo ? 'tipo_activo' : 'activo', $ficha->id, null, $actor->id, $campos, $valores);
    }

    /**
     * Versión reducida, etapa 1: organización por infraestructura. $tipo es responsable_infraestructura (entidad: la
     * infraestructura o la cuenta), sustitucion_supervisor o prestamo_operador; $usuario, la cuenta afectada.
     */
    public function registrarOrganizacionInfraestructura(string $accion, string $tipo, int $entidadId, User $actor, ?User $usuario = null, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, $tipo, $entidadId, $usuario?->id, $actor->id, $campos, $valores);
    }

    /** Fase 4: medidores, lecturas, variables de medición y alertas de condición. */
    public function registrarMedicion(string $accion, string $tipo, int $entidadId, ?User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, $tipo, $entidadId, null, $actor?->id, $campos, $valores);
    }

    public function registrarTicket(string $accion, Ticket $ticket, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'ticket', $ticket->id, null, $actor->id, $campos, $valores);
    }

    public function registrarProveedor(string $accion, Proveedor $proveedor, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'proveedor', $proveedor->id, null, $actor->id, $campos, $valores);
    }

    /** M10.1: alta o cambio de estado de una moneda o categoría presupuestaria. */
    public function registrarCatalogoPresupuestario(string $accion, Moneda|CategoriaPresupuestaria $ficha, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'catalogo_presupuestario', $ficha->id, null, $actor->id, $campos, $valores + ['tipo' => $ficha instanceof Moneda ? 'moneda' : 'categoria']);
    }

    /**
     * M11.3: exportación de un reporte (generada o rechazada por límite). Solo metadatos: clave del catálogo, formato,
     * número de filas, resultado y rol del actor; sin entidad de negocio asociada y sin modificar registros de negocio.
     */
    public function registrarExportacion(User $actor, string $reporte, string $formato, int $filas, string $resultado): void
    {
        $this->insertar('reporte.exportado', 'reporte', null, null, $actor->id, [], [
            'reporte' => $reporte, 'formato' => $formato, 'filas' => $filas, 'resultado' => $resultado,
            'alcance' => $actor->rolDefinido()?->value,
        ]);
    }

    private function insertar(string $accion, string $tipo, ?int $entidadId, ?int $usuarioId, ?int $actorId, array $campos, array $valores): void
    {
        // Nunca registrar credenciales, tokens, cookies ni datos personales.
        $valores = array_intersect_key($valores, array_flip(self::VALORES[$tipo]));

        DB::table('eventos_auditoria')->insert([
            'user_id' => $usuarioId,
            'actor_id' => $actorId,
            'entidad_tipo' => $entidadId === null ? null : $tipo,
            'entidad_id' => $entidadId,
            'accion' => $accion,
            'campos' => json_encode(array_values(array_intersect($campos, self::CAMPOS[$tipo])), JSON_THROW_ON_ERROR),
            'valores' => $valores === [] ? null : json_encode($valores, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}

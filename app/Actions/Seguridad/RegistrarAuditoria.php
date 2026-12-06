<?php

namespace App\Actions\Seguridad;

use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Almacen;
use App\Models\Area;
use App\Models\Ausencia;
use App\Models\CatalogoActividad;
use App\Models\CategoriaPresupuestaria;
use App\Models\CierreFinanciero;
use App\Models\CompromisoPresupuestario;
use App\Models\ConteoInventario;
use App\Models\Contrato;
use App\Models\Cuadrilla;
use App\Models\DocumentoActivo;
use App\Models\EncuestaTicket;
use App\Models\Especialidad;
use App\Models\GarantiaContrato;
use App\Models\Gasto;
use App\Models\InfraestructuraCritica;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\OrdenCompra;
use App\Models\Pago;
use App\Models\PlanMantenimiento;
use App\Models\PoliticaSla;
use App\Models\Presupuesto;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\Recurso;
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
        'solicitud_compra' => ['codigo', 'area_id', 'proceso_id', 'justificacion', 'lineas', 'estado', 'motivo', 'version', 'origen',
            'cotizacion', 'proveedor_id', 'validez', 'documento'],
        'orden_compra' => ['codigo', 'solicitud_id', 'proveedor_id', 'fecha_entrega', 'condiciones', 'lineas', 'total', 'estado',
            'recepcion', 'movimiento', 'motivo', 'version', 'cotizacion', 'adjudicacion', 'factura', 'pago', 'documento'],
        // Inventario, etapa 2: almacenes, traslados y conteos físicos.
        'almacen' => ['codigo', 'nombre', 'area_id', 'ubicacion', 'activo', 'version'],
        'traslado_material' => ['codigo', 'material_origen_id', 'area_destino_id', 'material_destino_id', 'cantidad', 'estado', 'motivo', 'movimiento'],
        'conteo_inventario' => ['codigo', 'area_id', 'almacen_id', 'lineas', 'cantidades', 'estado', 'motivo', 'ajustes', 'version'],
        // Equipos de campo: tramos de tiempo trabajado (la nota y el motivo de anulación no se copian).
        'registro_tiempo' => ['user_id', 'tarea_trabajo_id', 'mantenimiento_id', 'proyecto_id', 'inicio', 'fin', 'nota', 'estado', 'motivo'],
        // Equipos de campo, etapa 2. El tipo de ausencia y su nota no se copian (dato personal).
        'cuadrilla' => ['codigo', 'nombre', 'area_id', 'proceso_id', 'activo', 'version', 'integrante', 'lider', 'user_id'],
        'ausencia' => ['user_id', 'tipo', 'desde', 'hasta', 'nota', 'estado', 'motivo'],
        // Plazos de atención (SLA, D-34 provisional).
        'politica_sla' => ['ambito', 'prioridad', 'horas_respuesta', 'horas_resolucion', 'vigente_desde', 'motivo'],
        // Documentos del activo: metadatos; nunca el contenido, la ruta ni el motivo.
        'documento_activo' => ['activo_id', 'tipo', 'titulo', 'vence', 'documento', 'estado', 'motivo'],
        'especialidad' => ['codigo', 'nombre', 'activo'],
        // Encuesta de satisfacción: la calificación sí; el comentario no se copia.
        'encuesta_ticket' => ['ticket_id', 'calificacion', 'comentario'],
        // Inventario de consumo: material y movimientos de su libro (nombres de campo; motivos y referencias nunca se copian).
        'material' => ['codigo', 'nombre', 'unidad', 'area_id', 'proceso_id', 'ubicacion', 'descripcion', 'stock_minimo', 'punto_reorden',
            'activo', 'version', 'movimiento', 'tipo', 'cantidad', 'costo_unitario', 'actividad_id', 'mantenimiento_id', 'referencia', 'motivo',
            'almacen_id', 'controla_lotes', 'lotes', 'traslado', 'conteo'],
        'proceso' => ['codigo', 'nombre', 'descripcion', 'area_id', 'responsable_id', 'activo', 'accesos', 'motivo'],
        'subarea' => ['codigo', 'nombre', 'descripcion', 'proceso_id', 'responsable_id', 'activo', 'motivo'],
        'tipo_activo' => ['codigo', 'nombre', 'descripcion', 'activo', 'aplicabilidad'],
        'activo' => ['codigo', 'nombre', 'tipo_activo_id', 'proceso_id', 'subarea_id', 'ubicacion', 'marca', 'modelo', 'numero_serie',
            'descripcion', 'especificaciones', 'estado_tecnico', 'activo', 'fecha_puesta_servicio', 'responsable_id',
            // Fase 5 (D-09): generación, regeneración e invalidación del QR (el identificador nunca se copia).
            'qr'],
        'catalogo_actividad' => ['codigo', 'nombre', 'descripcion', 'objetivo', 'indicaciones', 'evidencia_requerida', 'evidencia_detalle',
            'periodicidad', 'criterios', 'activo', 'aplicabilidad'],
        'usuario' => ['name', 'email', 'telefono', 'cargo', 'rol', 'activo', 'area_id', 'designacion_economica', 'designacion_contractual',
            'dos_pasos', 'motivo', 'especialidades'],
        'area' => ['codigo', 'nombre', 'descripcion', 'responsable_id', 'activo', 'supervisores', 'aprobadores', 'motivo'],
        'operacion' => ['codigo', 'nombre', 'objetivo', 'descripcion', 'area_id', 'supervisor_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado',
            'proceso_id', 'subarea_id', 'activo_id', 'autorizacion', 'recepcion',
            // M6.3: intervención técnica (nombres de campo; los textos nunca se copian).
            'intervencion', 'tipo', 'resultado', 'inicio_real', 'fin_real', 'ejecutor_id', 'indisponibilidad_minutos',
            'diagnostico', 'trabajo_realizado', 'observaciones', 'recomendaciones',
            // B-26: período de indisponibilidad vinculado a la intervención.
            'periodo_indisponibilidad_id',
            // M6.4: correctivo (nombres de campo; la falla reportada y la detectada nunca se copian).
            'correctivo', 'falla_reportada', 'falla_detectada'],
        'actividad' => ['codigo', 'operacion_id', 'nombre', 'descripcion', 'responsable_id', 'prioridad', 'fecha_inicio', 'fecha_limite',
            'estado', 'avance_manual', 'tareas', 'tarea', 'titulo', 'nota', 'evidencia', 'catalogo_actividad_id', 'version_catalogo_actividad_id'],
        'recurso' => ['codigo', 'nombre', 'categoria', 'tipo', 'marca_modelo', 'numero_serie', 'cantidad_total', 'unidad', 'estado',
            'area_id', 'ubicacion', 'descripcion', 'reserva',
            // M9.1: contexto organizativo, observaciones, versión y motivo de inactivación (solo nombres de campo).
            'proceso_id', 'subarea_id', 'activo_id', 'observaciones', 'version', 'motivo',
            // B-17: solicitud de préstamo pendiente (finalidad y token nunca se copian).
            'solicitud_prestamo',
            // Fase 5 (D-09): QR del recurso (el identificador nunca se copia).
            'qr'],
        'plan_mantenimiento' => ['codigo', 'nombre', 'descripcion', 'proceso_id', 'subarea_id', 'activo_id', 'catalogo_actividad_id',
            'version_catalogo_actividad_id', 'responsable_id', 'periodicidad', 'tiempo_intervalo', 'tiempo_unidad', 'uso_intervalo',
            'uso_unidad', 'combinacion', 'fecha_inicio', 'proxima_fecha', 'activo',
            // M6.2: configuración de generación y ocurrencias.
            'supervisor_id', 'ejecutor_id', 'prioridad', 'plazo_dias', 'ocurrencia', 'operacion_id', 'motivos', 'motivo_revision',
            // Fase 4 (D-08): medidor y ciclos de uso.
            'medidor_id', 'ciclo', 'referencia'],
        // Fase 4 (D-03/D-08): medición. Nunca observaciones, motivos ni textos libres.
        'medidor' => ['activo_id', 'variable_medicion_id', 'nombre', 'instalado_at', 'umbral_minimo', 'umbral_maximo', 'activo', 'sustitucion'],
        'lectura_medidor' => ['medidor_id', 'valor', 'medido_at', 'estado', 'motivos_revision', 'revision', 'correccion', 'observaciones'],
        'periodo_indisponibilidad' => ['activo_id', 'inicio_real_at', 'fin_real_at', 'programada', 'restablecido_por_id', 'causa', 'revision'],
        'variable_medicion' => ['codigo', 'nombre', 'unidad', 'tipo', 'decimales', 'descripcion', 'activo'],
        'alerta_condicion' => ['estado', 'decision', 'seguimiento', 'ticket_id', 'operacion_id', 'lecturas_asociadas'],
        'ticket' => ['codigo', 'tipo', 'titulo', 'descripcion', 'proceso_id', 'subarea_id', 'activo_id', 'infraestructura_id', 'prioridad',
            'estado', 'responsable_id', 'asignacion', 'motivo', 'seguimiento', 'evidencia', 'resolucion', 'verificacion', 'rectificacion', 'proyecto_id',
            // B-19: ciclo de reapertura y vínculo con un ticket anterior (nombres de campo; el motivo nunca se copia).
            'reapertura', 'ticket_anterior_id'],
        // M8.1: ficha del proyecto (nombres de campo; nombre, objetivo, alcance y motivo nunca se copian).
        'proyecto' => ['codigo', 'operacion_id', 'nombre', 'objetivo', 'alcance', 'modalidad', 'justificacion_mixta', 'coordinador_id', 'fecha_inicio', 'fecha_limite', 'motivo', 'version'],
        // B-31: el tipo (persona individual o empresa) es una clasificación, no un dato personal.
        'proveedor' => ['codigo', 'razon_social', 'nombre_comercial', 'identificador_registral', 'contacto_comercial', 'correo', 'telefono', 'direccion', 'activo', 'version', 'tipo', 'area_id', 'proceso_id'],
        'contrato' => ['codigo', 'proyecto_id', 'referencia', 'objeto', 'alcance', 'valor', 'moneda', 'fecha_inicio', 'fecha_vencimiento', 'fecha_formalizacion', 'estado', 'proveedores', 'documento', 'version'],
        // M10.1: presupuesto (nombres de campo; justificación, concepto y observaciones nunca se copian).
        'presupuesto' => ['moneda_id', 'justificacion', 'version', 'estado', 'total_estimado', 'partida', 'categoria_presupuestaria_id', 'concepto',
            'cantidad', 'unidad', 'precio_unitario', 'importe', 'orden', 'autorizacion'],
        'catalogo_presupuestario' => ['codigo', 'nombre', 'descripcion', 'activo'],
        // M10.2: compromisos económicos (nombres de campo; concepto, referencia y motivos nunca se copian).
        'compromiso' => ['codigo', 'concepto', 'importe_original', 'importe_vigente', 'partida_presupuesto_id', 'contrato_id', 'estado', 'motivo'],
        'gasto' => ['codigo', 'operacion_id', 'compromiso_presupuestario_id', 'partida_presupuesto_id', 'contrato_id', 'importe', 'estado', 'comprobante', 'fecha_incurrido', 'motivo'],
        // M10.4: pagos (nombres de campo; referencia, observación y motivo nunca se copian como valor).
        'pago' => ['importe', 'fecha_pago', 'metodo', 'referencia', 'proveedor_id', 'estado', 'comprobante'],
        // M10.5: conciliación (fotografía) y solicitud de cierre financiero.
        'conciliacion' => ['resultado'],
        'cierre_financiero' => ['estado'],
        // M8.3: cronograma (nombres de campo; textos libres, responsabilidad y motivos nunca se copian).
        'hito' => ['codigo', 'nombre', 'descripcion', 'resultado_esperado', 'fecha_inicio', 'fecha_fin', 'orden', 'estado', 'motivo', 'version'],
        'entregable' => ['codigo', 'hito_id', 'nombre', 'descripcion', 'criterio_aceptacion', 'fecha_comprometida', 'tipo_ejecucion', 'actividad_id', 'estado', 'motivo', 'version', 'presentacion', 'decision'],
        'asignacion_ejecutor' => ['entregable_id', 'tipo', 'usuario_id', 'proveedor_id', 'contrato_id', 'responsabilidad', 'fecha_inicio', 'fecha_fin', 'activa', 'motivo', 'version'],
        // M8.4: garantías contractuales (nombres de campo; coberturas, condiciones y motivos nunca se copian).
        'garantia' => ['codigo', 'contrato_id', 'tipo', 'cobertura', 'condiciones', 'fecha_inicio', 'fecha_vencimiento', 'motivo', 'version', 'documento'],
        // M11.3: una exportación no modifica campos.
        'reporte' => [],
        // Fase 5 (mejora 2): inspecciones dinámicas. Enunciados, respuestas, observaciones y fotos no se copian.
        'plantilla_inspeccion' => ['codigo', 'nombre', 'tipo_activo_id', 'activa', 'version', 'preguntas', 'permiso_trabajo'],
        'inspeccion' => ['codigo', 'plantilla_inspeccion_id', 'version', 'proceso_id', 'subarea_id', 'activo_id', 'operacion_id',
            'actividad_id', 'resultado', 'respuestas', 'hallazgos', 'fotos', 'firma'],
    ];

    /**
     * Valores no sensibles que pueden registrarse con antes/después: estados, roles, fechas e identificadores.
     * Textos libres (nombre, objetivo, descripción, motivos) nunca se copian a la bitácora.
     */
    private const VALORES = [
        'responsable_infraestructura' => ['supervisor_id', 'infraestructura_base_id', 'supervisor_financiero', 'usuario_id'],
        'sustitucion_supervisor' => ['infraestructura_id', 'titular_id', 'sustituto_id', 'inicio', 'fin', 'terminada_at'],
        'prestamo_operador' => ['operador_id', 'origen_id', 'destino_id', 'mantenimiento_id', 'proyecto_id', 'estado', 'inicio', 'fin', 'prorroga_hasta'],
        'infraestructura' => ['estado', 'motivo'],
        // Adquisiciones: identificadores y estados; nunca importes (B-23), justificaciones ni motivos.
        'solicitud_compra' => ['codigo', 'area_id', 'proceso_id', 'estado', 'version', 'cotizacion_id', 'proveedor_id'],
        'orden_compra' => ['codigo', 'solicitud_id', 'proveedor_id', 'estado', 'recepcion_id', 'movimiento_id', 'version',
            'cotizacion_id', 'factura_id', 'pago_id'],
        'almacen' => ['codigo', 'area_id', 'activo', 'version'],
        'traslado_material' => ['codigo', 'material_origen_id', 'area_destino_id', 'material_destino_id', 'cantidad', 'estado', 'movimiento_id'],
        'conteo_inventario' => ['codigo', 'area_id', 'almacen_id', 'estado', 'lineas', 'ajustes', 'version'],
        'registro_tiempo' => ['user_id', 'tarea_trabajo_id', 'mantenimiento_id', 'proyecto_id', 'estado'],
        'cuadrilla' => ['codigo', 'area_id', 'proceso_id', 'activo', 'version', 'user_id', 'lider'],
        'ausencia' => ['user_id', 'desde', 'hasta', 'estado'],
        'politica_sla' => ['ambito', 'prioridad', 'horas_respuesta', 'horas_resolucion'],
        'documento_activo' => ['activo_id', 'tipo', 'estado'],
        'especialidad' => ['codigo', 'activo'],
        'encuesta_ticket' => ['ticket_id', 'calificacion'],
        // Identificadores, cantidades y existencias; nunca costos (B-23), motivos ni referencias.
        'material' => ['codigo', 'area_id', 'proceso_id', 'activo', 'stock_minimo', 'punto_reorden', 'version', 'movimiento_id', 'tipo',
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
        'catalogo_actividad' => ['codigo', 'activo', 'version', 'periodicidad', 'tiempo_unidad', 'tiempo_intervalo', 'uso_unidad',
            'uso_intervalo', 'combinacion', 'evidencia_requerida', 'criterios', 'aplicacion_id', 'nivel', 'proceso_id', 'subarea_id',
            'tipo_activo_id', 'activo_id', 'aplicacion_activa'],
        // D-04 §2.4: parámetros de la designación económica como identificadores, fechas y estados; el motivo queda
        // en el evento de la designación, no en la bitácora.
        'usuario' => ['rol', 'activo', 'area_id', 'designacion_id', 'facultad', 'proceso_id', 'operacion_id', 'excepcional',
            'acto_tipo', 'acto_id', 'acto_version', 'vigente_desde', 'vigente_hasta', 'designacion_activa', 'causa'],
        // M5.3: designación de aprobadores como identificador y estado de la designación.
        'area' => ['codigo', 'activo', 'responsable_id', 'supervisores', 'aprobador_id', 'aprobador_activo', 'motivo'],
        // M5.1: contexto de la orden y plantilla/versión del catálogo solo como identificadores.
        // M5.3: solicitud (id, tipo, número) y estados de la solicitud y de la autorización; observaciones y
        // motivos nunca se copian (quedan en la propia solicitud).
        'operacion' => ['codigo', 'area_id', 'supervisor_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado', 'proceso_id', 'subarea_id', 'activo_id',
            'solicitud_id', 'solicitud_tipo', 'solicitud_numero', 'solicitud_estado', 'autorizacion',
            // M5.4: recepción técnica (id, número y estado); observaciones y motivos quedan en la propia recepción.
            'recepcion_id', 'recepcion_numero', 'recepcion_estado',
            // M6.3: intervención (id, revisión, tipo, resultado, instantes, ejecutor, minutos y activo); diagnóstico,
            // trabajo, observaciones, recomendaciones y motivo de corrección quedan en la propia revisión.
            'intervencion_id', 'intervencion_revision', 'tipo_intervencion', 'resultado_intervencion', 'inicio_real', 'fin_real',
            'ejecutor_id', 'indisponibilidad_minutos', 'activo_intervenido_id',
            // B-26: identificador del período de indisponibilidad vinculado.
            'periodo_indisponibilidad_id',
            // M6.4: orden correctiva (id, origen, instante del reporte, autor y actividad creada); el texto de la falla no.
            'orden_correctiva_id', 'origen_correctivo', 'fecha_reporte', 'reportado_por_id', 'actividad_id', 'ticket_id'],
        // Tareas, notas y evidencias se identifican por su id; títulos, contenidos y archivos nunca se copian.
        'actividad' => ['codigo', 'operacion_id', 'responsable_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado',
            'avance_manual', 'tareas', 'tarea_id', 'tarea_estado', 'evidencia_id', 'reprogramacion_id', 'catalogo_actividad_id', 'version_catalogo_actividad_id'],
        // Reservas: identificadores, cantidades, período y estado; el motivo de cancelación nunca se copia.
        'recurso' => ['codigo', 'categoria', 'tipo', 'cantidad_total', 'estado', 'area_id',
            'reserva_id', 'reserva_estado', 'operacion_id', 'actividad_id', 'cantidad', 'inicio', 'fin',
            // M9.1: identificadores de contexto y número de versión; observaciones y motivo nunca se copian.
            'proceso_id', 'subarea_id', 'activo_id', 'version',
            // B-17: identificador de la solicitud de préstamo pendiente.
            'solicitud_prestamo_id',
            // M9.3: movimiento físico (identificadores y cantidades); observaciones y token nunca se copian.
            'movimiento_id', 'pendiente', 'responsable_id',
            // M9.4: cancelación causada por una orden o actividad (origen y transición M5); el motivo nunca se copia.
            'origen_cancelacion', 'transicion_id',
            // Fase 5 (D-09): identificadores internos del registro QR, nunca su token.
            'codigo_qr_id', 'codigo_qr_anterior_id'],
        // M6.1: alcance, plantilla/versión y responsable como identificadores; periodicidad estructurada y fechas.
        // Nombre y descripción del plan nunca se copian.
        'plan_mantenimiento' => ['codigo', 'activo', 'proceso_id', 'subarea_id', 'activo_id', 'catalogo_actividad_id',
            'version_catalogo_actividad_id', 'responsable_id', 'periodicidad', 'tiempo_intervalo', 'tiempo_unidad', 'uso_intervalo',
            'uso_unidad', 'combinacion', 'fecha_inicio', 'proxima_fecha',
            // M6.2: IDs y claves estables (el motivo de revisión queda en la ocurrencia, no en la bitácora).
            'supervisor_id', 'ejecutor_id', 'prioridad', 'plazo_dias', 'ocurrencia_id', 'fecha_programada', 'estado_ocurrencia',
            'operacion_id', 'actividad_id', 'motivos', 'origen', 'lote',
            'medidor_id', 'ciclo_id', 'ciclo_numero', 'estado_ciclo', 'lectura_id', 'clave_hito', 'criterio', 'hito'],
        'medidor' => ['activo_id', 'variable_medicion_id', 'instalado_at', 'umbral_minimo', 'umbral_maximo', 'activo', 'medidor_anterior_id',
            'medidor_nuevo_id', 'lectura_final_id', 'lectura_inicial_id', 'base_valor', 'base_acumulado', 'planes_trasladados'],
        'lectura_medidor' => ['medidor_id', 'activo_id', 'lectura_id', 'valor', 'valor_equivalente', 'medido_at', 'estado', 'motivos_revision',
            'origen', 'corrige_lectura_id', 'motivo_correccion', 'motivo_decision', 'operacion_id', 'intervencion_id'],
        'variable_medicion' => ['codigo', 'unidad', 'tipo', 'decimales', 'activo'],
        'alerta_condicion' => ['medidor_id', 'activo_id', 'lectura_id', 'condicion', 'estado', 'ticket_id', 'operacion_id', 'lecturas_asociadas'],
        'ticket' => ['codigo', 'tipo', 'proceso_id', 'subarea_id', 'activo_id', 'infraestructura_id', 'prioridad', 'estado',
            'responsable_id', 'asignacion_id', 'seguimiento_id', 'evidencia_id', 'orden_correctiva_id', 'operacion_id',
            'resolucion_id', 'verificacion_id', 'rectificacion_id', 'decision', 'version', 'proyecto_id', 'vinculo_id',
            // B-19/B-20/B-28: identificadores del ciclo, del ticket anterior, la marca de cierre sin intervención y el
            // ciclo de verificación.
            'reapertura_id', 'ticket_anterior_id', 'sin_intervencion', 'evidencias', 'ciclo'],
        // M8.1: orden central, modalidad, coordinador, período y número de versión; textos libres no.
        'proyecto' => ['codigo', 'operacion_id', 'modalidad', 'coordinador_id', 'fecha_inicio', 'fecha_limite', 'version'],
        // B-31: el alcance regularizado (identificadores de área y proceso, antes y después), nunca datos de contacto.
        'proveedor' => ['codigo', 'activo', 'version', 'tipo', 'area_id', 'proceso_id'],
        'contrato' => ['codigo', 'proyecto_id', 'estado', 'version', 'documento_id'],
        // M10.1: identificadores, números de versión, estados e importes exactos (texto); nunca textos libres.
        'presupuesto' => ['operacion_id', 'moneda_id', 'version_id', 'version_numero', 'version_base_id', 'version_estado', 'total_estimado',
            'partida_id', 'categoria_presupuestaria_id', 'cantidad', 'precio_unitario', 'importe', 'solicitud_id', 'solicitud_numero', 'version_autorizada_id'],
        'catalogo_presupuestario' => ['tipo', 'codigo', 'activo'],
        // M10.2: identificadores, estados, importes exactos (texto) y versión autorizada aplicada; nunca motivos.
        'compromiso' => ['codigo', 'operacion_id', 'presupuesto_id', 'partida_presupuesto_id', 'contrato_id', 'contrato_version', 'estado',
            'movimiento_id', 'importe', 'importe_anterior', 'importe_vigente', 'importe_liberado', 'version_autorizada_id', 'version_numero',
            'origen', 'transicion_id', 'solicitud_id', 'tipo',
            // B-07: reducción del saldo no ejecutado dentro del cumplimiento y evidencia del acto (solo su ID).
            'por_cumplimiento', 'evidencia_id'],
        'gasto' => ['codigo', 'operacion_id', 'compromiso_presupuestario_id', 'partida_presupuesto_id', 'contrato_id', 'importe', 'estado',
            'comprobante_id', 'movimiento_id', 'corrige_gasto_id', 'tipo', 'tamano', 'mime', 'sha256', 'solicitud_id', 'ajuste_poscierre_id'],
        'pago' => ['codigo', 'operacion_id', 'gasto_id', 'compromiso_presupuestario_id', 'contrato_id', 'proveedor_id', 'importe',
            'metodo', 'con_referencia', 'estado', 'movimiento_id', 'comprobante_id', 'tipo', 'tamano', 'mime', 'sha256',
            // B-06: actos de corrección (IDs e importes; nunca motivos, referencias ni contenido de la evidencia).
            'solicitud_id', 'reintegro_id', 'importe_reintegro', 'evidencia_id', 'estado_pago', 'corrige_pago_id',
            // B-08 (D-22): ajuste poscierre que habilitó el acto en una orden terminal.
            'ajuste_poscierre_id'],
        // M10.5: identificadores, resultado, importes exactos (texto) y huella; nunca detalles de comprobantes,
        // nombres, rutas, referencias bancarias ni textos libres.
        'conciliacion' => ['operacion_id', 'resultado', 'moneda_id', 'version_autorizada_id', 'autorizado', 'comprometido', 'gastado',
            'pagado', 'pendiente_pago', 'desviacion', 'desviacion_pct', 'huella'],
        'cierre_financiero' => ['codigo', 'operacion_id', 'cierre_id', 'conciliacion_id', 'estado', 'huella', 'resultado',
            // B-08 (D-20 a D-24): tipo y ciclo del cierre, reapertura o ajuste (IDs, estados y facultad; nunca motivos).
            'tipo', 'ciclo', 'reapertura_id', 'ajuste_id', 'acto', 'pago_id', 'gasto_id', 'evidencia_id', 'excluye_confirmador',
            'facultad', 'ciclo_nuevo'],
        'hito' => ['proyecto_id', 'version'],
        'entregable' => ['proyecto_id', 'version', 'presentacion_id', 'decision_id', 'decision', 'evidencia_id'],
        'asignacion_ejecutor' => ['proyecto_id', 'version', 'entregable_id', 'tipo', 'usuario_id', 'proveedor_id', 'contrato_id', 'activa'],
        'garantia' => ['contrato_id', 'version', 'documento_id'],
        // M11.3: metadatos de una exportación; nunca su contenido, filtros con datos ni rutas temporales.
        'reporte' => ['reporte', 'formato', 'filas', 'resultado', 'alcance'],
        'plantilla_inspeccion' => ['codigo', 'tipo_activo_id', 'activa', 'version', 'version_plantilla_id', 'preguntas', 'permiso_trabajo'],
        // La huella SHA-256 identifica el contenido confirmado sin copiarlo.
        'inspeccion' => ['codigo', 'plantilla_inspeccion_id', 'version_plantilla_id', 'version', 'proceso_id', 'subarea_id', 'activo_id',
            'operacion_id', 'actividad_id', 'resultado', 'respuestas', 'no_conformes', 'hallazgos', 'fotos', 'firma_hash'],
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

    /** Evento sobre una operación (alta, modificación, cambio de responsable o de estado). */
    public function registrarOperacion(string $accion, Operacion $operacion, ?User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'operacion', $operacion->id, null, $actor?->id, $campos, $valores);
    }

    /** Evento sobre una actividad o sus tareas, notas y evidencias. */
    public function registrarActividad(string $accion, Actividad $actividad, ?User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'actividad', $actividad->id, null, $actor?->id, $campos, $valores);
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

    /** Equipos de campo, etapa 2: cuadrilla (alta, cambios, integrantes) o ausencia. */
    public function registrarCampo(string $accion, Cuadrilla|Ausencia $registro, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, $registro instanceof Cuadrilla ? 'cuadrilla' : 'ausencia', $registro->id, null, $actor->id, $campos, $valores);
    }

    /** Encuesta de satisfacción de un ticket. */
    public function registrarEncuesta(EncuestaTicket $encuesta, User $actor, array $campos, array $valores): void
    {
        $this->insertar('ticket.encuesta_respondida', 'encuesta_ticket', $encuesta->id, null, $actor->id, $campos, $valores);
    }

    /** Especialidades técnicas: alta o cambio de estado del catálogo. */
    public function registrarEspecialidad(string $accion, Especialidad $especialidad, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'especialidad', $especialidad->id, null, $actor->id, $campos, $valores);
    }

    /** Documentos del activo: alta o retiro. */
    public function registrarDocumentoActivo(string $accion, DocumentoActivo $documento, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'documento_activo', $documento->id, null, $actor->id, $campos, $valores);
    }

    /** Plazos de atención (SLA): versión registrada de la política de una prioridad. */
    public function registrarSla(string $accion, PoliticaSla $politica, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'politica_sla', $politica->id, null, $actor->id, $campos, $valores);
    }

    /** Evento sobre un recurso o una de sus reservas (alta, cambio, reserva, entrega, liberación, cancelación). */
    public function registrarRecurso(string $accion, Recurso $recurso, ?User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'recurso', $recurso->id, null, $actor?->id, $campos, $valores);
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

    /** Evento sobre una plantilla del catálogo M4: alta, nueva versión, estado o aplicabilidad. */
    public function registrarCatalogo(string $accion, CatalogoActividad $plantilla, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'catalogo_actividad', $plantilla->id, null, $actor->id, $campos, $valores);
    }

    /**
     * M6.1: evento sobre un plan preventivo (alta, edición, activación o desactivación). M6.2: también sus
     * ocurrencias; sin actor cuando las procesa el programador (sistema).
     */
    public function registrarPlan(string $accion, PlanMantenimiento $plan, ?User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'plan_mantenimiento', $plan->id, null, $actor?->id, $campos, $valores);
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

    /** M8.1: alta o edición de la ficha de un proyecto (la orden central se audita aparte, como operación). */
    public function registrarProyecto(string $accion, Proyecto $proyecto, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'proyecto', $proyecto->id, null, $actor->id, $campos, $valores);
    }

    public function registrarProveedor(string $accion, Proveedor $proveedor, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'proveedor', $proveedor->id, null, $actor->id, $campos, $valores);
    }

    /** M10.1: evento sobre el presupuesto de una orden, sus versiones y partidas. */
    public function registrarPresupuesto(string $accion, Presupuesto $presupuesto, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'presupuesto', $presupuesto->id, null, $actor->id, $campos, $valores);
    }

    /** M10.1: alta o cambio de estado de una moneda o categoría presupuestaria. */
    public function registrarCatalogoPresupuestario(string $accion, Moneda|CategoriaPresupuestaria $ficha, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'catalogo_presupuestario', $ficha->id, null, $actor->id, $campos, $valores + ['tipo' => $ficha instanceof Moneda ? 'moneda' : 'categoria']);
    }

    /** M10.2: evento sobre un compromiso económico (un evento distinto por tipo de movimiento). */
    public function registrarCompromiso(string $accion, CompromisoPresupuestario $compromiso, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'compromiso', $compromiso->id, null, $actor->id, $campos, $valores);
    }

    public function registrarGasto(string $accion, Gasto $gasto, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'gasto', $gasto->id, null, $actor->id, $campos, $valores);
    }

    public function registrarPago(string $accion, Pago $pago, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'pago', $pago->id, null, $actor->id, $campos, $valores);
    }

    /** M10.5: evaluación de conciliación económica (fotografía inmutable). */
    public function registrarConciliacion(string $accion, int $conciliacionId, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'conciliacion', $conciliacionId, null, $actor->id, $campos, $valores);
    }

    /** M10.5: solicitud de cierre financiero (solicitada, desactualizada o retirada). */
    public function registrarCierreFinanciero(string $accion, CierreFinanciero $cierre, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'cierre_financiero', $cierre->id, null, $actor->id, $campos, $valores);
    }

    public function registrarContrato(string $accion, Contrato $contrato, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'contrato', $contrato->id, null, $actor->id, $campos, $valores);
    }

    public function registrarGarantia(string $accion, GarantiaContrato $garantia, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, 'garantia', $garantia->id, null, $actor->id, $campos, $valores);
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

    /** M8.3: alta, edición o retiro de un hito, un entregable o una asignación de ejecutor. */
    public function registrarCronograma(string $accion, string $tipo, int $entidadId, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, $tipo, $entidadId, null, $actor->id, $campos, $valores);
    }

    /** Fase 5 (mejora 2): plantilla de inspección (alta, versión, estado) o inspección registrada. */
    public function registrarInspeccion(string $accion, string $tipo, int $entidadId, User $actor, array $campos = [], array $valores = []): void
    {
        $this->insertar($accion, $tipo, $entidadId, null, $actor->id, $campos, $valores);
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

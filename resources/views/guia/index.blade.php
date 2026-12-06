<x-layouts.cuenta title="Guía de uso" seccion="Guía de uso">
    <h1 class="titulo-pagina">Guía de uso</h1>
    <p class="mb-6 mt-1 text-sm text-slate-600">SIGO organiza el trabajo alrededor de cada infraestructura crítica: su Supervisor, sus operadores, sus activos, su presupuesto, su inventario y su historial de mantenimiento.</p>

    <section class="panel" aria-labelledby="guia-roles">
        <h2 id="guia-roles" class="text-lg font-semibold">Quién hace qué</h2>
        <ul class="mt-3 list-disc space-y-2 pl-5 text-sm text-slate-700">
            <li><strong>Administrador:</strong> usuarios, infraestructuras y su Supervisor, sustituciones temporales y proyectos de infraestructura nueva. No ve importes.</li>
            <li><strong>Supervisor de infraestructura:</strong> planifica y aprueba los mantenimientos, evalúa los tickets, autoriza materiales y compras, revisa la calidad y cierra. Crea y recibe proyectos dentro de su infraestructura.</li>
            <li><strong>Supervisor financiero:</strong> distribuye el presupuesto institucional, propone y ejecuta reasignaciones, confirma pagos y reembolsos y cierra el ejercicio.</li>
            <li><strong>Operador:</strong> ejecuta sus tareas y registra avance, evidencias y tiempos; pide materiales y compras desde su tarea y reporta fallas y material defectuoso.</li>
            <li><strong>Auditor:</strong> consulta todas las infraestructuras, sin modificar nada.</li>
        </ul>
    </section>

    <section class="panel mt-6" aria-labelledby="guia-mantenimiento">
        <h2 id="guia-mantenimiento" class="text-lg font-semibold">Mantenimiento</h2>
        <ol class="mt-3 list-decimal space-y-2 pl-5 text-sm text-slate-700">
            <li><strong>Preventivo:</strong> el Supervisor elige el activo, define la periodicidad, la fecha y las tareas, y lo aprueba. Los operadores ejecutan y envían a revisión. El Supervisor revisa la calidad con la lista de verificación: si no es conforme, reabre las tareas; si es conforme, lo cierra y se programa la siguiente ocurrencia.</li>
            <li><strong>Correctivo:</strong> cualquiera registra un ticket, también desde el QR del activo («Reportar falla»). El Supervisor lo evalúa y genera el correctivo, o lo descarta con motivo. Al cerrar el correctivo, el ticket queda resuelto.</li>
            <li><strong>Predictivo:</strong> las lecturas de los medidores se analizan con regresión lineal. Si la tendencia alcanzará el umbral, aparece un aviso en «Riesgo predictivo» con la fecha estimada y la confianza; el Supervisor decide si programa el mantenimiento.</li>
        </ol>
    </section>

    <section class="panel mt-6" aria-labelledby="guia-materiales">
        <h2 id="guia-materiales" class="text-lg font-semibold">Materiales y compras</h2>
        <ul class="mt-3 list-disc space-y-2 pl-5 text-sm text-slate-700">
            <li>Desde su tarea, el operador pide materiales; el Supervisor autoriza total o parcialmente y entrega; el operador registra lo consumido y devuelve el sobrante.</li>
            <li>Si falta existencia, el Supervisor pide una transferencia a otra infraestructura (puede autorizarse parcialmente) o se solicita una compra.</li>
            <li>Un material defectuoso bloquea todo su lote hasta que el Supervisor lo libere o confirme el defecto, que puede reclamarse al proveedor.</li>
            <li>La recepción de una compra separa lo defectuoso: abre un reclamo (sustitución, reembolso o rechazo). El pago lo confirma el Supervisor financiero.</li>
        </ul>
    </section>

    <section class="panel mt-6" aria-labelledby="guia-proyectos">
        <h2 id="guia-proyectos" class="text-lg font-semibold">Proyectos, presupuesto y plan</h2>
        <ul class="mt-3 list-disc space-y-2 pl-5 text-sm text-slate-700">
            <li>Un proyecto crea una infraestructura nueva (lo crea y recibe el Administrador) o se hace dentro de una existente (lo crea y recibe su Supervisor). Puede ser interno, externo o híbrido; cada tarea indica si la hace personal propio o un contratista.</li>
            <li>«Presupuesto» muestra la distribución y el estado de cuenta de cada infraestructura; las reasignaciones las decide el Supervisor de origen.</li>
            <li>«Plan de ejecución» muestra en el tiempo los mantenimientos, proyectos y tareas, con sus atrasos.</li>
        </ul>
    </section>
</x-layouts.cuenta>

{{-- Fase 2: costos registrados del proyecto por parte ejecutora (CostosProyecto, datos de M10). Solo se calcula para quien
     puede ver el detalle económico de la orden central; los demás ven la explicación sin importes. --}}
@php
    $formato = fn (?array $importes) => $importes === null ? null
        : collect($importes)->map(fn ($monto, $moneda) => $moneda.' '.\App\Support\Presupuestos\Dinero::formatear($monto))->join(' · ');
    $sinDatos = 'No hay costos registrados para este concepto';
@endphp
<section class="panel mt-6" aria-labelledby="costos-titulo" data-costos-proyecto>
    <h2 id="costos-titulo" class="flex items-center gap-2 text-lg font-semibold"><x-icono nombre="moneda" class="text-marca-700" />Costos del proyecto</h2>
    @if($costos === null)
        <p class="mt-2 text-sm text-slate-600" data-costos-sin-permiso>Los importes del proyecto solo los consultan las personas con acceso al detalle económico de su orden central.</p>
    @else
        <p class="mt-1 text-sm text-slate-600">Gastos confirmados y compromisos aún no gastados registrados en la orden central. El compromiso pendiente excluye lo ya gastado, así nada se cuenta dos veces. No incluye salarios del personal interno (SIGO no los registra) ni estimaciones.</p>
        <div class="tabla-contenedor mt-4">
            <table class="tabla tabla-apilable">
                <thead><tr><th scope="col">Concepto</th><th scope="col">Gasto efectivo</th><th scope="col">Compromiso pendiente</th></tr></thead>
                <tbody>
                    @foreach(['externo' => 'Contratación externa (con contrato)', 'sin_contrato' => 'Trabajo sin contrato (materiales, servicios y otros gastos de la organización)'] as $clave => $concepto)
                        <tr data-costo="{{ $clave }}">
                            <th scope="row" class="text-left font-medium" data-etiqueta="Concepto">{{ $concepto }}</th>
                            <td data-etiqueta="Gasto efectivo">{{ $formato($costos[$clave]['gasto']) ?? $sinDatos }}</td>
                            <td data-etiqueta="Compromiso pendiente">{{ $formato($costos[$clave]['pendiente']) ?? $sinDatos }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr data-costo="total"><th scope="row" class="text-left">Total atribuible al proyecto</th><td colspan="2" class="font-semibold">{{ $formato($costos['total']) ?? $sinDatos }}</td></tr></tfoot>
            </table>
        </div>
        <p class="ayuda mt-2">Montos por moneda, sin convertir. El valor de un contrato no es gasto ni pago. Este resumen no reemplaza la conciliación económica de la orden.</p>
    @endif
</section>

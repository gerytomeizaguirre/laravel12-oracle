<x-layouts.cuenta :title="'Obligaciones · '.$contrato->codigo" seccion="Contratación">
    <a class="enlace text-sm" href="{{ route('contratos.show', $contrato) }}">Volver al contrato</a>
    <x-avisos />
    <section class="panel mt-4">
        <h1 class="text-2xl font-bold">Obligaciones de {{ $contrato->codigo }}</h1>
        <p class="mt-2 text-sm text-slate-700">Consulta documental D-17/D-18/D-26/D-27. Una actuación preparada no acredita conformidad, no libera compromisos y no habilita el cierre financiero.</p>
        <p class="mt-3 font-semibold">Resultado: {{ $resultado['estado'] ?? 'no verificable' }}</p>
        <ul class="mt-2 list-disc space-y-1 pl-5 text-sm">
            @foreach($resultado['motivos'] ?? ['No se pudo atribuir este contrato a la orden.'] as $motivo)
                <li>{{ $motivo }}</li>
            @endforeach
        </ul>
        <p class="mt-3 text-sm">Decisiones conformes de entregables M8 relacionadas: {{ count($resultado['decisiones_m8'] ?? []) }}. Cada una conserva su expediente original; esta cifra no certifica el cumplimiento completo del contrato.</p>
    </section>
    <section class="panel mt-6">
        <h2 class="text-xl font-semibold">Evidencia preparatoria</h2>
        @if($actuaciones->isEmpty())
            <p class="mt-2 text-sm">No hay actuaciones preparadas.</p>
        @else
            <ul class="mt-3 space-y-2 text-sm">
                @foreach($actuaciones as $actuacion)
                    <li>#{{ $actuacion->id }} · {{ str_replace('_', ' ', $actuacion->tipo) }} · versión {{ $actuacion->version_contrato }} · {{ $actuacion->created_at?->format('d/m/Y H:i') }} · preparada por usuario #{{ $actuacion->preparada_por_id }} ·
                        <a class="enlace" href="{{ route('contratos.documentos.descargar', [$contrato, $actuacion->documento_contrato_id]) }}">Documento privado</a>
                    </li>
                @endforeach
            </ul>
            {{ $actuaciones->links() }}
        @endif
    </section>
    @can('documentar', $contrato)
        <section class="panel mt-6">
            <h2 class="text-xl font-semibold">Preparar actuación sin efecto decisorio</h2>
            @if($documentos->isEmpty())
                <p class="mt-2 text-sm">Adjunta primero un acta, anexo o modificación a la versión actual del contrato.</p>
            @else
                <form class="mt-3 grid gap-3" action="{{ route('contratos.obligaciones.store', $contrato) }}" method="post">
                    @csrf
                    <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="version_contrato" value="{{ $contrato->version }}">
                    <label>Tipo de expediente
                        <select name="tipo" required><option value="conformidad">Evidencia de conformidad</option><option value="fundamento_liberacion">Fundamento propuesto de liberación</option><option value="sin_obligaciones">Ausencia propuesta de obligaciones imputables</option></select>
                    </label>
                    <label>Documento privado de esta versión
                        <select name="documento_contrato_id" required>@foreach($documentos as $documento)<option value="{{ $documento->id }}">#{{ $documento->id }} · {{ $documento->tipo }}</option>@endforeach</select>
                    </label>
                    <label>Compromiso asociado (solo para fundamento de liberación)<input type="number" min="1" name="compromiso_presupuestario_id"></label>
                    <label>Importe declarado, sin efecto sobre saldos (solo para fundamento de liberación)<input type="text" inputmode="decimal" name="importe_declarado"></label>
                    <label>Naturaleza documentada del acto (solo para fundamento de liberación)<input type="text" maxlength="120" name="naturaleza_acto"></label>
                    <label>Motivo y alcance de la evidencia<textarea name="motivo" minlength="10" maxlength="2000" required>{{ old('motivo') }}</textarea></label>
                    @foreach(['tipo', 'documento_contrato_id', 'compromiso_presupuestario_id', 'motivo', 'version_contrato'] as $campo)
                        @error($campo)<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    @endforeach
                    <button class="boton" type="submit">Guardar evidencia preparatoria</button>
                </form>
            @endif
        </section>
    @endcan
</x-layouts.cuenta>

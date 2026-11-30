@can('decidir', $contrato)
    <section class="panel mt-6"><h2 class="text-xl font-semibold">Decisión contractual independiente</h2>
        <form class="mt-4 space-y-3" method="POST" action="{{ route('contratos.estado', $contrato) }}">@csrf @method('PATCH')
            <input type="hidden" name="version" value="{{ $contrato->version }}">
            <label class="block text-sm">Decisión<select class="campo mt-1 block" name="estado">@if($contrato->estado === App\Enums\EstadoContrato::Borrador)<option value="formalizado">Registrar formalización</option>@else<option value="terminado">Terminado</option><option value="cancelado">Cancelado</option>@endif</select></label>
            @if($contrato->estado === App\Enums\EstadoContrato::Borrador)
                <label class="block text-sm">Fecha de formalización<input class="campo mt-1 block" type="date" name="fecha_formalizacion" required></label>
                <label class="block text-sm">Documento firmado de la versión {{ $contrato->version }}<select class="campo mt-1 block w-full" name="documento_id" required><option value="">Selecciona</option>@foreach($contrato->documentos->where('version_contrato', $contrato->version)->where('tipo', 'contrato') as $documento)<option value="{{ $documento->id }}">Documento #{{ $documento->id }}</option>@endforeach</select></label>
                <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="firmas_verificadas" value="1" required> Verifiqué que las partes firmaron el documento. Esta revisión no certifica una firma electrónica avanzada.</label>
                <label class="block text-sm">Observaciones de verificación<textarea class="campo mt-1 block w-full" name="observaciones_firma" required>{{ old('observaciones_firma') }}</textarea></label>
            @endif
            <label class="block text-sm">Motivo<textarea class="campo mt-1 block w-full" name="motivo" required>{{ old('motivo') }}</textarea></label>
            @foreach(['estado', 'documento_id', 'firmas_verificadas', 'observaciones_firma'] as $campo)@error($campo)<p role="alert" class="text-red-700">{{ $message }}</p>@enderror @endforeach
            <button class="boton" type="submit">Registrar decisión</button>
        </form>
    </section>
@endcan

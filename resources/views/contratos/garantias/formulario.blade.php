{{-- M8.4 (RF-070): alta o edición versionada de una garantía contractual documental. --}}
@php
    $valor = fn (string $campo, $actual = null) => (string) old($campo, $actual ?? '');
    $error = fn (string $campo) => $errors->has($campo) ? 'aria-invalid=true aria-describedby='.$campo.'-error' : '';
    $titulo = $garantia ? "Editar garantía {$garantia->codigo}" : 'Registrar garantía contractual';
@endphp
<x-layouts.cuenta :title="$titulo.' · '.$contrato->codigo" seccion="Contratación">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('contratos.show', $contrato) }}" class="hover:underline">{{ $contrato->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span>
            <span class="text-blue-700">{{ $titulo }}</span>
        </p>
        <h1 class="text-3xl font-bold tracking-tight">{{ $titulo }}</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">
            Contrato {{ $contrato->codigo }} del proyecto {{ $contrato->proyecto->codigo }}. Registra los datos tal como figuran en el documento de la garantía:
            no se deducen del contrato ni de un entregable, y el registro no implica pago, retención, gasto ni cumplimiento legal o económico.
        </p>
    </div>
    <x-avisos />
    @foreach(['version', 'token_envio'] as $general)
        @error($general)<p class="mb-5 rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror
    @endforeach

    <form method="POST" action="{{ $garantia ? route('contratos.garantias.update', [$contrato, $garantia]) : route('contratos.garantias.store', $contrato) }}" class="max-w-4xl space-y-6" data-envio-unico novalidate>
        @csrf
        @if($garantia)
            @method('PUT')
            <input type="hidden" name="version" value="{{ old('version', $garantia->version) }}">
        @else
            <input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenEnvio) }}">
        @endif
        <section class="panel space-y-5" aria-labelledby="seccion-garantia">
            <h2 id="seccion-garantia" class="text-lg font-semibold">Garantía y cobertura</h2>
            <div>
                <label for="tipo" class="mb-2 block text-sm font-medium">Tipo o descripción de la garantía</label>
                <input id="tipo" name="tipo" type="text" class="campo" required minlength="3" maxlength="150" autocomplete="off" value="{{ $valor('tipo', $garantia?->tipo) }}" {!! $error('tipo') !!}>
                @error('tipo')<p id="tipo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="cobertura" class="mb-2 block text-sm font-medium">Cobertura</label>
                <textarea id="cobertura" name="cobertura" rows="4" class="campo" required minlength="10" maxlength="10000" {!! $error('cobertura') !!}>{{ $valor('cobertura', $garantia?->cobertura) }}</textarea>
                @error('cobertura')<p id="cobertura-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="condiciones" class="mb-2 block text-sm font-medium">Condiciones (opcional)</label>
                <textarea id="condiciones" name="condiciones" rows="3" class="campo" maxlength="10000" {!! $error('condiciones') !!}>{{ $valor('condiciones', $garantia?->condiciones) }}</textarea>
                @error('condiciones')<p id="condiciones-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <label for="fecha_inicio" class="mb-2 block text-sm font-medium">Inicio documentado</label>
                    <input id="fecha_inicio" name="fecha_inicio" type="date" class="campo" required value="{{ $valor('fecha_inicio', $garantia?->fecha_inicio?->format('Y-m-d')) }}" {!! $error('fecha_inicio') !!}>
                    @error('fecha_inicio')<p id="fecha_inicio-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="fecha_vencimiento" class="mb-2 block text-sm font-medium">Vencimiento documentado</label>
                    <input id="fecha_vencimiento" name="fecha_vencimiento" type="date" class="campo" required value="{{ $valor('fecha_vencimiento', $garantia?->fecha_vencimiento?->format('Y-m-d')) }}" {!! $error('fecha_vencimiento') !!}>
                    @error('fecha_vencimiento')<p id="fecha_vencimiento-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
            @if($garantia)
                <div>
                    <label for="motivo" class="mb-2 block text-sm font-medium">Motivo del cambio</label>
                    <textarea id="motivo" name="motivo" rows="2" class="campo" required minlength="5" maxlength="1000" {!! $error('motivo') !!}>{{ old('motivo') }}</textarea>
                    @error('motivo')<p id="motivo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            @endif
        </section>
        <div class="flex flex-wrap items-center justify-end gap-4">
            <a href="{{ $garantia ? route('contratos.garantias.show', [$contrato, $garantia]) : route('contratos.show', $contrato) }}" class="enlace text-sm">Cancelar</a>
            <button type="submit" class="boton">{{ $garantia ? 'Guardar versión '.($garantia->version + 1) : 'Registrar garantía' }}</button>
        </div>
    </form>
</x-layouts.cuenta>

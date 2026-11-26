@php
    $orden = $proyecto->operacion;
    $actual = $hito ? ['nombre' => $hito->nombre, 'descripcion' => $hito->descripcion, 'resultado_esperado' => $hito->resultado_esperado,
        'fecha_inicio' => $hito->fecha_inicio->format('Y-m-d'), 'fecha_fin' => $hito->fecha_fin->format('Y-m-d'), 'orden' => $hito->orden]
        : ['fecha_inicio' => $orden->getRawOriginal('fecha_inicio'), 'fecha_fin' => $orden->getRawOriginal('fecha_limite')];
    $valor = fn (string $campo) => (string) old($campo, $actual[$campo] ?? '');
    $error = fn (string $campo) => $errors->has($campo) ? 'aria-invalid=true aria-describedby='.$campo.'-error' : '';
    $titulo = $hito ? "Editar hito {$hito->codigo}" : 'Registrar hito';
@endphp
<x-layouts.cuenta :title="$titulo.' · '.$proyecto->codigo" seccion="Proyectos">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('proyectos.index') }}" class="hover:underline">Proyectos</a> <span class="mx-1" aria-hidden="true">/</span>
            <a href="{{ route('proyectos.show', $proyecto) }}" class="hover:underline">{{ $proyecto->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span>
            <span class="text-blue-700">{{ $titulo }}</span>
        </p>
        <h1 class="text-3xl font-bold tracking-tight">{{ $titulo }}</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">
            Las fechas deben estar dentro del período de la orden central ({{ $orden->fecha_inicio->format('d/m/Y') }} – {{ $orden->fecha_limite->format('d/m/Y') }}).
            Un hito no se da por cumplido al vencer su fecha: la recepción y conformidad de entregables se registrarán en M8.4.
        </p>
    </div>
    <x-avisos />
    @foreach(['version', 'token_envio', 'hito'] as $general)
        @error($general)<p class="mb-5 rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror
    @endforeach

    <form method="POST" action="{{ $hito ? route('proyectos.hitos.update', [$proyecto, $hito]) : route('proyectos.hitos.store', $proyecto) }}" class="max-w-4xl space-y-6" data-envio-unico novalidate>
        @csrf
        @if($hito)
            @method('PUT')
            <input type="hidden" name="version" value="{{ old('version', $hito->version) }}">
        @else
            <input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenEnvio) }}">
        @endif

        <section class="panel space-y-5" aria-labelledby="seccion-hito">
            <h2 id="seccion-hito" class="text-lg font-semibold">Hito y resultado esperado</h2>
            <div>
                <label for="nombre" class="mb-2 block text-sm font-medium">Nombre del hito</label>
                <input id="nombre" name="nombre" type="text" class="campo" required minlength="3" maxlength="150" autocomplete="off" value="{{ $valor('nombre') }}" {!! $error('nombre') !!}>
                @error('nombre')<p id="nombre-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="resultado_esperado" class="mb-2 block text-sm font-medium">Resultado esperado</label>
                <textarea id="resultado_esperado" name="resultado_esperado" rows="3" minlength="10" maxlength="5000" class="campo" required {!! $error('resultado_esperado') !!}>{{ $valor('resultado_esperado') }}</textarea>
                @error('resultado_esperado')<p id="resultado_esperado-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción (opcional)</label>
                <textarea id="descripcion" name="descripcion" rows="3" maxlength="5000" class="campo" {!! $error('descripcion') !!}>{{ $valor('descripcion') }}</textarea>
                @error('descripcion')<p id="descripcion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
        </section>

        <section class="panel" aria-labelledby="seccion-fechas">
            <h2 id="seccion-fechas" class="mb-5 text-lg font-semibold">Fechas previstas y orden</h2>
            <div class="grid gap-5 sm:grid-cols-3">
                <div>
                    <label for="fecha_inicio" class="mb-2 block text-sm font-medium">Inicio previsto</label>
                    <input id="fecha_inicio" name="fecha_inicio" type="date" class="campo" required value="{{ $valor('fecha_inicio') }}" {!! $error('fecha_inicio') !!}>
                    @error('fecha_inicio')<p id="fecha_inicio-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="fecha_fin" class="mb-2 block text-sm font-medium">Finalización prevista</label>
                    <input id="fecha_fin" name="fecha_fin" type="date" class="campo" required value="{{ $valor('fecha_fin') }}" {!! $error('fecha_fin') !!}>
                    @error('fecha_fin')<p id="fecha_fin-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="orden" class="mb-2 block text-sm font-medium">Orden de presentación (opcional)</label>
                    <input id="orden" name="orden" type="number" min="1" max="999" class="campo" value="{{ $valor('orden') }}" aria-describedby="orden-ayuda" {!! $errors->has('orden') ? 'aria-invalid=true' : '' !!}>
                    <p id="orden-ayuda" class="mt-2 text-xs text-slate-500">Si lo dejas vacío, se usa el número de secuencia del hito.</p>
                    @error('orden')<p id="orden-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
            @if($hito)
                <div class="mt-5">
                    <label for="motivo" class="mb-2 block text-sm font-medium">Motivo del cambio (opcional)</label>
                    <textarea id="motivo" name="motivo" rows="2" maxlength="1000" class="campo">{{ old('motivo') }}</textarea>
                </div>
            @endif
        </section>

        <div class="flex flex-wrap items-center justify-end gap-4">
            <a href="{{ $hito ? route('proyectos.hitos.show', [$proyecto, $hito]) : route('proyectos.show', $proyecto) }}" class="enlace text-sm">Cancelar</a>
            <button type="submit" class="boton">{{ $hito ? 'Guardar versión '.($hito->version + 1) : 'Registrar hito' }}</button>
        </div>
    </form>
</x-layouts.cuenta>

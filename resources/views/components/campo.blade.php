@props(['name', 'label', 'type' => 'text', 'value' => null, 'bag' => 'default', 'id' => null, 'ayuda' => null])
@php($fieldId = $id ?? $name)
@php($error = $errors->getBag($bag)->first($name))
@php($describe = trim(($ayuda ? $fieldId.'-ayuda ' : '').($error ? $fieldId.'-error' : '')))
<div {{ $attributes->only('class') }}>
    <label for="{{ $fieldId }}" class="mb-2 block text-sm font-medium">{{ $label }}</label>
    <div class="relative">
        <input id="{{ $fieldId }}" name="{{ $name }}" type="{{ $type }}"
            @if($type !== 'password') value="{{ old($name, $value) }}" @endif
            {{ $attributes->except('class')->class(['campo', 'pr-20' => $type === 'password']) }}
            @if($error) aria-invalid="true" @endif @if($describe !== '') aria-describedby="{{ $describe }}" @endif>
        @if($type === 'password')
            <button type="button" data-password-toggle="{{ $fieldId }}" aria-controls="{{ $fieldId }}" aria-label="Mostrar {{ mb_strtolower($label) }}" aria-pressed="false" class="absolute inset-y-0 right-0 rounded-r-lg px-3 text-xs font-semibold text-marca-700 hover:bg-marca-50 focus-visible:outline-2 focus-visible:outline-marca-600">Mostrar</button>
        @endif
    </div>
    @if($ayuda)<p id="{{ $fieldId }}-ayuda" class="ayuda">{{ $ayuda }}</p>@endif
    @if($error)<p id="{{ $fieldId }}-error" class="error-campo">{{ $error }}</p>@endif
</div>

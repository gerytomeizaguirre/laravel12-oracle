@props(['name', 'label', 'type' => 'text', 'value' => null, 'bag' => 'default', 'id' => null])
@php($fieldId = $id ?? $name)
@php($error = $errors->getBag($bag)->first($name))
<div {{ $attributes->only('class') }}>
    <label for="{{ $fieldId }}" class="mb-2 block text-sm font-medium">{{ $label }}</label>
    <div class="relative">
        <input id="{{ $fieldId }}" name="{{ $name }}" type="{{ $type }}"
            @if($type !== 'password') value="{{ old($name, $value) }}" @endif
            {{ $attributes->except('class')->class(['campo', 'pr-20' => $type === 'password']) }}
            @if($error) aria-invalid="true" aria-describedby="{{ $fieldId }}-error" @endif>
        @if($type === 'password')
            <button type="button" data-password-toggle="{{ $fieldId }}" aria-controls="{{ $fieldId }}" aria-label="Mostrar {{ mb_strtolower($label) }}" aria-pressed="false" class="absolute inset-y-0 right-0 rounded-r-lg px-3 text-xs font-semibold text-blue-700 hover:bg-blue-100 focus-visible:outline-2 focus-visible:outline-blue-600">Mostrar</button>
        @endif
    </div>
    @if($error)<p id="{{ $fieldId }}-error" class="mt-2 text-sm text-red-700">{{ $error }}</p>@endif
</div>

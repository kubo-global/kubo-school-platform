@props(['value'])

<label {{ $attributes->merge(['class' => 'block mb-1.5 text-base font-semibold text-ink']) }}>
    {{ $value ?? $slot }}
</label>

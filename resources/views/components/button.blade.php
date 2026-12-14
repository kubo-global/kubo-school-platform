@props(['type' => 'submit', 'variant' => 'primary'])
{{-- The one button, after the KUBO brand guide. primary: the one main action of
     a screen, brand yellow with ink text. secondary: an alternative, white with a
     blue edge. danger: removes something. 48px tall, 16px bold, sentence case.
     See docs/design-system.md. --}}
@php
    $look = [
        'primary' => 'bg-brand-yellow text-ink border-brand-yellow hover:brightness-105',
        'secondary' => 'bg-white text-brand-blue-dark border-brand-blue hover:bg-canvas',
        'danger' => 'bg-red-700 text-white border-red-700 hover:bg-red-800 hover:border-red-800',
    ][$variant] ?? '';
@endphp
<button type="{{ $type }}" {{ $attributes->merge(['class' => "inline-flex items-center justify-center gap-2 min-h-12 px-5 text-base font-bold border-2 rounded-[10px] transition disabled:opacity-50 $look"]) }}>
    {{ $slot }}
</button>

@props(['disabled' => false, 'invalid' => false])
{{-- A text field: white, a 4.8:1 edge, 48px tall, 16px text (also keeps phones
     from zooming in). An invalid field gets a thick red edge, not colour alone:
     pair it with a message that says what to do. --}}
<input {{ $disabled ? 'disabled' : '' }} @if ($invalid) aria-invalid="true" @endif {!! $attributes->merge(['class' => 'block w-full min-h-12 px-3 text-base text-ink bg-white rounded-lg placeholder:text-ink-muted disabled:bg-gray-100 '.($invalid ? 'border-2 border-red-700' : 'border border-control')]) !!}>

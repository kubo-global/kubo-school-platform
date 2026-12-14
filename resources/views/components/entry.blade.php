@props([
    'heading',
    'subheading' => null,
    // A door to the other way in (teacher login, student login): [href, label].
    'switchTo' => null,
    // A handwritten note pointing at that door, on larger screens.
    'nudge' => null,
    'width' => 'max-w-md',
    // The work sits on a white card; a page of tiles (the student login) sets
    // this off, because each tile is a card already.
    'card' => true,
])
{{-- The pages before you are in (log in, student login, set a password, install),
     after the KUBO brand guide: a brand-blue band with the logo and the heading,
     the work on the neutral canvas below it, on a square white card. No glows, no blur,
     nothing see-through: it has to read on a cheap phone in a sunny classroom.
     See docs/design-system.md. --}}
<div class="min-h-screen bg-canvas">
    <header class="relative text-white bg-brand-blue">
        <div class="flex justify-end px-6 pt-5 mx-auto max-w-6xl min-h-12">
            @if ($switchTo)
                <a href="{{ $switchTo[0] }}"
                   class="inline-flex items-center gap-2 px-4 text-base font-bold text-white border-2 border-white rounded-[10px] min-h-12 hover:bg-brand-blue-dark focus-visible:outline-white">
                    {{ $switchTo[1] }}
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5-5 5M6 12h12"/></svg>
                </a>
            @endif
        </div>
        @if ($switchTo && $nudge)
            <div class="absolute items-end hidden gap-1 pointer-events-none select-none sm:flex top-[4.75rem] right-[max(3rem,calc((100%-72rem)/2+3rem))]" aria-hidden="true">
                <span class="mb-3 text-2xl -rotate-3 font-hand">{{ $nudge }}</span>
                <svg class="w-12 h-16" viewBox="0 0 50 64" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M2 44 C 20 54, 40 48, 41 13"/>
                    <path d="M34 20 L 41 13 L 48 20"/>
                </svg>
            </div>
        @endif
        <div class="{{ $width }} mx-auto px-6 pb-10">
            <div class="mt-4 text-center">
                <svg class="w-auto h-16 mx-auto fill-current" viewBox="0 0 240 240" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                    <path d="M228.39 76.13l11.24-6.48L125.94 4 1 76.13 38.9 98v87.53l87 50.24 87-50.24V85l-87 50.26-75.77-43.73 64.57-37.28-11.24-6.48L38.9 85l-15.43-8.87L125.94 17l102.45 59.13zM50.14 104.49l75.8 43.84 75.79-43.84V179l-75.79 43.83L50.14 179v-74.51z"/>
                </svg>
                <h1 class="mt-4 text-3xl font-extrabold">{{ $heading }}</h1>
                @if ($subheading)<p class="mt-2 text-lg">{{ $subheading }}</p>@endif
            </div>
        </div>
    </header>
    <div class="{{ $width }} mx-auto px-4 py-8 sm:px-6">
        @if ($card)
            <div class="px-6 py-8 bg-white border border-gray-200 shadow-[0_1px_2px_rgba(12,8,34,.05),0_14px_36px_rgba(12,8,34,.08)]">
                {{ $slot }}
            </div>
        @else
            {{ $slot }}
        @endif
    </div>
</div>

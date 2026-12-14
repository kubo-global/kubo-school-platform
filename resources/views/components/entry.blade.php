@props([
    // The page's own heading. Left out on the login page, where the school's name is the heading.
    'heading' => null,
    'subheading' => null,
    // The other way in (teacher login, student login): [href, label, question].
    'switchTo' => null,
    // One step up, above the heading where people look for it: [href, label].
    'back' => null,
    'width' => 'max-w-md',
    // Kept for the pages that pass it; the work sits on the page itself now.
    'card' => true,
])
@php
    $school = \App\Models\School::first();
    $photo = \App\Operations\SchoolPhoto::url($school);
    $logo = $school?->logo_path && is_file(public_path($school->logo_path)) ? asset($school->logo_path) : null;
    $cube = 'M228.39 76.13l11.24-6.48L125.94 4 1 76.13 38.9 98v87.53l87 50.24 87-50.24V85l-87 50.26-75.77-43.73 64.57-37.28-11.24-6.48L38.9 85l-15.43-8.87L125.94 17l102.45 59.13zM50.14 104.49l75.8 43.84 75.79-43.84V179l-75.79 43.83L50.14 179v-74.51z';
@endphp
{{-- The school's front door: the pages before you are in (log in, student login, set a
     password, install). It belongs to the school, not to KUBO. On a laptop the school's
     photo fills the left half and the door is on the right; on a phone the photo is a
     picture at the top. The crest and the name sit side by side above the work, KUBO
     small at the foot. The photo carries no text; everything you read is on white.
     Works without internet: the photo and the crest are on the school server.
     See docs/design-system.md. --}}
<div class="min-h-screen bg-white lg:grid lg:grid-cols-2">
    <div class="lg:sticky lg:top-0 lg:h-screen" aria-hidden="true">
        @if ($photo)
            <img src="{{ $photo }}" alt="" class="object-cover w-full h-24 sm:h-64 lg:h-full object-[50%_20%]">
        @else
            <div class="items-center justify-center hidden h-full lg:flex bg-brand-blue">
                <svg class="w-40 h-40 text-white fill-current" viewBox="0 0 240 240"><path d="{{ $cube }}"/></svg>
            </div>
        @endif
    </div>

    <div class="flex flex-col min-h-screen lg:min-h-0">
        <div class="flex flex-col flex-1 w-full max-w-2xl px-4 pt-4 pb-8 sm:px-8 sm:pt-6 sm:pb-10 lg:px-12 lg:pt-12">
            <header class="flex items-center gap-3 sm:gap-4">
                <div class="flex items-center justify-center w-10 h-10 bg-white shrink-0 sm:w-16 sm:h-16 sm:p-1 sm:border sm:border-gray-200">
                    @if ($logo)
                        <img src="{{ $logo }}" alt="" class="object-contain w-full h-full">
                    @else
                        <svg class="w-8 h-8 fill-current sm:w-9 sm:h-9 text-brand-blue" viewBox="0 0 240 240" aria-hidden="true"><path d="{{ $cube }}"/></svg>
                    @endif
                </div>
                <div>
                    @if ($heading === null)
                        <h1 class="text-lg font-bold leading-snug sm:text-3xl sm:font-extrabold sm:leading-tight text-ink">{{ $school?->name ?? 'KUBO' }}</h1>
                    @else
                        <p class="text-base font-bold leading-snug sm:text-xl text-ink">{{ $school?->name ?? 'KUBO' }}</p>
                    @endif
                    @if ($school?->motto)<p class="mt-0.5 text-base italic text-ink-muted">{{ $school->motto }}</p>@endif
                </div>
            </header>

            <main class="flex-1 mt-4 sm:mt-8">
                @if ($back)
                    <a href="{{ $back[0] }}" class="inline-flex items-center gap-2 mb-2 -ml-1 text-base font-semibold underline min-h-12 text-brand-blue-dark underline-offset-4 hover:text-ink">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M11 17l-5-5 5-5M18 12H6"/></svg>
                        {{ $back[1] ?? 'Back' }}
                    </a>
                @endif
                @if ($heading !== null)
                    <div class="mb-6">
                        <h1 class="text-2xl font-extrabold sm:text-3xl text-ink">{{ $heading }}</h1>
                        @if ($subheading)<p class="mt-2 text-lg text-ink-muted">{{ $subheading }}</p>@endif
                    </div>
                @endif
                <div class="{{ $width }}">
                    {{ $slot }}
                </div>
                @if ($switchTo)
                    <p class="flex flex-wrap items-center mt-8 text-base gap-x-2 text-ink-muted">
                        @isset($switchTo[2])<span>{{ $switchTo[2] }}</span>@endisset
                        <a href="{{ $switchTo[0] }}"
                           class="inline-flex items-center gap-1 font-bold underline min-h-12 text-brand-blue-dark underline-offset-4 hover:text-ink">
                            {{ $switchTo[1] }}
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5-5 5M6 12h12"/></svg>
                        </a>
                    </p>
                @endif
            </main>

            <footer class="pt-6 mt-10 border-t border-gray-200">
                <p class="flex items-center gap-3 text-base text-ink-muted">
                    <svg class="w-6 h-6 fill-current shrink-0 text-brand-blue" viewBox="0 0 240 240" aria-hidden="true"><path d="{{ $cube }}"/></svg>
                    <span><span class="font-bold text-ink">KUBO</span> runs on your school's own server. No internet needed.</span>
                </p>
            </footer>
        </div>
    </div>
</div>

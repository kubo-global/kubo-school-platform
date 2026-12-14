@props(['heading', 'subheading' => null, 'back' => null, 'backLabel' => 'Back'])

{{-- Shared chrome for the student-login flow (grade → class → student): the same
     entry band as the staff login, with the door back to the teacher login. --}}
<x-page>
    <x-entry :heading="$heading" :subheading="$subheading"
        :switch-to="[route('login'), 'Teacher login']" nudge="Not a student? Click here" :card="false">
        {{ $slot }}
        @if ($back)
            <div class="mt-8">
                <a href="{{ $back }}" class="inline-flex items-center gap-2 text-base font-semibold text-brand-blue-dark underline min-h-12 underline-offset-4 hover:text-ink">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M11 17l-5-5 5-5M18 12H6"/></svg>
                    {{ $backLabel }}
                </a>
            </div>
        @endif
    </x-entry>
</x-page>

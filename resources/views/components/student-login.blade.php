@props(['heading', 'subheading' => null, 'back' => null, 'backLabel' => 'Back'])

{{-- Shared chrome for the pupil login (grade, class, name): the school's front door,
     with a Back link one step up; from the grades that is the start, where staff and
     pupils choose their way in. --}}
<x-page>
    <x-entry :heading="$heading" :subheading="$subheading" :back="$back ? [$back, $backLabel] : null">
        {{ $slot }}
    </x-entry>
</x-page>

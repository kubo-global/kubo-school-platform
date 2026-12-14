<x-student-login heading="What grade are you in?" :back="route('login')">
    <div class="border-gray-200 divide-y divide-gray-200 border-y sm:border-y-0 sm:divide-y-0 sm:space-y-3">
        @forelse ($grades as $grade)
            @php($short = collect(explode(' ', $grade->name))->map(fn ($w) => ctype_digit($w) ? $w : mb_substr($w, 0, 1))->implode(''))
            <a href="{{ route('student-login.select-class', $grade) }}"
               class="flex items-center w-full gap-4 px-1 py-3 sm:px-4 text-lg font-semibold text-left text-ink bg-white sm:border-2 sm:border-gray-200 sm:shadow-[0_1px_2px_rgba(12,8,34,.05),0_14px_36px_rgba(12,8,34,.08)] min-h-16 hover:border-brand-blue transition-colors">
                <x-kid-avatar :label="$short" :bg="$grade->colorTriplet()[2]" class="w-10 h-10 text-base" />
                {{ $grade->name }}
            </a>
        @empty
            <p class="text-lg text-center text-ink-muted">No classes are set up yet.</p>
        @endforelse
    </div>
</x-student-login>

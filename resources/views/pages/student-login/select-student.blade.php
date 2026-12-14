<x-student-login :heading="$offering->displayName()" subheading="Find your name and type it to log in"
    :back="$back" :back-label="$backLabel">
    <div class="border-gray-200 divide-y divide-gray-200 border-y sm:border-y-0 sm:divide-y-0 sm:space-y-3" x-data="{ selected: null, typed: '' }">
        @forelse ($students as $student)
            <div>
                <button type="button"
                    x-on:click="selected = selected === {{ $student->id }} ? null : {{ $student->id }}; typed = ''"
                    class="flex items-center w-full gap-4 px-1 py-3 sm:px-4 text-lg font-semibold text-left sm:border-2 text-ink min-h-16 sm:shadow-[0_1px_2px_rgba(12,8,34,.05),0_14px_36px_rgba(12,8,34,.08)] hover:border-brand-blue transition-colors"
                    :class="selected === {{ $student->id }} ? 'border-brand-blue bg-gray-50 sm:bg-white' : 'border-gray-200 bg-white'"
                    :aria-expanded="selected === {{ $student->id }} ? 'true' : 'false'">
                    <x-kid-avatar :seed="$student->id" :label="mb_strtoupper(mb_substr($student->first_name, 0, 1))" class="w-10 h-10 text-base" />
                    {{ $student->first_name }} {{ $student->last_name }}
                </button>
                <div x-show="selected === {{ $student->id }}" x-cloak
                     x-transition:enter="transition ease-out duration-200"
                     x-transition:enter-start="opacity-0 -translate-y-2"
                     x-transition:enter-end="opacity-100 translate-y-0"
                     class="mt-2">
                    <form action="{{ route('student-login.login', $student) }}" class="flex items-center gap-2">
                        <label for="typed-{{ $student->id }}" class="sr-only">Type your first name</label>
                        <x-input id="typed-{{ $student->id }}" type="text" x-model="typed" placeholder="Type your first name" autocomplete="off" />
                        <x-button x-bind:disabled="typed.trim().toLowerCase() !== '{{ strtolower($student->first_name) }}'">Go</x-button>
                    </form>
                </div>
            </div>
        @empty
            <p class="text-lg text-center text-ink-muted">No students in this class yet.</p>
        @endforelse
    </div>
</x-student-login>

<x-student-login heading="Which class?" :subheading="$grade->name"
    :back="route('student-login.select-grade')" back-label="Back to grades">
    <div class="border-gray-200 divide-y divide-gray-200 border-y sm:border-y-0 sm:divide-y-0 sm:space-y-3">
        @foreach ($offerings as $offering)
            <a href="{{ route('student-login.select-student', $offering) }}"
               class="flex items-center w-full gap-4 px-1 py-3 sm:px-4 text-lg font-semibold text-left text-ink bg-white sm:border-2 sm:border-gray-200 sm:shadow-[0_1px_2px_rgba(12,8,34,.05),0_14px_36px_rgba(12,8,34,.08)] min-h-16 hover:border-brand-blue transition-colors">
                <x-kid-avatar :label="$offering->name ?: '•'" :bg="$offering->grade->colorTriplet()[2]" class="w-10 h-10 text-base" />
                {{ $offering->displayName() }}
            </a>
        @endforeach
    </div>
</x-student-login>

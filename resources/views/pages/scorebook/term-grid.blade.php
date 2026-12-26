<x-page title="Term marks" :bg-color="request('edit') ? 'bg-white' : 'bg-canvas'">
  <div class="px-6 py-6 lg:px-8">

    {{-- The mark book brings its own top; without pupils or subjects there is no book. --}}
    @php $book = request('edit') && $period['term'] && $students->isNotEmpty() && $subjects->isNotEmpty(); @endphp
    @unless ($book)
    <nav class="text-sm text-gray-500">
      <a href="{{ route('reporting.grades') }}" class="text-indigo-600 hover:underline">Scorebook</a>
      <span class="mx-1 text-gray-500">&rsaquo;</span>
      <a href="{{ route('reporting.grades', ['year' => $offering->schoolyear_id]) }}" class="text-indigo-600 hover:underline">{{ $offering->schoolyear->name ?? '' }}</a>
      <span class="mx-1 text-gray-500">&rsaquo;</span>
      <span class="text-gray-700">{{ $offering->grade->name ?? 'Class' }}</span>
    </nav>

    @endunless

    @php $tests = ($period['mode'] ?? 'months') === 'tests'; $byLabel = $tests ? 'By test' : 'By month'; @endphp
    {{-- View switch: by subject / by test|month (this grid) / by term (combined).
         Hidden while entering marks: the what-to-enter choice was already made,
         and navigating away mid-entry would silently drop unsaved marks. --}}
    @unless (request('edit'))
    <div class="inline-flex p-0.5 mt-3 rounded-lg bg-gray-100">
      <a href="{{ route('scorebook.class', $offering) }}" class="px-3 py-1.5 text-sm rounded-md text-gray-600 hover:text-gray-900">By subject</a>
      <span class="px-3 py-1.5 text-sm font-semibold text-gray-900 bg-white rounded-md shadow-sm">{{ $byLabel }}</span>
      <a href="{{ route('term-grid.overview', ['offering' => $offering, 'term' => isset($period) ? $period['term']?->id : $term?->id]) }}" class="px-3 py-1.5 text-sm rounded-md text-gray-600 hover:text-gray-900">By term</a>
    </div>
    @endunless

    @unless ($book)
    <div class="flex flex-wrap items-end justify-between gap-3 mt-4 mb-5">
      <div>
        <h1 class="text-xl font-bold text-gray-900">{{ request('edit') ? 'Enter marks' : 'Marks' }}</h1>
        <p class="text-sm text-gray-500">
          {{ request('edit')
            ? 'Type each mark. Marks save by themselves.'
            : 'Test 1, Test 2 or the Exam. Edit to change the marks, or print the result sheet, analysis and histogram.' }}
        </p>
      </div>

      @if (request('edit'))
        {{-- The choice was made before entering; switching here would drop unsaved
             marks. A static badge + a way back to change it safely. --}}
        <div class="flex items-center gap-2 text-sm">
          <span class="px-3 py-1.5 font-semibold text-gray-900 bg-gray-100 rounded-lg">{{ $period['term']?->name }} · {{ $period['month']['label'] ?? '' }}</span>
          <a href="{{ route('term-grid.report', ['offering' => $offering, 'term' => $period['term']?->id, 'month' => $period['month']['value'] ?? null]) }}"
            class="text-indigo-600 hover:underline">Change</a>
        </div>
      @elseif ($period['terms']->isNotEmpty())
        <form method="GET" action="{{ route('term-grid.edit', $offering) }}" class="flex items-end gap-2">
          @if ($showGraded ?? false)<input type="hidden" name="graded" value="1">@endif
          <div>
            <label class="block text-xs font-medium text-gray-500">Term</label>
            <select name="term" onchange="this.form.submit()"
              class="block px-3 py-2 mt-1 text-sm bg-white border border-gray-300 rounded-lg shadow-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
              @foreach ($period['terms'] as $t)
                <option value="{{ $t->id }}" @selected($period['term'] && $t->id === $period['term']->id)>{{ $t->name }}</option>
              @endforeach
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-gray-500">{{ $tests ? 'Test' : 'Month' }}</label>
            <select name="month" onchange="this.form.submit()"
              class="block px-3 py-2 mt-1 text-sm bg-white border border-gray-300 rounded-lg shadow-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
              @foreach ($period['months'] as $mo)
                <option value="{{ $mo['value'] }}" @selected($period['month'] && $mo['value'] === $period['month']['value'])>{{ $mo['label'] }}</option>
              @endforeach
            </select>
          </div>
        </form>
      @endif
    </div>

    @endunless

    @php $pp = ['offering' => $offering, 'term' => $period['term']?->id, 'month' => $period['month']['value'] ?? null]; @endphp

    @if (! $period['term'])
      <p class="text-sm text-gray-500">This class has no terms set up yet.</p>
    @elseif ($students->isEmpty())
      <p class="text-sm text-gray-500">No pupils are enrolled in this class yet.</p>
    @elseif ($subjects->isEmpty())
      <p class="text-sm text-gray-500">No subjects are set up for this class this term. Add them in Settings.</p>
    @elseif ($book)
      @include('pages.scorebook._mark-book')
    @else
      {{-- View mode: read-only marks; editing is a deliberate step --}}
      @if ($period['existingType'])
        <p class="mb-3 text-sm text-gray-600">Showing the <span class="font-semibold">{{ $period['month']['label'] ?? '' }} {{ $period['typeName'] }}</span>.</p>
      @else
        <p class="mb-3 text-sm text-gray-500">No marks entered for {{ $period['month']['label'] ?? 'this month' }} yet &mdash; click <span class="font-medium">Edit marks</span> to add them, choosing test or exam.</p>
      @endif
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div class="text-xs text-gray-500">
          {{ $students->count() }} pupils · {{ $subjects->count() }} subjects
          <div class="mt-1">
            Or download a single sheet:
            <a href="{{ route('term-grid.result-sheet', $pp) }}" class="text-indigo-600 hover:underline">Result sheet</a> ·
            <a href="{{ route('term-grid.analysis', $pp) }}" class="text-indigo-600 hover:underline">Analysis</a> ·
            <a href="{{ route('term-grid.histogram', $pp) }}" class="text-indigo-600 hover:underline">Histogram</a>
          </div>
        </div>
        <div class="flex items-center gap-2">
          <a href="{{ route('term-grid.report', $pp) }}"
            class="px-4 py-2.5 text-sm font-semibold rounded-lg text-indigo-700 bg-white ring-1 ring-indigo-200 hover:bg-indigo-50">View results</a>
          <a href="{{ route('term-grid.edit', array_merge($pp, ['edit' => 1])) }}"
            class="px-5 py-2.5 text-sm font-semibold text-white rounded-lg bg-indigo-600 hover:bg-indigo-700">Edit marks</a>
        </div>
      </div>

      <div class="w-fit min-w-full bg-white border border-gray-200 rounded-lg shadow-sm">
        <table class="min-w-full text-sm border-collapse">
          <thead class="sticky top-0 z-20 bg-gray-50">
            <tr class="bg-gray-50">
              <th class="sticky left-0 z-30 px-3 py-2 text-xs font-semibold text-left text-gray-500 uppercase bg-gray-50 border-b border-gray-200">Pupil<span class="block mt-0.5 text-[10px] font-medium normal-case text-gray-400 whitespace-nowrap">{{ $offering->grade->name ?? '' }} &middot; {{ $period['term']?->name }} &middot; {{ $period['month']['label'] ?? '' }}</span></th>
              @foreach ($subjects as $s)
                <th class="px-3 py-2 text-xs font-semibold text-center text-gray-600 border-b border-l border-gray-200" style="min-width: 148px;">{{ $s->name }}</th>
              @endforeach
            </tr>
          </thead>
          <tbody>
            @foreach ($students as $i => $st)
              <tr class="{{ $i % 2 ? 'bg-indigo-50/60' : 'bg-white' }}">
                <td class="sticky left-0 z-10 px-3 py-2 font-medium text-gray-800 whitespace-nowrap {{ $i % 2 ? 'bg-indigo-50' : 'bg-white' }}">
                  {{ $st->first_name }} {{ $st->last_name }}
                </td>
                @foreach ($subjects as $s)
                  @php $v = $existing[$s->id][$st->id] ?? null; @endphp
                  <td class="px-3 py-2 text-center border-l border-gray-100 {{ (is_numeric($v) && $v < 40 && ($period['mode'] ?? 'months') !== 'tests') ? 'text-red-600 font-semibold' : 'text-gray-800' }}">
                    @if ($v === '')<span class="text-gray-400">abs</span>@elseif ($v === null)<span class="text-gray-300">&ndash;</span>@else{{ $v }}@endif
                  </td>
                @endforeach
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>

    @endif

  </div>
</x-page>

{{--
    Entering marks: the class's mark book for one test, exam or month. Pupils down,
    subjects across, one ruled grid, and the whole cell is the field.

    A mark that is not possible is never saved: it stays to be seen, in red, with
    the reason right above it. Done stops there too, so it is never lost unseen. Colour means something here or it is not
    there: blue is where you are and what you can press, red is wrong.

    Everything the grid does lives in this form's own component and reaches the form
    through $root. Nothing looks the form up on the page: the demo bar and the
    account menu carry forms of their own.
--}}
@php
    $editableSubjects = $editableSubjects ?? null;
    $restricted = is_array($editableSubjects);
    $locked = fn ($s) => $restricted && ! in_array($s->id, $editableSubjects);
    $maxOf = fn ($s) => $columnMeta[$s->id]['max'] ?? ($defaultMax ?? 100);
    // One maximum for the whole book is said once, above it, not in every column.
    $sameMax = $tests && $subjects->map($maxOf)->unique()->count() === 1 ? $maxOf($subjects->first()) : null;
    $showTotals = $termTotals->contains(fn ($t) => $t['total'] !== null);
@endphp
<div class="markbook">
  <a class="markbook-back" href="{{ route('term-grid.report', $pp) }}">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Results</a>

  <form method="POST" action="{{ route('term-grid.save', $offering) }}"
    x-data="{
      // dirty: typed since the last autosave started. unsaved: not on the server
      // yet, which also covers an autosave that failed. wrong: how many marks on
      // the page are not possible. at: the cell the teacher is in.
      saving: false, savedAt: null, dirty: false, unsaved: false, problem: null, retry: null,
      wrong: 0, summary: '', gaps: [], at: null,
      // The reason above a wrong mark: which cell it is for, and where it stands.
      tipFor: null, tip: null,
      init() {
        this.look();
        // Warn before leaving the grid only while marks are not saved yet.
        window.addEventListener('beforeunload', (e) => {
          if (this.unsaved) { e.preventDefault(); e.returnValue = ''; }
        });
      },
      cells() { return [...this.$root.querySelectorAll('input[data-r]')]; },
      cell(r, c) { return this.$root.querySelector(`input[data-r='${r}'][data-c='${c}']`); },
      // Why this cannot be a mark, or null.
      why(el) {
        if (el.value === '' || el.dataset.absent) return null;
        if (! /^\d+$/.test(el.value)) return 'Whole marks only';
        return +el.value > +el.dataset.max ? `The highest mark is ${el.dataset.max}` : null;
      },
      // Look at the whole book again: what is wrong, and what is still missing.
      look() {
        const cells = this.cells(), wrong = cells.filter((el) => this.why(el) !== null);
        cells.forEach((el) => {
          if (wrong.includes(el)) { el.setAttribute('aria-invalid', 'true'); el.setAttribute('aria-description', this.why(el)); }
          else if (el.hasAttribute('aria-invalid')) { el.removeAttribute('aria-invalid'); el.removeAttribute('aria-description'); }
        });
        this.place();
        this.wrong = wrong.length;
        // A subject nobody has started is not a list of missing marks. A mark that is
        // not possible is still missing.
        const started = new Set(cells.filter((el) => el.value !== '').map((el) => el.dataset.c));
        const all = new Set(cells.map((el) => el.dataset.c)), gaps = cells.filter((el) => (el.value === '' || wrong.includes(el)) && started.has(el.dataset.c));
        const later = all.size - started.size;
        this.gaps = gaps.length > 5 ? [] : gaps.map((el) => ({ r: el.dataset.r, c: el.dataset.c, label: el.getAttribute('aria-label') }));
        this.summary = ! started.size ? 'No marks yet'
          : (gaps.length ? `${gaps.length} mark${gaps.length === 1 ? ' is' : 's are'} missing` : 'All marks are in')
            + (later ? `. ${later} subject${later === 1 ? '' : 's'} not started` : '');
      },
      // Say what is wrong with this mark. It stays after the teacher moves on, until
      // the mark is right or another wrong one is pointed at.
      point(el) {
        if (this.why(el) === null) return;
        this.tipFor = { r: el.dataset.r, c: el.dataset.c };
        this.place();
      },
      // Above the mark: that cell is already filled, whichever way a teacher works.
      place() {
        const el = this.tipFor && this.cell(this.tipFor.r, this.tipFor.c);
        const text = el ? this.why(el) : null;
        if (text === null) { this.tip = this.tipFor = null; return; }
        // Never over the cell the teacher is in.
        if (this.at && this.at.r == this.tipFor.r - 1 && Math.abs(this.at.c - this.tipFor.c) < 2) { this.tip = null; return; }
        const form = this.$root.getBoundingClientRect(), cell = el.getBoundingClientRect();
        const corner = this.$root.querySelector('thead th').getBoundingClientRect(), middle = cell.left + cell.width / 2;
        // Scrolled away behind the titles or the names.
        if (cell.top < corner.bottom - 2 || middle < corner.right) { this.tip = null; return; }
        const x = Math.max(100, Math.min(middle, document.documentElement.clientWidth - 100));
        this.tip = { text, style: `left:${x - form.left}px;top:${cell.top - form.top}px;--arrow:${middle - x}px` };
      },
      // Done with a wrong mark in the book: go there first. It would be lost.
      done(e) {
        if (! this.wrong) { this.unsaved = false; return; }
        e.preventDefault();
        this.firstWrong();
      },
      firstWrong() {
        const el = this.cells().find((el) => this.why(el) !== null);
        if (el) this.go(el.dataset.r, el.dataset.c);
      },
      changed() { this.dirty = true; this.unsaved = true; this.look(); },
      typed(e) {
        const el = e.target;
        // Another 'out of' for a column: its marks are judged by that from now on.
        const column = /^max\[(\d+)\]$/.exec(el.name || '');
        if (column && el.value && el.validity.valid) {
          this.cells().filter((m) => m.name.startsWith(`scores[${column[1]}]`)).forEach((m) => { m.dataset.max = el.value; });
        }
        if (el.matches('input[data-r]')) {
          el.value = el.value.replace(/[^\d.,]/g, '');
          el.dataset.absent = '';
          // A cell emptied here loses its mark on the server too. A cell that was
          // blank all along says nothing: a colleague may have filled it since.
          el.dataset.cleared = el.value === '' ? 1 : '';
          this.enter(el);
        }
        this.changed();
      },
      // Letters cannot be typed. The a of absent marks the pupil absent.
      letters(e) {
        if (! e.target.matches('input[data-r]') || ! e.data || ! /[^\d.,]/.test(e.data)) return;
        if (e.data.length === 1) e.preventDefault();
        if (e.data.toLowerCase() === 'a') this.absent(e.target, true);
      },
      absent(el, was) {
        el.value = was ? 'absent' : '';
        el.dataset.absent = was ? 1 : '';
        el.dataset.cleared = was ? '' : 1;
        this.changed();
        this.enter(el);
        el.dispatchEvent(new CustomEvent('markchange', { bubbles: true }));
      },
      enter(el) {
        this.at = { r: el.dataset.r, c: el.dataset.c, label: el.getAttribute('aria-label'), absent: !! el.dataset.absent };
        this.point(el);
        this.place();
      },
      go(r, c) {
        const el = this.cell(r, c);
        if (el) { el.focus(); el.select(); el.scrollIntoView({ block: 'nearest', inline: 'nearest' }); }
      },
      // What is sent, by the autosave and by Done: no impossible marks, who was
      // absent, and which cells were emptied.
      fill(data) {
        this.cells().forEach((el) => {
          const as = (list) => data.append(el.name.replace('scores', list), 1);
          if (el.dataset.absent) { data.delete(el.name); as('absent'); }
          else if (this.why(el) !== null) data.delete(el.name);
          else if (el.dataset.cleared && el.value === '') as('cleared');
        });
      },
      async autosave() {
        if (! this.dirty || this.saving) return;
        clearTimeout(this.retry);
        this.dirty = false; this.saving = true;
        const emptied = this.cells().filter((el) => el.dataset.cleared);
        try {
          const res = await fetch(this.$root.action, {
            method: 'POST', body: new FormData(this.$root),
            headers: { 'Accept': 'application/json' }, credentials: 'same-origin',
          });
          if (res.status >= 500) throw new Error();
          if (res.ok) {
            const refused = (await res.json()).not_saved;
            this.problem = refused.length ? `Not saved: ${refused.join('; ')}.` : null;
            // Emptied once is enough: a colleague may fill the cell after this.
            if (! refused.length) emptied.forEach((el) => { if (el.value === '') el.dataset.cleared = ''; });
            this.savedAt = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
            if (! this.dirty && ! refused.length && ! this.wrong) this.unsaved = false;
          } else if (res.status === 401 || res.status === 419) {
            this.problem = 'Not saved: you are signed out. Write down your last marks, then sign in again.';
          } else if (res.status === 422) {
            this.problem = 'Nothing is saved: \'out of\' must be a whole number from 1 to 100.';
          } else {
            this.problem = `Not saved: ${(await res.json()).message || 'KUBO refused these marks'}`;
          }
        } catch (e) {
          // No connection, or a fault on the server: the marks are still here.
          this.problem = 'Not saved yet. Trying again. Keep this page open.';
          this.retry = setTimeout(() => { this.dirty = true; this.autosave(); }, 5000);
        } finally { this.saving = false; if (this.dirty) this.autosave(); }
      },
      // Demo helper: a plausible spread of marks (fails, passes and a few high
      // ones). The pool is in percent and scaled to each column's own maximum.
      fillExample() {
        const pool = [92, 85, 78, 70, 66, 60, 55, 50, 45, 40, 35, 28, 63, 48, 73, 58, 22, 88];
        this.cells().filter((el) => ! el.dataset.absent).forEach((el, i) => {
          el.value = Math.round(pool[(i * 5 + 3) % pool.length] / 100 * el.dataset.max);
        });
        this.$root.dispatchEvent(new Event('input', { bubbles: true }));
      },
      nav(e) {
        const el = e.target;
        if (! el.matches('input[data-r]')) return;
        const moves = { ArrowUp: [-1, 0], ArrowDown: [1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1], Enter: [1, 0] };
        const step = moves[e.key];
        if (! step) return;
        e.preventDefault();
        let r = parseInt(el.dataset.r) + step[0], c = parseInt(el.dataset.c) + step[1];
        // Step over the columns of another teacher, which have no fields.
        for (let i = 0; i < 40 && r >= 0 && c >= 0; i++, r += step[0], c += step[1]) {
          if (this.cell(r, c)) return this.go(r, c);
        }
      },
    }"
    @keydown="nav($event)" @beforeinput="letters($event)"
    @focusin="$event.target.matches('input[data-r]') && (enter($event.target), $event.target.select())"
    @input="typed($event)" @formdata="fill($event.formData)"
    @input.debounce.2000ms="autosave()" @markchange.debounce.1000ms="autosave()"
    @submit="done($event)"
    @mouseover="$event.target.matches('input[aria-invalid]') && point($event.target)"
    @scroll.window.capture.passive="tipFor && place()" @resize.window="tipFor && place()">
    @csrf
    <input type="hidden" name="term" value="{{ $period['term']->id }}">
    <input type="hidden" name="month" value="{{ $period['month']['value'] ?? '' }}">

    <div class="markbook-top">
      <div>
        <h1>{{ $offering->displayName() }}, {{ $period['month']['label'] ?? '' }}, {{ $period['term']->name }}</h1>
        <p role="status">@if ($sameMax)Marks are out of {{ $sameMax }}. @endif<span x-text="summary"></span>&nbsp;</p>
      </div>
      <div class="markbook-tools">
        @if (empty($period['month']['type']))
          {{-- Public schools: each month is a Test or an Exam the teacher picks. --}}
          <fieldset>
            <legend class="sr-only">These marks are for a</legend>
            @foreach (['Test', 'Exam'] as $kind)
              <label><input type="radio" name="type" value="{{ $kind }}" @checked($period['typeName'] === $kind)>{{ $kind }}</label>
            @endforeach
          </fieldset>
        @endif
        @if (($gradedHidden ?? 0) > 0)
          <a href="{{ route('term-grid.edit', $pp + ['edit' => 1, 'graded' => 1]) }}">Show {{ $gradedHidden }} graded subject{{ $gradedHidden === 1 ? '' : 's' }}</a>
        @elseif ($showGraded ?? false)
          <a href="{{ route('term-grid.edit', $pp + ['edit' => 1]) }}">Hide graded subjects</a>
        @endif
        {{-- The public demo runs APP_ENV=production, so gate on demo mode too. --}}
        @if (config('app.demo') || ! app()->environment('production'))
          <button type="button" @click="fillExample()">Fill example marks (demo)</button>
        @endif
      </div>
    </div>
    @if ($restricted)
      <p class="markbook-note">You can enter {{ $subjects->whereIn('id', $editableSubjects)->pluck('name')->join(', ', ' and ') ?: 'none of these subjects' }}. The other columns are only to read.</p>
    @endif

    <table style="--columns: {{ $subjects->count() + ($showTotals ? 1 : 0) }}">
      <thead>
        <tr>
          <th scope="col">Pupil</th>
          @foreach ($subjects as $s)
            @php
              $meta = $columnMeta[$s->id] ?? null;
              // A column whose assessment already carries scores under ANOTHER type is
              // pinned there; save() refuses to rewrite it. Only the mismatch is worth a word.
              $pinnedType = ($meta && ($meta['locked_type'] ?? false) && $meta['type'] !== ($period['typeName'] ?? null)) ? $meta['type'] : null;
            @endphp
            <th scope="col" class="m">{{ $s->name }}
              @if ($sameMax)
              @elseif ($tests || $locked($s))
                {{-- In tests mode the scales are fixed: tests /25, exams /75. --}}
                <span>out of {{ $maxOf($s) }}</span>
              @else
                <span x-data="{ editMax: false }">
                  <template x-if="! editMax">
                    <span>out of {{ $maxOf($s) }} <button type="button" @click="editMax = true" aria-label="Change what {{ $s->name }} is out of">change</button></span>
                  </template>
                  <template x-if="editMax">
                    <label>out of <input type="number" name="max[{{ $s->id }}]" value="{{ $maxOf($s) }}" min="1" max="100" x-init="$el.select()"></label>
                  </template>
                </span>
              @endif
              @if ($pinnedType)<span class="pinned">saved as {{ $pinnedType }}</span>@endif
            </th>
          @endforeach
          @if ($showTotals)
            <th scope="col" class="total">Total<span>this term</span></th>
          @endif
        </tr>
      </thead>
      <tbody>
        @foreach ($students as $i => $st)
          <tr>
            <th scope="row">{{ $st->first_name }} {{ $st->last_name }}</th>
            @foreach ($subjects as $s)
              @php
                $entry = $existing[$s->id][$st->id] ?? null;
                $isAbsent = $entry === '';
              @endphp
              @if ($locked($s))
                {{-- Not this teacher's subject: the mark to read, no field, nothing sent. --}}
                <td class="read">{{ $isAbsent ? 'absent' : $entry }}</td>
              @else
                <td class="m"><input type="text" inputmode="numeric" autocomplete="off" placeholder=" "
                  name="scores[{{ $s->id }}][{{ $st->id }}]" value="{{ $isAbsent ? 'absent' : $entry }}"
                  data-r="{{ $i }}" data-c="{{ $loop->index }}" data-max="{{ $maxOf($s) }}" data-absent="{{ $isAbsent ? 1 : '' }}"
                  aria-label="{{ $st->first_name }} {{ $st->last_name }}, {{ $s->name }}"></td>
              @endif
            @endforeach
            @if ($showTotals)
              <td class="total">{{ isset($termTotals[$st->id]['total']) ? (int) round($termTotals[$st->id]['total']) : '' }}</td>
            @endif
          </tr>
        @endforeach
      </tbody>
    </table>
    <p class="markbook-tip" role="alert" x-show="tip" x-cloak x-text="tip?.text" :style="tip?.style"></p>

    <div class="markbook-gaps" x-show="gaps.length" x-cloak>
      <h2>Still missing</h2>
      <ul>
        <template x-for="gap in gaps" :key="gap.r + '-' + gap.c">
          <li>
            <button type="button" class="soft" @click="go(gap.r, gap.c)" x-text="gap.label"></button>
            <button type="button" @click="absent(cell(gap.r, gap.c), true)" :aria-label="'Was absent: ' + gap.label">Was absent</button>
          </li>
        </template>
      </ul>
    </div>

    {{-- Always in reach at the bottom: the cell you are in, whether it is saved, and Done. --}}
    <div class="markbook-bar">
      <div class="here" x-show="at" x-cloak>
        <span x-text="at?.label"></span>
        <button type="button" @click="absent(cell(at.r, at.c), ! at.absent); go(at.r, at.c)" x-text="at?.absent ? 'Was not absent' : 'Was absent'"></button>
      </div>
      <div class="state" aria-live="polite">
        <button type="button" class="bad" x-show="wrong" x-cloak x-text="`${wrong} mark${wrong === 1 ? ' is' : 's are'} not saved`"
          @click="firstWrong()"></button>
        <span class="bad" x-show="problem" x-cloak x-text="problem"></span>
        <span x-show="saving && ! problem && ! wrong">Saving&hellip;</span>
        <span x-show="! saving && ! problem && ! wrong && savedAt" x-cloak>Saved &check; <span x-text="savedAt"></span></span>
      </div>
      {{-- Marks save by themselves; Done is the way back, and saves without JavaScript. --}}
      <button type="submit" class="done">Done</button>
    </div>
  </form>
</div>

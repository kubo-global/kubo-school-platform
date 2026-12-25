<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Marks overview</title>
  <style>
    @page { margin: 30px 34px; }
    * { font-family: DejaVu Sans, sans-serif; }
    body { color: #1f2937; font-size: 11px; }
    .page { page-break-after: always; }
    .page.last { page-break-after: auto; }
    .header { border-bottom: 2px solid #3d5494; padding-bottom: 6px; margin-bottom: 8px; }
    .school { font-size: 11px; color: #4b5563; }
    .title { font-size: 17px; font-weight: bold; }
    .intro { margin: 0 0 10px; line-height: 1.4; }
    table.grid { width: 100%; border-collapse: collapse; }
    table.grid th, table.grid td { border: 1px solid #cbd5e1; padding: 4px 6px; text-align: center; vertical-align: top; }
    table.grid thead th { background: #eef1f8; color: #34486f; font-size: 9.5px; vertical-align: bottom; }
    table.grid .left { text-align: left; }
    table.grid tr { page-break-inside: avoid; }
    .small { font-size: 8.5px; color: #4b5563; }
    td.look { background: #fdf3d7; font-weight: bold; }
    h2 { font-size: 12px; margin: 12px 0 3px; }
    ul { margin: 0; padding-left: 16px; line-height: 1.45; }
    p { margin: 0; line-height: 1.45; }
    .after { margin-top: 6px; }
    .tell { page-break-inside: avoid; }
    .line { border-bottom: 1px solid #6b7280; height: 22px; }
  </style>
</head>
<body>
  @if ($classes->count() > 1)
    @php $names = $classes->flatMap(fn ($c) => array_column($c['subjects'], 'subject'))->unique()->values(); @endphp
    @foreach ($names->chunk(12) as $part)
      <div class="page">
        <div class="header">
          <div class="school">{{ $school->name }}</div>
          <div class="title">Marks overview, {{ $term->name }}, {{ $year }}</div>
        </div>
        <p class="intro">How many of each kind are in KUBO, per class and subject: <b>{{ $types->map(fn ($t) => mb_strtolower($t).'s')->implode(' + ') }}</b>. Empty: the class does not have the subject, or has no marks for it in KUBO and it is not in the total. The next pages show each class.</p>
        <table class="grid">
          <thead>
            <tr>
              <th class="left">Class</th>
              <th>Pupils</th>
              @foreach ($part as $name)<th>{{ $name }}</th>@endforeach
              <th>To check</th>
            </tr>
          </thead>
          <tbody>
            @foreach ($classes as $c)
              @php $by = collect($c['subjects'])->keyBy('subject'); @endphp
              <tr>
                <td class="left" style="white-space: nowrap;"><b>{{ $c['class'] }}</b></td>
                <td>{{ $c['pupils'] }}</td>
                @foreach ($part as $name)
                  <td>{{ isset($by[$name]) && ($by[$name]['in_total'] || array_filter($by[$name]['types'])) ? collect($by[$name]['types'])->map(fn ($items) => count($items))->implode(' + ') : '' }}</td>
                @endforeach
                <td class="{{ $c['checks'] ? 'look' : '' }}">{{ count($c['checks']) }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endforeach
  @endif

  @foreach ($classes as $c)
    @php
      // A subject outside the total without marks is no gap: one line below the table, not a row of zeros.
      [$without, $rows] = collect($c['subjects'])->partition(fn ($r) => ! $r['in_total'] && ! array_filter($r['types']));
    @endphp
    <div class="page {{ $loop->last ? 'last' : '' }}">
      <div class="header">
        <div class="school">{{ $school->name }}</div>
        <div class="title">Marks overview, {{ $c['class'] }}, {{ $term->name }}, {{ $year }}</div>
      </div>
      <p class="intro">This is what is in KUBO for the {{ $c['pupils'] }} pupils of this class. The reports will be made from it. Please compare it with your mark book.</p>
      <table class="grid">
        <thead>
          <tr>
            <th class="left">Subject</th>
            @foreach ($types as $type)<th>{{ $type }}s</th>@endforeach
            <th>Empty<br>marks</th>
            <th>Absent<br>marks</th>
            <th>Pupils with<br>a term mark</th>
            <th>In the<br>total</th>
          </tr>
        </thead>
        <tbody>
          @foreach ($rows as $row)
            <tr>
              <td class="left"><b>{{ $row['subject'] }}</b></td>
              @foreach ($row['types'] as $items)
                <td>
                  <b>{{ count($items) }}</b>
                  @if ($items)<span class="small">&nbsp; {{ collect($items)->groupBy('out_of')->map(fn ($same, $max) => $same->pluck('name')->implode(', ').' (out of '.$max.')')->implode(', ') }}</span>@endif
                </td>
              @endforeach
              <td class="{{ $row['empty'] ? 'look' : '' }}">{{ $row['empty'] }}</td>
              <td>{{ $row['absent'] }}</td>
              <td class="{{ $row['term_marks'] < $c['pupils'] ? 'look' : '' }}">{{ $row['term_marks'] }} of {{ $c['pupils'] }}</td>
              <td>{{ $row['in_total'] ? 'yes' : 'no' }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>

      @if ($without->isNotEmpty())
        <p class="after">No marks in KUBO, and not in the total: {{ $without->pluck('subject')->implode(', ') }}.</p>
      @endif

      @if ($c['checks'])
        <h2>Please check</h2>
        <ul>@foreach ($c['checks'] as $check)<li>{{ $check }}</li>@endforeach</ul>
      @endif

      <h2>How KUBO makes the term mark</h2>
      <p>{{ $rule }} Absent counts as 0. An empty mark is left out, and a pupil without any mark for one of these gets no term mark.</p>

      <div class="tell">
      <h2>Is something not right? Tell us before the reports are made</h2>
      <div class="line"></div>
      <div class="line"></div>
      </div>
    </div>
  @endforeach
</body>
</html>

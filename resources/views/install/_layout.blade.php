<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  @vite(['resources/css/app.css', 'resources/js/app.js'])
  <title>{{ 'KUBO | Set up'.(isset($heading) ? ' · '.$heading : '') }}</title>
</head>
<body class="min-h-screen bg-canvas">
  @php
    $onWelcome = request()->routeIs('install.index');
    $step = ['install.school' => 1, 'install.structure' => 2, 'install.classes' => 3, 'install.features' => 4, 'install.admin' => 5, 'install.review' => 6][request()->route()?->getName()] ?? 0;
    $steps = ['School', 'Year', 'Classes', 'Features', 'Account', 'Review'];
  @endphp
  <x-entry heading="Welcome to KUBO" width="max-w-xl"
    :subheading="$onWelcome ? 'Let\'s install KUBO for your school. This is where it all begins, and it only takes a few minutes.' : 'Setting up your school'">

    {{-- Step indicator (hidden on the welcome intro): a numbered list a screen
         reader reads as "step 3 of 6", the current step marked, not only coloured. --}}
    @unless ($onWelcome)
    <ol class="flex flex-wrap items-center justify-center gap-y-2 mb-8" aria-label="Steps">
      @foreach ($steps as $i => $label)
        @php $n = $i + 1; @endphp
        <li class="flex items-center" @if ($step === $n) aria-current="step" @endif>
          <span class="flex items-center justify-center w-8 h-8 text-sm font-bold rounded-full {{ $step >= $n ? 'bg-brand-blue text-white' : 'bg-white text-ink-muted border-2 border-control' }}">{{ $n }}</span>
          <span class="ml-2 mr-3 text-sm {{ $step === $n ? 'font-bold text-ink' : 'text-ink-muted' }} hidden sm:inline">{{ $label }}</span>
          @if ($n < count($steps))
            <span class="w-4 h-0.5 mr-3 sm:w-6 {{ $step > $n ? 'bg-brand-blue' : 'bg-control' }}" aria-hidden="true"></span>
          @endif
        </li>
      @endforeach
    </ol>
    @endunless

    @if ($errors->any())
      <div class="p-4 mb-6 text-base text-red-800 border-l-4 border-red-700 bg-red-50" role="alert">
        <ul class="space-y-1 list-disc list-inside">
          @foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach
        </ul>
      </div>
    @endif
    @yield('content')
  </x-entry>
</body>
</html>

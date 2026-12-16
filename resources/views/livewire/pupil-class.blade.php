{{-- The pupil's class, and for the office the three changes to it. A change is
     said in words first and done on the second click. --}}
<div>
  @if ($class && $office)
    <div class="p-5 mt-4 bg-white border border-gray-200 rounded-lg shadow-sm">
      <h3 class="mb-3 text-base font-semibold text-gray-900">Class</h3>

      <p class="text-sm text-gray-900">
        @if ($user->archived)
          Left the school. Was in {{ $class->displayName() }}, {{ $class->schoolyear->name }}.
        @else
          {{ $class->displayName() }}, {{ $class->schoolyear->name }}.
        @endif
      </p>

      @if ($done)
        <p class="mt-2 text-sm text-green-800" role="status">{{ $done }}</p>
      @endif

      @if (! $change)
        <div class="flex flex-wrap gap-x-6 gap-y-2 mt-3 text-sm">
          @if ($user->archived)
            <button type="button" wire:click="ask('back')" class="font-medium text-brand-blue-dark underline underline-offset-2 hover:text-brand-blue">Came back to school</button>
          @else
            @if ($classes->isNotEmpty())
              <button type="button" wire:click="ask('move')" class="font-medium text-brand-blue-dark underline underline-offset-2 hover:text-brand-blue">Move to another class</button>
            @endif
            <button type="button" wire:click="ask('left')" class="font-medium text-brand-blue-dark underline underline-offset-2 hover:text-brand-blue">Left the school</button>
          @endif
        </div>
      @else
        <div class="mt-4 space-y-3">
          @if ($change === 'move')
            <div>
              <label for="pupil-class-to" class="block text-sm font-medium text-gray-700">Move to</label>
              <select id="pupil-class-to" wire:model.live="to"
                class="block w-full max-w-xs px-3 py-2 mt-1 text-sm bg-white border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-brand-blue focus:border-brand-blue">
                <option value="">Choose a class</option>
                @foreach ($classes as $option)
                  <option value="{{ $option->id }}">{{ $option->displayName() }}</option>
                @endforeach
              </select>
            </div>
          @endif

          @foreach ($lines as $line)
            <p class="text-sm text-gray-800">{{ $line }}</p>
          @endforeach

          @if ($problem)
            <p class="text-sm text-red-700">{{ $problem }}</p>
          @endif

          <div class="flex flex-wrap items-center gap-4">
            @if ($digest)
              <x-button type="button" wire:click="confirm" wire:loading.attr="disabled">
                {{ match ($change) { 'move' => 'Move', 'left' => 'Mark as left', 'back' => 'Back in school' } }}
              </x-button>
            @endif
            <button type="button" wire:click="cancel" class="text-sm text-gray-600 hover:text-gray-900">Cancel</button>
          </div>
        </div>
      @endif
    </div>
  @endif
</div>

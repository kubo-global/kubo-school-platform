<x-page title="Set up sign-in">
  <div class="w-full px-4 py-8 sm:w-1/2 sm:px-0 mx-auto">
    <h2 class="text-lg font-medium text-gray-900">Sign-in for {{ $user->first_name }} {{ $user->last_name }}</h2>
    <p class="mt-1 mb-6 text-sm text-gray-500">
      Hand the screen to {{ $user->first_name }}, who types a PIN of six digits that only they know.
      They sign in with it from now on. If it is forgotten, or the account locks after {{ \App\Operations\StaffPin::LOCK_AFTER }} wrong tries, set a new one here together.
    </p>

    @if($errors->any())
    <div class="p-3 mb-4 bg-red-50 border border-red-200 rounded-md text-sm text-red-700">
      @foreach($errors->all() as $error) <p>{{ $error }}</p> @endforeach
    </div>
    @endif

    <form method="POST" action="{{ route('users.pin.store', $user) }}" autocomplete="off">
      @csrf
      <div class="space-y-4">
        <div>
          <label for="pin" class="block text-sm font-medium text-gray-700">PIN</label>
          <input required type="password" name="pin" id="pin" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="new-password"
            class="block w-40 px-3 py-2 mt-1 text-lg tracking-widest border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-gray-900 focus:border-gray-900">
        </div>
        <div>
          <label for="pin_confirmation" class="block text-sm font-medium text-gray-700">The same PIN again</label>
          <input required type="password" name="pin_confirmation" id="pin_confirmation" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="new-password"
            class="block w-40 px-3 py-2 mt-1 text-lg tracking-widest border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-gray-900 focus:border-gray-900">
        </div>
        <div class="flex items-center gap-4">
          <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-gray-800 rounded-md hover:bg-gray-900">Save PIN</button>
          <a href="{{ route('users.index') }}" class="text-sm text-gray-500 hover:text-gray-700">Cancel</a>
        </div>
      </div>
    </form>
  </div>
</x-page>

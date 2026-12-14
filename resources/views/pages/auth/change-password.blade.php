<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>KUBO | Set your password</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-canvas">
    <x-entry heading="Set your password" subheading="Choose a password you will remember. You will use it to log in from now on.">
        @foreach ($errors->all() as $error)
            <p class="p-4 mb-6 text-base font-semibold text-red-800 border-l-4 border-red-700 bg-red-50" role="alert">{{ $error }}</p>
        @endforeach

        <form method="POST" action="{{ route('password.update') }}" class="space-y-6" x-data="{ show: false }">
            @csrf
            <div>
                <x-label for="password">New password</x-label>
                <x-input id="password" name="password" required minlength="4" x-bind:type="show ? 'text' : 'password'" type="password" autofocus :invalid="$errors->any()" />
            </div>
            <label class="flex items-center gap-3 text-base cursor-pointer text-ink">
                <input type="checkbox" x-model="show" class="w-6 h-6 rounded border-control accent-brand-blue"> Show password
            </label>
            <x-button class="w-full">Save and continue</x-button>
        </form>

        <div class="mt-8">
            <a href="{{ route('logout') }}" class="text-base font-semibold text-brand-blue-dark underline underline-offset-4 hover:text-ink">Not you? Sign out</a>
        </div>
    </x-entry>
</body>
</html>

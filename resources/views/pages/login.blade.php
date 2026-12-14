@php
    // What a tile says under a name: the role people know each other by.
    $roleLabels = ['headmaster' => 'Headmaster', 'admin' => 'Office', 'assistant_coordinator' => 'Assistant coordinator',
        'coordinator' => 'Coordinator', 'caregiver' => 'Caregiver', 'teacher' => 'Teacher'];
    // Light tints, so the initials stay ink and readable on every one of them.
    $tints = ['#ffcd31', '#8fceac', '#a9c1e6', '#f6b3b4', '#f1d9a8', '#cdbfe8'];
    $people = $users->map(function ($u) use ($roleLabels, $tints) {
        $names = $u->getRoleNames();
        $role = collect($roleLabels)->first(fn ($label, $key) => $names->contains($key));

        return [
            'id' => $u->id,
            'name' => trim($u->first_name.' '.$u->last_name),
            'initials' => mb_strtoupper(mb_substr($u->first_name, 0, 1).mb_substr($u->last_name, 0, 1)),
            'role' => $role,
            'tint' => $tints[$u->id % count($tints)],
            'pin' => (bool) $u->uses_pin,
        ];
    })->values();
    $hour = (int) $today->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
    $day = $today->format('l j F').($term ? ". {$term->name}, week {$week}" : '');
@endphp
<x-page title="Log in" :flash="false">
    <x-entry width="max-w-none">
        <div x-data="{
                people: {{ \Illuminate\Support\Js::from($people) }},
                door: null, chosen: null, query: '',
                init() {
                    {{-- After a wrong try the person stays chosen: only the password is typed again. --}}
                    const p = this.people.find(p => String(p.id) === {{ \Illuminate\Support\Js::from((string) old('id')) }});
                    if (p) { this.door = 'staff'; this.choose(p); }
                },
                staff() { this.door = 'staff'; this.$nextTick(() => document.getElementById('findName').focus()); },
                start() { this.door = null; this.chosen = null; this.query = ''; },
                {{-- Names show only once you start typing yours: the door does not put the
                     whole staff list on display for whoever walks past. --}}
                get typed() { return this.query.trim().length >= 2; },
                get shown() {
                    const q = this.query.trim().toLowerCase();
                    {{-- The start of any name counts (Fatou finds Aji Fatou Jabang), not letters inside one. --}}
                    const hit = p => { const n = p.name.toLowerCase(); return n.startsWith(q) || n.split(/\s+/).some(w => w.startsWith(q)); };
                    return this.typed ? this.people.filter(hit).slice(0, 6) : [];
                },
                choose(p) { this.chosen = p; this.$nextTick(() => document.getElementById('password').focus()); },
                back() { this.chosen = null; this.$nextTick(() => document.getElementById('findName').focus()); },
             }">
            {{-- On a phone the date only: the greeting is the first thing to go when space is short. --}}
            <p class="text-base sm:text-lg text-ink-muted"><span class="hidden sm:inline">{{ $greeting }}. </span>{{ $day }}.</p>

            {{-- Step one: who are you? Two equal answers, one question. Staff find their
                 name and type a password; pupils find their grade, class and name. --}}
            <section x-show="! door" class="max-w-md mt-5 sm:mt-8" aria-labelledby="whoHeading">
                <h2 id="whoHeading" class="text-xl font-extrabold sm:text-2xl text-ink">Who's logging in?</h2>
                <div class="grid grid-cols-2 gap-3 mt-4">
                    <button type="button" @click="staff()" class="flex flex-col items-center justify-center w-full gap-3 px-3 py-6 text-center bg-white border-2 border-gray-200 min-h-36 hover:border-brand-blue">
                        <span class="flex items-center justify-center w-14 h-14 rounded-full bg-brand-blue" aria-hidden="true">
                            <svg class="w-8 h-8 text-white" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path stroke-linecap="round" d="M4 21c0-4.4 3.6-8 8-8s8 3.6 8 8"/></svg>
                        </span>
                        <span>
                            <span class="block text-lg font-bold text-ink">Staff</span>
                        </span>
                    </button>
                    <a href="{{ route('student-login.select-grade') }}" class="flex flex-col items-center justify-center w-full gap-3 px-3 py-6 text-center bg-white border-2 border-gray-200 min-h-36 hover:border-brand-blue">
                        <span class="flex items-center justify-center w-14 h-14 rounded-full bg-brand-blue" aria-hidden="true">
                            <svg class="w-8 h-8 text-white fill-current" viewBox="0 0 240 240"><path d="M228.39 76.13l11.24-6.48L125.94 4 1 76.13 38.9 98v87.53l87 50.24 87-50.24V85l-87 50.26-75.77-43.73 64.57-37.28-11.24-6.48L38.9 85l-15.43-8.87L125.94 17l102.45 59.13zM50.14 104.49l75.8 43.84 75.79-43.84V179l-75.79 43.83L50.14 179v-74.51z"/></svg>
                        </span>
                        <span>
                            <span class="block text-lg font-bold text-ink">Pupil</span>
                        </span>
                    </a>
                </div>
            </section>

            {{-- Staff: type your name, choose yourself. Names show only once you type,
                 so the door never lays out the whole staff list. --}}
            <section x-show="door === 'staff' && ! chosen" x-cloak class="max-w-md mt-3 sm:mt-6">
                <button type="button" @click="start()" class="inline-flex items-center gap-2 mb-2 -ml-1 text-base font-semibold underline min-h-12 text-brand-blue-dark underline-offset-4 hover:text-ink">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M11 17l-5-5 5-5M18 12H6"/></svg>
                    Back
                </button>
                <h2 class="text-xl font-extrabold sm:text-2xl text-ink"><label for="findName">What is your name?</label></h2>
                <div class="mt-3 sm:mt-4">
                    <x-input id="findName" type="search" x-model="query" autocomplete="off" placeholder="Type your name"
                        x-on:keydown.enter.prevent="shown.length && choose(shown[0])" aria-describedby="findHint" />
                    <p id="findHint" x-show="! typed" class="mt-2 text-base text-ink-muted">Type the first letters, then choose yourself.</p>
                </div>

                <ul x-show="shown.length" x-cloak class="mt-3 border-gray-200 divide-y divide-gray-200 border-y" aria-label="Staff who match">
                    <template x-for="p in shown" :key="p.id">
                        <li>
                            <button type="button" @click="choose(p)"
                                class="flex items-center w-full gap-3 px-1 py-2 text-left bg-white min-h-14 hover:bg-gray-50">
                                <span class="flex items-center justify-center w-10 h-10 text-base font-extrabold rounded-full shrink-0 text-ink" :style="'background:' + p.tint" x-text="p.initials" aria-hidden="true"></span>
                                <span>
                                    <span class="block text-base font-semibold leading-snug text-ink" x-text="p.name"></span>
                                    <span class="block text-sm text-ink-muted" x-show="p.role" x-text="p.role"></span>
                                </span>
                            </button>
                        </li>
                    </template>
                </ul>
                <p x-show="typed && ! shown.length" x-cloak role="status" class="mt-3 text-base text-ink-muted">Nobody by that name. Ask the headmaster to add you.</p>

            </section>

            {{-- Step two: the chosen person, and their password or PIN. --}}
            <section x-show="chosen" x-cloak class="max-w-md mt-8">
                <div class="flex items-center gap-4">
                    <span class="flex items-center justify-center w-16 h-16 text-xl font-extrabold rounded-full shrink-0 text-ink" :style="chosen && 'background:' + chosen.tint" x-text="chosen?.initials" aria-hidden="true"></span>
                    <div>
                        <h2 class="text-2xl font-extrabold text-ink" x-text="chosen ? 'Hello, ' + chosen.name.split(' ')[0] : ''"></h2>
                        <button type="button" @click="back()" class="text-base font-semibold underline min-h-12 text-brand-blue-dark underline-offset-4 hover:text-ink">Not you? Choose again</button>
                    </div>
                </div>

                <form method="POST" action="{{ route('login') }}" class="mt-6 space-y-6">
                    @csrf
                    <input type="hidden" name="id" :value="chosen?.id">
                    <div>
                        <x-label for="password" x-text="chosen?.pin ? 'PIN' : 'Password'">Password</x-label>
                        <input name="password" id="password" type="password" required :inputmode="chosen?.pin ? 'numeric' : 'text'" autocomplete="current-password"
                            @if ($errors->any()) aria-invalid="true" aria-describedby="signInProblem" @endif
                            class="block w-full px-3 text-base bg-white rounded-lg appearance-none min-h-12 text-ink {{ $errors->any() ? 'border-2 border-red-700' : 'border border-control' }}">
                        {{-- What went wrong, where the next try happens: under the field, not in a banner. --}}
                        @if ($errors->any())
                            <p id="signInProblem" role="alert" class="mt-2 text-base font-semibold text-red-700">{{ $errors->first() }}</p>
                        @endif
                        {{-- A school has no mail to send a reset link through: whoever
                             manages the staff accounts resets it, so say who to ask. --}}
                        <p class="mt-2 text-base text-ink-muted">Forgot it? The headmaster can reset it for you.</p>
                    </div>
                    {{-- Off by default: many staff share one computer in the staff room,
                         and a remembered session there would open for the next person. --}}
                    <label class="flex items-start gap-3 text-base cursor-pointer text-ink">
                        <input type="checkbox" name="remember" value="1" class="w-6 h-6 mt-0 rounded shrink-0 border-control accent-brand-blue">
                        <span>Stay signed in <span class="text-ink-muted">(only on a device nobody else uses)</span></span>
                    </label>
                    <x-button class="w-full">Log in</x-button>
                </form>
            </section>
        </div>
    </x-entry>
</x-page>

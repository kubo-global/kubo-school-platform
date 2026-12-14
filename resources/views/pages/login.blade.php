<x-page title="Log in" :flash="false">
    <x-entry heading="Welcome to KUBO" subheading="Log in to your school"
        :switch-to="[route('student-login.select-grade'), 'Student login']" nudge="Not a teacher? Click here">
        <form method="POST" action="{{ route('login') }}" class="space-y-6">
            @csrf
            {{-- Type-to-search account picker — scales to schools with many staff, unlike a long dropdown. --}}
            <div x-data="{
                    users: {{ \Illuminate\Support\Js::from($users->map(fn ($u) => ['id' => $u->id, 'name' => trim($u->first_name.' '.$u->last_name), 'pin' => (bool) $u->uses_pin])->values()) }},
                    query: '', selectedId: '', open: false, active: 0,
                    {{-- After a wrong try the name stays chosen: only the password is typed again. --}}
                    init() {
                        const u = this.users.find(u => String(u.id) === {{ \Illuminate\Support\Js::from((string) old('id')) }});
                        if (u) { this.$nextTick(() => { this.pick(u); document.getElementById('password').focus(); }); }
                    },
                    get matches() {
                        const q = this.query.trim().toLowerCase();
                        return (q ? this.users.filter(u => u.name.toLowerCase().includes(q)) : this.users).slice(0, 8);
                    },
                    get totalMatches() {
                        const q = this.query.trim().toLowerCase();
                        return (q ? this.users.filter(u => u.name.toLowerCase().includes(q)) : this.users).length;
                    },
                    sync() {
                        const q = this.query.trim().toLowerCase();
                        const exact = this.users.find(u => u.name.toLowerCase() === q);
                        this.selectedId = exact ? exact.id : (this.matches.length === 1 ? this.matches[0].id : '');
                        this.tell();
                    },
                    pick(u) { this.query = u.name; this.selectedId = u.id; this.open = false; this.tell(); },
                    {{-- The password field shows a number pad for staff who sign in with a PIN. --}}
                    tell() { const u = this.users.find(u => u.id === this.selectedId); this.$dispatch('account', { pin: !!(u && u.pin) }); },
                 }"
                 @click.away="open = false" class="relative">
                <x-label for="accountSearch">Your name</x-label>
                <input id="accountSearch" type="text" x-model="query" autocomplete="off"
                    role="combobox" aria-autocomplete="list" aria-controls="accountList" :aria-expanded="open && matches.length ? 'true' : 'false'"
                    @focus="open = true" @input="open = true; active = 0; sync()"
                    @keydown.arrow-down.prevent="open = true; active = Math.min(active + 1, matches.length - 1)"
                    @keydown.arrow-up.prevent="active = Math.max(active - 1, 0)"
                    @keydown.enter.prevent="matches[active] && pick(matches[active])"
                    @keydown.escape="open = false"
                    placeholder="Type your name"
                    class="block w-full px-3 text-base bg-white border rounded-lg min-h-12 text-ink border-control placeholder:text-ink-muted">
                <input type="hidden" name="id" :value="selectedId">
                <ul id="accountList" role="listbox" x-show="open && matches.length" x-cloak x-transition.opacity
                    class="absolute z-10 w-full mt-1 overflow-auto text-base bg-white border rounded-lg shadow-lg max-h-72 border-control">
                    <template x-for="(u, i) in matches" :key="u.id">
                        <li role="option" :aria-selected="i === active" @click="pick(u)" @mouseenter="active = i"
                            :class="i === active ? 'bg-brand-blue text-white' : 'text-ink'"
                            class="px-3 py-2 cursor-pointer" x-text="u.name"></li>
                    </template>
                    {{-- Sticky truncation note so a full staff list never looks like "only 8 people". --}}
                    <li x-show="totalMatches > matches.length" role="presentation"
                        class="sticky bottom-0 px-3 py-2 text-sm border-t bg-gray-50 text-ink-muted border-gray-200">
                        <span x-text="query
                            ? 'Showing ' + matches.length + ' of ' + totalMatches + ' — keep typing to narrow'
                            : 'Showing ' + matches.length + ' of ' + totalMatches + ' staff — type your name to find yourself'"></span>
                    </li>
                </ul>
            </div>
            <div x-data="{ pin: false }" @account.window="pin = $event.detail.pin">
                <x-label for="password" x-text="pin ? 'PIN' : 'Password'">Password</x-label>
                <input name="password" id="password" type="password" required :inputmode="pin ? 'numeric' : 'text'" autocomplete="current-password"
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
    </x-entry>
</x-page>

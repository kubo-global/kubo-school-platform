<x-page title="Backups and server">
  <div class="w-full px-4 py-8 sm:w-3/4 sm:px-0 mx-auto">

    {{-- The two copies: on the school's server, and away from the school --}}
    @php $late = collect($copies)->where('late', true); @endphp
    <div class="p-4 mb-6 bg-white border border-gray-200 rounded-lg">
      <ul class="space-y-2">
        @foreach($copies as $row)
        <li class="flex items-start gap-3">
          <svg class="mt-1.5 w-2 h-2 shrink-0 {{ $row['late'] ? 'text-brand-gold' : 'text-green-500' }}" viewBox="0 0 8 8" aria-hidden="true"><circle cx="4" cy="4" r="4" fill="currentColor"/></svg>
          <div>
            <p class="text-sm {{ $row['late'] ? 'font-semibold text-gray-900' : 'font-medium text-gray-700' }}">{{ \App\Support\BackupStatus::sentence($row) }}</p>
            <p class="text-xs text-gray-600">
              @if($row['copy'] === \App\Models\BackupLog::LOCAL)
                Made every night on the server. It helps when something is deleted by mistake.
              @else
                A copy that left the server. Only this one helps if the server breaks or is stolen.
              @endif
              @if($row['last']) Last one {{ $row['last']->format('d M Y H:i') }}. @endif
            </p>
          </div>
        </li>
        @endforeach
      </ul>
      @if($late->isNotEmpty())
        <p class="mt-4 text-sm text-gray-800">
          @if($contact)
            Call <span class="font-semibold">{{ $contact }}</span> and tell them which backup is late.
          @else
            Tell whoever looks after the school's server which backup is late.
          @endif
        </p>
      @endif
    </div>

    {{-- Whom to call --}}
    @if($canSetContact)
    <form method="POST" action="{{ route('backup.contact') }}" class="mb-8">
      @csrf
      <label for="contact" class="block text-sm font-medium text-gray-700">Who looks after the server</label>
      <p class="text-xs text-gray-500 mb-2">Name and phone number. The school is told to call them when a backup is late.</p>
      <div class="flex flex-wrap gap-2">
        <input type="text" id="contact" name="contact" value="{{ old('contact', $contact) }}" maxlength="200"
          placeholder="e.g. Robby, +220 ..." class="flex-1 min-w-0 px-3 py-2 text-sm border border-gray-300 rounded-md">
        <button type="submit" class="px-4 py-2 text-sm font-semibold text-white bg-indigo-600 rounded-md hover:bg-indigo-700">Save</button>
      </div>
    </form>
    @elseif($contact)
    <p class="mb-8 text-sm text-gray-600">Who looks after the server: <span class="font-medium">{{ $contact }}</span></p>
    @endif

    {{-- To read out over the phone when nobody can look from outside --}}
    <section class="p-4 mb-8 bg-white border border-gray-200 rounded-lg" aria-labelledby="server">
      <h2 id="server" class="text-sm font-semibold text-gray-900">The server</h2>
      <p class="mt-1 text-sm text-gray-600">Something wrong with KUBO? Call {{ $contact ?: 'whoever looks after the server' }} and read this out, and the backups above. There are no names of pupils and no passwords in it.</p>
      <dl class="mt-3 divide-y divide-gray-100">
        @foreach($server as $line)
        <div class="flex flex-wrap justify-between gap-x-4 py-2 text-sm">
          <dt class="text-gray-600">{{ $line['label'] }}</dt>
          <dd class="inline-flex items-center gap-2 {{ $line['wrong'] ? 'font-semibold text-gray-900' : 'text-gray-900' }}">
            @if($line['wrong'])
            <svg class="w-2 h-2 shrink-0 text-brand-gold" viewBox="0 0 8 8" aria-hidden="true"><circle cx="4" cy="4" r="4" fill="currentColor"/></svg>
            @endif
            {{ $line['value'] }}
          </dd>
        </div>
        @endforeach
      </dl>
      <p class="mt-2 text-sm text-gray-600">Is the date or time wrong? Say so: KUBO uses it for terms and attendance.</p>
    </section>

    {{-- Download: a copy away from the school, in your hands --}}
    @if($managesBackups)
    <div class="flex flex-wrap items-center justify-between gap-3 mb-8">
      <p class="text-sm text-gray-600">A download is a copy away from the school too. Keep it somewhere safe: it holds every pupil's data.</p>
      <a href="{{ route('backup.download') }}"
        class="inline-flex items-center px-4 py-2 text-sm font-semibold text-white bg-indigo-600 rounded-md shadow-sm hover:bg-indigo-700">
        <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
        </svg>
        Download backup now
      </a>
    </div>
    @endif

    {{-- Integration info for whoever runs the backup jobs --}}
    @if($managesBackups)
    <details class="mb-8 border border-gray-200 rounded-lg">
      <summary class="px-4 py-3 text-sm font-medium text-gray-500 cursor-pointer select-none hover:text-gray-700">
        For IT administrators: let backup jobs report here
      </summary>
      <div class="px-4 pb-4 border-t border-gray-200 pt-4 text-sm text-gray-600 space-y-3">
        <p>A backup only counts here when it is reported. End each backup job with one call: <code>"copy":"local"</code> for a dump on this server, <code>"copy":"offsite"</code> once a copy has left it. From the server itself (127.0.0.1) no token is needed; from another machine, send <code>Authorization: Bearer</code> with the <code>BACKUP_REPORT_TOKEN</code> from the server's <code>.env</code>.</p>
        <p><strong>A dump made on this server:</strong></p>
        <pre class="bg-gray-100 p-3 rounded text-xs overflow-x-auto">curl -X POST http://127.0.0.1/api/backup/report \
  -H "Content-Type: application/json" \
  -d '{"method":"scheduled","destination":"/var/backups/kubo","copy":"local","status":"success","size_bytes":12345}'</pre>
        <p><strong>A copy collected by another machine:</strong></p>
        <pre class="bg-gray-100 p-3 rounded text-xs overflow-x-auto">curl -X POST {{ url('/api/backup/report') }} \
  -H "Authorization: Bearer $BACKUP_REPORT_TOKEN" -H "Content-Type: application/json" \
  -d '{"method":"scheduled","destination":"backup server","copy":"offsite","status":"success","size_bytes":12345}'</pre>
        <p><strong>A backup that failed:</strong> the same call with <code>"status":"failed","error":"Disk full"</code>.</p>
        <p>The school is warned when there is no copy on the server for {{ \App\Support\BackupStatus::KINDS[\App\Models\BackupLog::LOCAL][1] }} days, or none away from the school for {{ \App\Support\BackupStatus::KINDS[\App\Models\BackupLog::OFFSITE][1] }} days.</p>
      </div>
    </details>
    @endif

    @if($managesBackups)
    {{-- Backup history --}}
    @if($recentLogs->isNotEmpty())
    <h3 class="text-sm font-semibold uppercase tracking-wider text-gray-500 mb-3">Recent backups</h3>
    <div class="overflow-x-auto border border-gray-200 rounded-lg shadow">
      <table class="min-w-full divide-y divide-gray-200">
        <thead class="bg-gray-50">
          <tr>
            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">When</th>
            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Method</th>
            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Copy</th>
            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Destination</th>
            <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase">Status</th>
            <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Size</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-200">
          @foreach($recentLogs as $log)
          <tr class="{{ $log->status === 'failed' ? 'bg-red-50' : '' }}">
            <td class="px-4 py-3 text-sm text-gray-900">
              {{ $log->created_at->format('d M Y H:i') }}
              <span class="text-xs text-gray-500 block">{{ $log->created_at->diffForHumans() }}</span>
            </td>
            <td class="px-4 py-3 text-sm text-gray-600">{{ ucfirst($log->method) }}</td>
            <td class="px-4 py-3 text-sm text-gray-600">{{ $log->copy === \App\Models\BackupLog::OFFSITE ? 'Away' : 'On the server' }}</td>
            <td class="px-4 py-3 text-sm text-gray-600">{{ ucfirst($log->destination) }}</td>
            <td class="px-4 py-3 text-center">
              @if($log->status === 'success')
              <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">OK</span>
              @else
              <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800" title="{{ $log->error }}">Failed</span>
              @endif
            </td>
            <td class="px-4 py-3 text-sm text-gray-600 text-right">{{ $log->humanSize() }}</td>
          </tr>
          @endforeach
        </tbody>
      </table>
    </div>
    @else
    <div class="p-8 text-center text-gray-500 border border-gray-200 rounded-md">
      No backup history yet.
    </div>
    @endif
    @endif

  </div>
</x-page>

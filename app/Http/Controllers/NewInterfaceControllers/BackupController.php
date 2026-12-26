<?php

namespace App\Http\Controllers\NewInterfaceControllers;

use App\Http\Controllers\Controller;
use App\Models\BackupLog;
use App\Models\School;
use App\Models\SchoolConfig;
use App\Operations\SchoolSettings;
use App\Support\BackupStatus;
use App\Support\DatabaseDump;
use App\Support\ServerStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Process;

class BackupController extends Controller
{
    /**
     * Backup status page: the copy on the server and the copy away from the
     * school, whom to call when one is late, and the recent backups. Seen by
     * the headmaster and admins; downloading stays with whoever manages backups.
     */
    public function index(Request $request)
    {
        abort_unless(BackupStatus::canSee($request->user()), 403);

        return view('pages.backup.index', [
            'copies' => BackupStatus::copies(),
            'contact' => BackupStatus::contact(),
            'server' => ServerStatus::lines(),
            // The headmaster sees the two copies and whom to call; the list, the
            // download and the IT notes are for whoever looks after the server.
            'managesBackups' => $managesBackups = $request->user()->can('manage backups'),
            'recentLogs' => $managesBackups ? BackupLog::latest()->latest('id')->take(20)->get() : collect(),
            'canSetContact' => $request->user()->can('manage settings') || $request->user()->can('manage backups'),
        ]);
    }

    /** Whom the school calls when backups are late. */
    public function updateContact(Request $request)
    {
        abort_unless($request->user()->can('manage settings') || $request->user()->can('manage backups'), 403);
        $validated = $request->validate(['contact' => 'nullable|string|max:200']);
        $school = School::first() ?? abort(409, 'No school is set up yet.');

        // The same operation as `kubo set <school> backup_contact`, so the page
        // leaves a receipt too.
        $contact = trim((string) ($validated['contact'] ?? ''));
        $settings = new SchoolSettings($school);
        $value = $contact === '' ? SchoolSettings::NONE : $contact;
        $user = $request->user();
        $settings->apply(SchoolConfig::BACKUP_CONTACT, $value, $settings->preview(SchoolConfig::BACKUP_CONTACT, $value)['digest'],
            "user:{$user->id} {$user->first_name} {$user->last_name}");

        return redirect()->route('backup.index')->with('success', $contact === '' ? 'Contact removed.' : 'Saved. This is who the school is told to call when backups are late.');
    }

    /**
     * Download a fresh database backup as .sql.gz
     */
    public function download()
    {
        $dbName = config('database.connections.mysql.database');
        $dbUser = config('database.connections.mysql.username');
        $dbPass = config('database.connections.mysql.password');
        $dbHost = config('database.connections.mysql.host');
        $dbPort = (string) (config('database.connections.mysql.port') ?: 3306);
        $dbSocket = config('database.connections.mysql.unix_socket');

        $filename = $dbName . '-' . now()->format('Y-m-d-His') . '.sql.gz';
        $tempPath = storage_path("app/{$filename}");

        // Build mysqldump command
        $passArg = $dbPass ? "-p" . escapeshellarg($dbPass) : '';
        $socketArg = $dbSocket ? "--socket=" . escapeshellarg($dbSocket) : '';
        $cmd = sprintf(
            'mysqldump --comments -u %s %s -h %s -P %s %s %s | gzip > %s 2>&1',
            escapeshellarg($dbUser),
            $passArg,
            escapeshellarg($dbHost),
            escapeshellarg($dbPort),
            $socketArg,
            escapeshellarg($dbName),
            escapeshellarg($tempPath)
        );

        // Through the Process facade (not exec) so tests can fake the dump.
        $result = Process::run($cmd);

        if (! $result->successful() || ! DatabaseDump::isComplete($tempPath)) {
            BackupLog::recordFailure('manual', 'download', trim($result->errorOutput().' '.$result->output()) ?: 'mysqldump did not finish', auth()->id(), BackupLog::OFFSITE);

            // Clean up
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }

            return back()->with('error', 'Backup failed: the copy is not complete. Check that MySQL is running and that the disk is not full, then try again.');
        }

        $size = filesize($tempPath);
        // The file leaves the server with whoever downloads it.
        BackupLog::recordSuccess('manual', 'download', $size, $filename, auth()->id(), BackupLog::OFFSITE);

        return response()->download($tempPath, $filename, [
            'Content-Type' => 'application/gzip',
        ])->deleteFileAfterSend(true);
    }

    /**
     * API endpoint for external backup tools to report status.
     * POST /api/backup/report with JSON body:
     * { "method": "scheduled", "destination": "usb", "copy": "offsite", "status": "success", "size_bytes": 12345 }
     *
     * "copy" is "local" (on this server) or "offsite" (it left the server);
     * without it a report counts as local.
     *
     * DevOps can call this from their backup scripts to keep KUBO informed.
     */
    public function report(Request $request)
    {
        $validated = $request->validate([
            'method' => 'required|string|in:scheduled,external,manual',
            'destination' => 'required|string',
            'copy' => 'nullable|string|in:'.implode(',', BackupLog::COPIES),
            'status' => 'required|string|in:success,failed',
            'size_bytes' => 'nullable|integer',
            'file_path' => 'nullable|string',
            'error' => 'nullable|string',
        ]);

        if ($validated['status'] === 'success') {
            BackupLog::recordSuccess(
                $validated['method'],
                $validated['destination'],
                $validated['size_bytes'] ?? null,
                $validated['file_path'] ?? null,
                null,
                $validated['copy'] ?? BackupLog::LOCAL,
            );
        } else {
            BackupLog::recordFailure(
                $validated['method'],
                $validated['destination'],
                $validated['error'] ?? 'Unknown error',
                null,
                $validated['copy'] ?? BackupLog::LOCAL,
            );
        }

        return response()->json(['ok' => true]);
    }
}

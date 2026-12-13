<?php

namespace App\Operations;

use App\Models\Grade;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\Schoolyear;
use App\Models\User;
use App\Support\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Class teachers from a list: one line per class, "grade, class, first name,
 * last name". A teacher without an account gets one, with the teacher role and
 * no way in yet: they choose their own PIN at school, on the screen of whoever
 * manages the accounts (Users, Set up sign-in). A teacher who already has an
 * account keeps it. Each becomes class teacher of their class. A class that
 * already has a class teacher is left as it is.
 *
 * Preview, then apply with the preview's digest; the apply leaves a receipt.
 * Staff names only: no pupil data passes through here.
 */
class ClassTeachers
{
    public const OPERATION = 'class.teachers';

    /** @return array<int, array{line:int, grade:string, class:string, first:string, last:string}> */
    public static function parse(string $csv): array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($csv)) as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cols = array_map('trim', str_getcsv($line));
            if ($i === 0 && preg_match('/^(grade|class)$/i', $cols[0] ?? '')) {
                continue;
            }
            $rows[] = ['line' => $i + 1, 'grade' => $cols[0] ?? '', 'class' => $cols[1] ?? '', 'first' => $cols[2] ?? '', 'last' => $cols[3] ?? ''];
        }

        return $rows;
    }

    public static function preview(string $csv): array
    {
        $year = Schoolyear::current() ?? Schoolyear::latest()
            ?? throw new RuntimeException('There is no school year yet.');
        $classes = Offering::where('schoolyear_id', $year->id)->with('grade')->get();
        $find = fn ($g, $c) => $classes->first(fn ($o) => strcasecmp($o->grade?->name ?? '', $g) === 0 && strcasecmp($o->name, $c) === 0);
        $staff = User::role(['teacher', 'headmaster', 'admin'])->where('archived', false)->get(['id', 'first_name', 'last_name']);

        $lines = [];
        $errors = [];
        $seenClass = [];
        foreach (self::parse($csv) as $r) {
            $offering = $find($r['grade'], $r['class']);
            $name = trim("{$r['first']} {$r['last']}");
            if ($r['first'] === '' || $r['last'] === '') {
                $errors[] = ['line' => $r['line'], 'note' => 'first and last name are both required'];
                continue;
            }
            if (! $offering) {
                $errors[] = ['line' => $r['line'], 'note' => "no class \"{$r['grade']} {$r['class']}\" in {$year->name}"];
                continue;
            }
            if (isset($seenClass[$offering->id])) {
                $errors[] = ['line' => $r['line'], 'note' => 'this class appears twice (line '.$seenClass[$offering->id].')'];
                continue;
            }
            $seenClass[$offering->id] = $r['line'];

            $matches = $staff->filter(fn ($u) => mb_strtolower($u->first_name) === mb_strtolower($r['first']) && mb_strtolower($u->last_name) === mb_strtolower($r['last']));
            if ($matches->count() > 1) {
                $errors[] = ['line' => $r['line'], 'note' => "more than one account is called {$name}"];
                continue;
            }
            $principal = DB::table('teacher_offering')->where('offering_id', $offering->id)->where('principal', true)->value('user_id');

            $lines[] = [
                'offering_id' => $offering->id,
                'class' => trim(($offering->grade?->name ?? '').' '.$offering->name),
                'first' => $r['first'],
                'last' => $r['last'],
                'user_id' => $matches->first()?->id,
                'action' => $principal ? 'keep' : ($matches->isEmpty() ? 'new' : 'assign'),
            ];
        }

        $effect = [
            'operation' => self::OPERATION,
            'server' => Server::name(),
            'year' => $year->name,
            'file_sha256' => hash('sha256', $csv),
            'lines' => $lines,
            'errors' => $errors,
        ];
        $effect['digest'] = hash('sha256', json_encode(array_diff_key($effect, ['digest' => 1]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $effect;
    }

    /** @return array{receipt: OperationReceipt, new: string[]} the names of the new accounts */
    public static function apply(string $csv, string $digest, ?string $actor = null, ?string $approval = null): array
    {
        $effect = self::preview($csv);
        if (! hash_equals($effect['digest'], $digest)) {
            throw new RuntimeException('The list or the classes are not what the preview showed (digest differs). Preview again.');
        }
        if ($effect['errors']) {
            throw new RuntimeException('The list has errors; nothing was changed. Fix the lines the preview names.');
        }

        $new = [];
        DB::transaction(function () use ($effect, &$new) {
            $made = [];
            foreach ($effect['lines'] as $l) {
                if ($l['action'] === 'keep') {
                    continue;
                }
                $key = mb_strtolower($l['first'].'|'.$l['last']);
                $userId = $l['user_id'] ?? $made[$key] ?? null;
                if (! $userId) {
                    // No password anyone knows: the teacher sets a PIN at school.
                    $user = User::create([
                        'first_name' => $l['first'],
                        'last_name' => $l['last'],
                        'password' => bcrypt(Str::random(40)),
                        'uses_pin' => true,
                        'sign_in_pending' => true,
                    ]);
                    $user->assignRole('teacher');
                    $userId = $made[$key] = $user->id;
                    $new[] = "{$l['first']} {$l['last']}";
                }
                DB::table('teacher_offering')->updateOrInsert(
                    ['offering_id' => $l['offering_id'], 'user_id' => $userId],
                    ['principal' => true],
                );
            }
        });

        $receipt = OperationReceipt::create([
            'operation' => self::OPERATION,
            'digest' => $effect['digest'],
            'effect' => $effect,
            'actor' => $actor,
            'approval' => $approval,
        ]);

        return ['receipt' => $receipt, 'new' => $new];
    }
}

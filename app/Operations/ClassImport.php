<?php

namespace App\Operations;

use App\Models\Enrollment;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\Profile;
use App\Models\Student;
use App\Models\User;
use App\Support\Server;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * Loading a class list into a class: parse, check every line, add. Shared by
 * the import screen and `kubo:import`, so both follow one rule.
 *
 * CSV: one pupil per line, "first name(s), last name [, gender [, birth date]]".
 * A header row is detected and skipped. Gender m/f and birth date are optional.
 *
 * The effect, its digest and the receipt carry counts and line numbers only,
 * never names: what leaves the machine through a command or a log stays free
 * of pupil data.
 */
class ClassImport
{
    public const OPERATION = 'class.import';

    /** @return array<int, array{line:int,first:string,last:string,gender:?string,birth:?string,status:string,note:string}> */
    public static function parse(string $csv): array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($csv)) as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cols = array_map('trim', str_getcsv($line));

            // Header row: skip when the first cells look like column names.
            if ($i === 0 && preg_match('/first|name|voornaam/i', $cols[0] ?? '')) {
                continue;
            }

            $rows[] = [
                'line' => $i + 1,
                'first' => $cols[0] ?? '',
                'last' => $cols[1] ?? '',
                'gender' => isset($cols[2]) && $cols[2] !== '' ? strtolower(substr($cols[2], 0, 1)) : null,
                'birth' => isset($cols[3]) && $cols[3] !== '' ? $cols[3] : null,
                'status' => 'pending',
                'note' => '',
            ];
        }

        return $rows;
    }

    /** Mark every row ok / skip (already in the class) / error, with a note. */
    public static function check(array $rows, ?int $offeringId): array
    {
        $enrolledNames = $offeringId
            ? Enrollment::where('offering_id', $offeringId)
                ->join('users', 'users.id', '=', 'enrollments.user_id')
                ->get(['users.first_name', 'users.last_name'])
                ->map(fn ($u) => mb_strtolower($u->first_name.'|'.$u->last_name))
                ->flip()
            : collect();

        $seen = [];
        foreach ($rows as $k => $row) {
            $key = mb_strtolower($row['first'].'|'.$row['last']);
            [$status, $note] = ['ok', 'will be added'];

            if ($row['first'] === '' || $row['last'] === '') {
                [$status, $note] = ['error', 'first and last name are both required'];
            } elseif ($row['gender'] !== null && ! in_array($row['gender'], ['m', 'f'], true)) {
                [$status, $note] = ['error', 'gender must be m or f (or left empty)'];
            } elseif ($row['birth'] !== null && ! strtotime($row['birth'])) {
                [$status, $note] = ['error', 'birth date not understood — use YYYY-MM-DD'];
            } elseif (isset($seen[$key])) {
                [$status, $note] = ['error', 'appears twice in this file (line '.$seen[$key].')'];
            } elseif (isset($enrolledNames[$key])) {
                [$status, $note] = ['skip', 'already enrolled in this class — will be skipped'];
            }

            $seen[$key] = $seen[$key] ?? $row['line'];
            $rows[$k]['status'] = $status;
            $rows[$k]['note'] = $note;
        }

        return $rows;
    }

    /** What importing $csv into $offering would do: counts and problem lines, no names. */
    public static function preview(string $csv, Offering $offering): array
    {
        $rows = self::check(self::parse($csv), $offering->id);
        $ok = array_values(array_filter($rows, fn ($r) => $r['status'] === 'ok'));

        $effect = [
            'operation' => self::OPERATION,
            'server' => Server::name(),
            'offering_id' => $offering->id,
            'class' => trim(($offering->grade?->name ?? '').' '.$offering->name),
            'file_sha256' => hash('sha256', $csv),
            'add' => count($ok),
            'boys' => count(array_filter($ok, fn ($r) => $r['gender'] === 'm')),
            'girls' => count(array_filter($ok, fn ($r) => $r['gender'] === 'f')),
            'skip' => count(array_filter($rows, fn ($r) => $r['status'] === 'skip')),
            'errors' => array_values(array_map(
                fn ($r) => ['line' => $r['line'], 'note' => $r['note']],
                array_filter($rows, fn ($r) => $r['status'] === 'error'),
            )),
            'in_class_before' => Enrollment::where('offering_id', $offering->id)->count(),
        ];
        $effect['digest'] = hash('sha256', json_encode(array_diff_key($effect, ['digest' => 1]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $effect;
    }

    /** Import exactly the previewed file into the class; errors block it all. */
    public static function apply(string $csv, Offering $offering, string $digest, ?string $actor = null, ?string $approval = null): OperationReceipt
    {
        $effect = self::preview($csv, $offering);
        if (! hash_equals($effect['digest'], $digest)) {
            throw new RuntimeException('The file or the class is not what the preview showed (digest differs). Preview again.');
        }
        if ($effect['errors']) {
            throw new RuntimeException('The file has errors; nothing was imported. Fix the lines the preview names.');
        }

        $rows = self::check(self::parse($csv), $offering->id);
        self::add($offering, array_filter($rows, fn ($r) => $r['status'] === 'ok'));

        return OperationReceipt::create([
            'operation' => self::OPERATION,
            'digest' => $effect['digest'],
            'effect' => $effect,
            'actor' => $actor,
            'approval' => $approval,
        ]);
    }

    /** Create the pupils and enrol them, in one transaction. */
    public static function add(Offering $offering, array $toAdd): int
    {
        if (! $toAdd) {
            return 0;
        }

        // A whole class at once must also finish on a Raspberry Pi: one shared
        // random hash instead of a bcrypt per pupil (they sign in via the name
        // picker, never with a password), the role fetched once, and no PHP time
        // limit while the transaction runs.
        set_time_limit(0);
        $sharedHash = bcrypt(str()->random(24));
        $studentRole = Role::findByName('student');

        DB::transaction(function () use ($offering, $toAdd, $sharedHash, $studentRole) {
            foreach ($toAdd as $row) {
                $student = Student::create([
                    'first_name' => $row['first'],
                    'last_name' => $row['last'],
                    'password' => $sharedHash,
                    'archived' => false,
                ]);
                // Assign the role via the User morph: Student is an STI alias of
                // users, and spatie stores the model class in the pivot — the
                // login check (User::hasRole) would miss a Student-typed row.
                User::query()->find($student->id)->assignRole($studentRole);
                if ($row['gender'] || $row['birth']) {
                    Profile::create([
                        'user_id' => $student->id,
                        'gender' => $row['gender'],
                        'birth_date' => $row['birth'] ? date('Y-m-d', strtotime($row['birth'])) : null,
                    ]);
                }
                Enrollment::create(['user_id' => $student->id, 'offering_id' => $offering->id]);
            }
        });

        return count($toAdd);
    }
}

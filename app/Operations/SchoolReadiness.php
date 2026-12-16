<?php

namespace App\Operations;

use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What a school still lacks before KUBO can do its work there: checked from
 * the data (a running school year, class teachers, pupils, subjects, teacher
 * accounts, first passwords, pupil details) plus the gaps someone wrote down
 * (the "unknown" part of a school file, or `kubo:readiness --open`), until
 * they are confirmed.
 *
 * Read-only, apart from opening and confirming a gap, which leave receipts.
 * Counts and class names only, never a pupil's name.
 */
class SchoolReadiness
{
    public const OPEN = 'readiness.open';

    public const CONFIRM = 'readiness.confirm';

    /** @return array<int, array{key:string, ok:bool, says:string, todo:string}> */
    public static function check(): array
    {
        if (! School::query()->exists()) {
            return [self::item('school', false, 'No school is set up yet.', 'Run the setup (kubo setup, or the wizard).')];
        }

        $items = [];
        $year = Schoolyear::current();
        $latest = Schoolyear::latest();
        $items[] = $year
            ? self::item('year', true, "School year {$year->name} runs today ({$year->start} to {$year->end}).")
            : self::item('year', false, $latest ? "No school year runs today; the latest, {$latest->name}, ends {$latest->end}." : 'There is no school year.', 'Add the school year under Settings.');
        $year = $year ?? $latest;

        if ($year) {
            $termCount = DB::table('terms')->where('schoolyear_id', $year->id)->count();
            $items[] = self::item('terms', $termCount > 0, $termCount ? "{$termCount} terms in {$year->name}." : "{$year->name} has no terms.", 'Add the terms under Settings.');

            $classes = Offering::where('schoolyear_id', $year->id)->with('grade')->get()
                ->sortBy(fn ($o) => Grade::sortKey($o->grade?->name).'-'.$o->name)->values();
            $name = fn ($o) => trim(($o->grade?->name ?? '').' '.$o->name);
            $n = $classes->count();
            $items[] = self::item('classes', $n > 0, $n ? "{$n} classes in {$year->name}." : "{$year->name} has no classes.", 'Add the classes under Classes.');

            if ($n) {
                $ids = $classes->pluck('id');
                $withTeacher = DB::table('teacher_offering')->whereIn('offering_id', $ids)->where('principal', true)->pluck('offering_id')->flip();
                $withPupils = Enrollment::whereIn('offering_id', $ids)->distinct()->pluck('offering_id')->flip();
                $withSubjects = DB::table('subject_term_offering')->whereIn('offering_id', $ids)->distinct()->pluck('offering_id')->flip();

                // A grade whose marks are kept outside KUBO needs no subjects here.
                $graded = $classes->filter(fn ($o) => $o->grade?->marks_in_kubo !== false)->values();
                $outside = $classes->count() - $graded->count();

                foreach ([
                    ['class-teachers', $withTeacher, $classes, 'Every class has a class teacher.', 'have no class teacher', 'Assign one per class under Classes.'],
                    ['pupils', $withPupils, $classes, 'Every class has pupils.', 'have no pupils', 'Import the class lists (kubo import, or Students > Import).'],
                    ['subjects', $withSubjects, $graded, $outside ? 'Every class with marks in KUBO has subjects ('.($outside === 1 ? '1 class keeps its' : "{$outside} classes keep their").' marks outside KUBO).' : 'Every class has subjects.', 'have no subjects', 'Add the subjects to those classes under Classes, or, for a grade graded outside KUBO, turn off Marks in KUBO under Settings.'],
                ] as [$key, $has, $these, $fine, $lacks, $todo]) {
                    $missing = $these->reject(fn ($o) => isset($has[$o->id]));
                    $items[] = $missing->isEmpty()
                        ? self::item($key, true, $fine)
                        : self::item($key, false, self::count($missing->count(), $these->count())." {$lacks}: ".$missing->map($name)->implode(', ').'.', $todo);
                }

                $pupils = Enrollment::whereIn('offering_id', $ids)->distinct()->pluck('user_id');
                if ($pupils->isNotEmpty()) {
                    // An empty sex counts as none: the pupil page saves '' when it is left open.
                    $noSex = $pupils->count() - DB::table('profiles')->whereIn('user_id', $pupils)->whereNotNull('gender')->where('gender', '!=', '')->distinct()->count('user_id');
                    $noBirth = $pupils->count() - DB::table('profiles')->whereIn('user_id', $pupils)->whereNotNull('birth_date')->distinct()->count('user_id');
                    $lacks = array_filter([
                        $noSex ? ($noSex === 1 ? '1 has no sex' : "{$noSex} have no sex") : null,
                        $noBirth ? ($noBirth === 1 ? '1 has no birth date' : "{$noBirth} have no birth date") : null,
                    ]);
                    $items[] = $lacks
                        ? self::item('pupil-details', false, ($pupils->count() === 1 ? 'Of 1 pupil, ' : "Of {$pupils->count()} pupils, ").implode(' and ', $lacks).' recorded.', 'On the Pupils page, Details missing lists them; open each and choose Edit details. The boy and girl figures and ages need them.')
                        : self::item('pupil-details', true, "All {$pupils->count()} pupils have sex and birth date.");
                }
            }
        }

        $teachers = User::role('teacher')->where('archived', false)->count();
        $items[] = self::item('teachers', $teachers > 0, $teachers ? "{$teachers} teacher accounts." : 'No teacher accounts yet.', 'Add the teachers under Users, then assign them to their classes.');

        $pending = User::where('sign_in_pending', true)->where('archived', false)->count();
        $items[] = $pending
            ? self::item('sign-in', false, $pending === 1 ? '1 staff account cannot sign in yet: no PIN chosen.' : "{$pending} staff accounts cannot sign in yet: no PIN chosen.", 'With each of them at school, under Users, Set up sign-in; they type their own PIN.')
            : self::item('sign-in', true, 'Every staff account has a way to sign in.');
        $locked = User::whereNotNull('locked_at')->where('archived', false)->count();
        if ($locked) {
            $items[] = self::item('locked', false, $locked === 1 ? '1 account is locked after too many wrong tries.' : "{$locked} accounts are locked after too many wrong tries.", 'Set a new PIN with them under Users.');
        }

        $firstPasswords = User::role(['admin', 'headmaster'])->where('must_change_password', true)->count();
        $items[] = $firstPasswords
            ? self::item('first-passwords', false, $firstPasswords === 1 ? '1 admin or head teacher account still has its first password.' : "{$firstPasswords} admin or head teacher accounts still have their first password.", 'Sign in and choose a new one.')
            : self::item('first-passwords', true, 'No admin or head teacher account is on a first password.');

        foreach (self::openGaps() as $key => $note) {
            $items[] = self::item($key, false, "{$key}: {$note}", "When it is settled: --confirm={$key}");
        }

        return $items;
    }

    /** Gaps written down and not yet confirmed: key => note. Later receipts win. */
    public static function openGaps(): array
    {
        $gaps = [];
        $receipts = OperationReceipt::whereIn('operation', [SchoolInstall::OPERATION, self::OPEN, self::CONFIRM])->orderBy('id')->get();
        foreach ($receipts as $r) {
            if ($r->operation === SchoolInstall::OPERATION) {
                foreach ($r->effect['unknown'] ?? [] as $key => $note) {
                    $gaps[$key] = $note;
                }
            } elseif ($r->operation === self::OPEN) {
                $gaps[$r->effect['key']] = $r->effect['note'];
            } else {
                unset($gaps[$r->effect['key']]);
            }
        }

        return $gaps;
    }

    /** Write down something not known yet. */
    public static function open(string $key, string $note, ?string $actor = null): OperationReceipt
    {
        self::validKey($key);
        if (trim($note) === '') {
            throw new InvalidArgumentException('Say what is not known yet (--note).');
        }

        return self::receipt(self::OPEN, ['key' => $key, 'note' => trim($note)], $actor);
    }

    /** Mark a written-down gap as settled. */
    public static function confirm(string $key, ?string $actor = null): OperationReceipt
    {
        if (! array_key_exists($key, self::openGaps())) {
            throw new InvalidArgumentException("'{$key}' is not an open gap. Open: ".(implode(', ', array_keys(self::openGaps())) ?: 'none').'.');
        }

        return self::receipt(self::CONFIRM, ['key' => $key], $actor);
    }

    public static function validKey(string $key): void
    {
        if (! preg_match('/^[a-z0-9][a-z0-9.\-]{0,63}$/', $key)) {
            throw new InvalidArgumentException("A gap's key is lower case letters, digits, dots and dashes, like year.dates.");
        }
    }

    private static function receipt(string $operation, array $effect, ?string $actor): OperationReceipt
    {
        $effect = ['operation' => $operation] + $effect;

        return OperationReceipt::create([
            'operation' => $operation,
            'digest' => hash('sha256', json_encode($effect, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            'effect' => $effect,
            'actor' => $actor,
        ]);
    }

    private static function item(string $key, bool $ok, string $says, string $todo = ''): array
    {
        return ['key' => $key, 'ok' => $ok, 'says' => $says, 'todo' => $ok ? '' : $todo];
    }

    private static function count(int $k, int $of): string
    {
        return "{$k} of {$of} classes";
    }
}

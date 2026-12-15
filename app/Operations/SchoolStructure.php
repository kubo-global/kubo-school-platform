<?php

namespace App\Operations;

use App\Models\Grade;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\Period;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use App\Modules\Registry;
use App\Support\Server;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The shape of a running school as one file: its grades, subjects, the classes of
 * this school year (or another, by name) with their subjects and teachers, the
 * terms, the periods of the day and the modules. The same rules as Settings, for an agent or a script.
 *
 *   export()                   the shape now, as the file would hold it
 *   preview($file)             every change in words, and a digest; writes nothing
 *   apply($file, $digest, …)   exactly that preview, with a receipt
 *
 * A section the file leaves out stays as it is. A section it has is the whole of
 * it: a class missing from "classes" is removed, so the export is the place to
 * start. Removing is refused where Settings refuses it, and wherever it would take
 * marks, pupils or plans with it. Names, never ids: a teacher is "First Last", or
 * "First Last #12" when two staff share a name.
 */
class SchoolStructure
{
    public const OPERATION = 'school.structure';

    public const SECTIONS = ['grades', 'subjects', 'classes', 'terms', 'periods', 'modules'];

    /** Who can teach a class, as kubo:teachers counts them. */
    private const STAFF = ['teacher', 'headmaster', 'admin', 'assistant_coordinator'];

    private Schoolyear $year;

    private ?School $school;

    /** id => "First Last" (with "#id" where two staff share a name). */
    private array $staffNames = [];

    /** id => "First Last #id" for archived staff, who can still be on a class. */
    private array $archivedNames = [];

    /** @param  ?string  $year  a school year by name; the running one when null */
    public function __construct(?string $year = null)
    {
        $this->school = School::first() ?? throw new RuntimeException('There is no school yet. Install KUBO first.');
        $this->year = $year !== null
            ? (Schoolyear::where('name', $year)->first() ?? throw new InvalidArgumentException("No school year {$year}; the years are ".Schoolyear::orderBy('start')->pluck('name')->implode(', ').'.'))
            : (Schoolyear::current() ?? Schoolyear::latest() ?? throw new RuntimeException('There is no school year yet.'));

        $staff = User::role(self::STAFF)->get(['id', 'first_name', 'last_name', 'archived']);
        $active = $staff->where('archived', false);
        $counts = $active->countBy(fn ($u) => mb_strtolower(trim("{$u->first_name} {$u->last_name}")));
        foreach ($staff as $u) {
            $name = trim("{$u->first_name} {$u->last_name}");
            if ($u->archived) {
                // Still on a class, perhaps: always by id, so a name alone never picks them.
                $this->archivedNames[$u->id] = "{$name} #{$u->id}";
            } else {
                $this->staffNames[$u->id] = $counts[mb_strtolower($name)] > 1 ? "{$name} #{$u->id}" : $name;
            }
        }
    }

    // ---- The shape now --------------------------------------------------------------

    public function export(): array
    {
        $subjectNames = Subject::pluck('name', 'id');

        $classes = [];
        foreach ($this->offerings() as $o) {
            $subjects = DB::table('subject_term_offering')->where('offering_id', $o->id)
                ->select('subject_id', DB::raw('MAX(counts_toward_total) as counts'))->groupBy('subject_id')->get()
                ->map(fn ($r) => ['name' => $subjectNames[$r->subject_id] ?? "#{$r->subject_id}", 'counts' => $r->counts === null ? null : (bool) $r->counts])
                ->sortBy('name')->values()->all();
            $teachers = DB::table('teacher_offering')->where('offering_id', $o->id)->orderBy('user_id')->get()
                ->map(fn ($r) => ['name' => $this->staffName($r->user_id), 'principal' => (bool) $r->principal])->all();
            $bySubject = [];
            foreach (DB::table('teacher_assignments')->where('offering_id', $o->id)->whereNotNull('subject_id')->orderBy('user_id')->get() as $r) {
                $bySubject[$subjectNames[$r->subject_id] ?? "#{$r->subject_id}"][] = $this->staffName($r->user_id);
            }
            ksort($bySubject);
            // A class without a name has null or "" (the rollover screen's); both export as null.
            $classes[] = ['grade' => $o->grade->name, 'name' => $o->name === '' ? null : $o->name, 'subjects' => $subjects, 'teachers' => $teachers, 'subject_teachers' => (object) $bySubject];
        }

        $modules = [];
        foreach (Registry::definitions() as $slug => $def) {
            if (! ($def['always_on'] ?? false)) {
                $modules[$slug] = Registry::enabled($slug);
            }
        }

        return [
            'year' => $this->year->name,
            'grades' => Grade::orderBy('id')->get()->map(fn ($g) => ['name' => $g->name, 'color' => $g->color, 'pupil_login' => (bool) $g->student_login_enabled])->all(),
            'subjects' => Subject::orderBy('name')->get()->map(fn ($s) => ['name' => $s->name, 'counts' => (bool) ($s->getAttributes()['counts_toward_total'] ?? true)])->all(),
            'classes' => $classes,
            'terms' => $this->terms()->map(fn ($t) => ['name' => $t->name, 'start' => $t->start->format('Y-m-d'), 'end' => $t->end->format('Y-m-d'), 'locked' => $t->locked_at !== null])->all(),
            'periods' => Period::ordered($this->school->id)->get()->map(fn ($p) => ['label' => $p->label, 'start' => $p->start_time ? substr($p->start_time, 0, 5) : null, 'end' => $p->end_time ? substr($p->end_time, 0, 5) : null, 'break' => (bool) $p->is_break])->all(),
            'modules' => (object) $modules,
        ];
    }

    // ---- Preview --------------------------------------------------------------------

    /**
     * @return array{year: string, changes: list<string>, digest: string}
     */
    public function preview(array $file): array
    {
        $now = json_decode(json_encode($this->export()), true);
        $want = $this->normalise($file, $now);
        $changes = [];

        if (isset($want['grades'])) {
            $changes = array_merge($changes, $this->gradeChanges($now['grades'], $want['grades'], $want['classes'] ?? $now['classes']));
        }
        if (isset($want['subjects'])) {
            $changes = array_merge($changes, $this->subjectChanges($now['subjects'], $want['subjects'], $want['classes'] ?? $now['classes']));
        }
        if (isset($want['classes'])) {
            $changes = array_merge($changes, $this->classChanges($now['classes'], $want['classes'], $want['subjects'] ?? $now['subjects'], $want['grades'] ?? $now['grades']));
        }
        if (isset($want['terms'])) {
            $changes = array_merge($changes, $this->termChanges($now['terms'], $want['terms']));
        }
        if (isset($want['periods'])) {
            $changes = array_merge($changes, $this->periodChanges($now['periods'], $want['periods']));
        }
        if (isset($want['modules'])) {
            foreach ($want['modules'] as $slug => $on) {
                if (($now['modules'][$slug] ?? null) !== $on) {
                    $changes[] = 'Module '.$slug.': '.($on ? 'on' : 'off');
                }
            }
        }

        return [
            'year' => $this->year->name,
            'changes' => $changes,
            'digest' => hash('sha256', json_encode([self::OPERATION, Server::name(), $this->year->id, $now, $want])),
        ];
    }

    /** The file checked and with its defaults filled in; only the sections it has. */
    private function normalise(array $file, array $now): array
    {
        if ($unknown = array_diff(array_keys($file), [...self::SECTIONS, 'year'])) {
            throw new InvalidArgumentException('Not a part of the structure: '.implode(', ', $unknown).'. The parts are '.implode(', ', self::SECTIONS).'.');
        }
        if (isset($file['year']) && $file['year'] !== $this->year->name) {
            throw new InvalidArgumentException("The file is for {$file['year']}; this school year is {$this->year->name}. Export again.");
        }
        $want = [];
        $list = function (string $section) use ($file): array {
            if (! is_array($file[$section]) || ! array_is_list($file[$section])) {
                throw new InvalidArgumentException("\"{$section}\" is a list.");
            }

            return $file[$section];
        };
        $text = function ($v, string $what, int $max = 100): string {
            if (! is_string($v) || trim($v) === '' || mb_strlen(trim($v)) > $max) {
                throw new InvalidArgumentException("{$what} needs a name of at most {$max} characters.");
            }

            return trim($v);
        };
        $unique = function (array $names, string $what): void {
            $seen = array_count_values(array_map('mb_strtolower', $names));
            if ($twice = array_keys(array_filter($seen, fn ($n) => $n > 1))) {
                throw new InvalidArgumentException("{$what} named twice: ".implode(', ', $twice).'.');
            }
        };

        if (array_key_exists('grades', $file)) {
            $want['grades'] = array_map(function ($g) use ($text) {
                $color = $g['color'] ?? null;
                if ($color !== null && ! isset(Grade::COLORS[$color])) {
                    throw new InvalidArgumentException("Not a grade colour: {$color}. The colours are ".implode(', ', array_keys(Grade::COLORS)).'.');
                }

                return ['name' => $text($g['name'] ?? null, 'A grade'), 'color' => $color, 'pupil_login' => (bool) ($g['pupil_login'] ?? true)];
            }, $list('grades'));
            $unique(array_column($want['grades'], 'name'), 'A grade is');
        }

        if (array_key_exists('subjects', $file)) {
            $want['subjects'] = array_map(fn ($s) => ['name' => $text($s['name'] ?? null, 'A subject'), 'counts' => (bool) ($s['counts'] ?? true)], $list('subjects'));
            $unique(array_column($want['subjects'], 'name'), 'A subject is');
        }

        if (array_key_exists('classes', $file)) {
            $want['classes'] = array_map(function ($c) use ($text, $unique) {
                $grade = $text($c['grade'] ?? null, 'A class');
                $name = isset($c['name']) && $c['name'] !== '' ? $text($c['name'], "A class of {$grade}", 50) : null;
                $subjects = array_map(fn ($s) => ['name' => $text(is_array($s) ? ($s['name'] ?? null) : $s, 'A subject of a class'), 'counts' => is_array($s) && isset($s['counts']) ? (bool) $s['counts'] : null], (array) ($c['subjects'] ?? []));
                $unique(array_column($subjects, 'name'), "In {$grade} {$name}, a subject is");
                $teachers = array_map(fn ($t) => ['name' => $this->staffName($this->staffId(is_array($t) ? ($t['name'] ?? '') : $t)), 'principal' => is_array($t) && ! empty($t['principal'])], (array) ($c['teachers'] ?? []));
                $unique(array_column($teachers, 'name'), "In {$grade} {$name}, a teacher is");
                if (count(array_filter(array_column($teachers, 'principal'))) > 1) {
                    throw new InvalidArgumentException("{$grade} {$name} has more than one principal teacher.");
                }
                $bySubject = [];
                foreach ((array) ($c['subject_teachers'] ?? []) as $subject => $names) {
                    if (! in_array(mb_strtolower($subject), array_map('mb_strtolower', array_column($subjects, 'name')), true)) {
                        throw new InvalidArgumentException("{$grade} {$name} has a teacher for {$subject}, but not the subject.");
                    }
                    $bySubject[$subject] = array_map(fn ($n) => $this->staffName($this->staffId($n)), (array) $names);
                }
                ksort($bySubject);
                usort($subjects, fn ($a, $b) => strcmp($a['name'], $b['name']));
                $was = array_key_exists('was', $c) ? (in_array($c['was'], [null, ''], true) ? null : $text($c['was'], "The old name of {$grade} {$name}", 50)) : false;

                return ['grade' => $grade, 'name' => $name, 'subjects' => $subjects, 'teachers' => $teachers, 'subject_teachers' => $bySubject] + ($was !== false ? ['was' => $was] : []);
            }, $list('classes'));
            $unique(array_map(fn ($c) => $c['grade'].' / '.$c['name'], $want['classes']), 'A class is');
        }

        if (array_key_exists('terms', $file)) {
            $want['terms'] = array_map(function ($t) use ($text) {
                foreach (['start', 'end'] as $k) {
                    if (! is_string($t[$k] ?? null) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $t[$k]) || strtotime($t[$k]) === false) {
                        throw new InvalidArgumentException("A term needs a {$k} date as YYYY-MM-DD.");
                    }
                }
                if ($t['start'] >= $t['end']) {
                    throw new InvalidArgumentException("{$t['name']} ends before it starts.");
                }

                return ['name' => $text($t['name'] ?? null, 'A term'), 'start' => $t['start'], 'end' => $t['end'], 'locked' => (bool) ($t['locked'] ?? false)];
            }, $list('terms'));
            if (array_column($want['terms'], 'name') !== array_column($now['terms'], 'name')) {
                throw new InvalidArgumentException('The terms are '.implode(', ', array_column($now['terms'], 'name')).': their dates and locks can change here, not which terms there are (that is the rollover).');
            }
        }

        if (array_key_exists('periods', $file)) {
            $want['periods'] = array_map(function ($p) use ($text) {
                foreach (['start', 'end'] as $k) {
                    if (isset($p[$k]) && $p[$k] !== null && ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $p[$k])) {
                        throw new InvalidArgumentException("A period's {$k} is a time as HH:MM.");
                    }
                }

                return ['label' => $text($p['label'] ?? null, 'A period', 60), 'start' => $p['start'] ?? null, 'end' => $p['end'] ?? null, 'break' => (bool) ($p['break'] ?? false)];
            }, $list('periods'));
            $unique(array_column($want['periods'], 'label'), 'A period is');
        }

        if (array_key_exists('modules', $file)) {
            if (! is_array($file['modules']) || array_is_list($file['modules']) && $file['modules'] !== []) {
                throw new InvalidArgumentException('"modules" is a map of module to true or false.');
            }
            $defs = Registry::definitions();
            $want['modules'] = [];
            foreach ($file['modules'] as $slug => $on) {
                if (! isset($defs[$slug])) {
                    throw new InvalidArgumentException("No module {$slug}. The modules are ".implode(', ', array_keys($now['modules'])).'.');
                }
                if ($defs[$slug]['always_on'] ?? false) {
                    if (! $on) {
                        throw new InvalidArgumentException("{$slug} is always on.");
                    }

                    continue;
                }
                $want['modules'][$slug] = (bool) $on;
            }
        }

        return $want;
    }

    // ---- What changes, section by section ----------------------------------------------

    private function gradeChanges(array $now, array $want, array $classes): array
    {
        $out = [];
        $have = $this->byName($now, 'name');
        foreach ($want as $g) {
            $old = $have[mb_strtolower($g['name'])] ?? null;
            if (! $old) {
                $out[] = "Add grade {$g['name']}";

                continue;
            }
            if ($old['color'] !== $g['color']) {
                $out[] = "{$g['name']}: colour ".($old['color'] ?? 'automatic').' to '.($g['color'] ?? 'automatic');
            }
            if ($old['pupil_login'] !== $g['pupil_login']) {
                $out[] = "{$g['name']}: pupils ".($g['pupil_login'] ? 'can log in' : 'hidden from the pupil login');
            }
        }
        $keep = $this->byName($want, 'name');
        foreach ($now as $g) {
            if (! isset($keep[mb_strtolower($g['name'])])) {
                $grade = Grade::where('name', $g['name'])->first();
                if (Offering::where('grade_id', $grade->id)->exists() || collect($classes)->contains(fn ($c) => mb_strtolower($c['grade']) === mb_strtolower($g['name']))) {
                    throw new InvalidArgumentException("Grade {$g['name']} has classes (this year or an earlier one), so it stays.");
                }
                $out[] = "Remove grade {$g['name']}";
            }
        }

        return $out;
    }

    private function subjectChanges(array $now, array $want, array $classes): array
    {
        $out = [];
        $have = $this->byName($now, 'name');
        foreach ($want as $s) {
            $old = $have[mb_strtolower($s['name'])] ?? null;
            if (! $old) {
                $out[] = "Add subject {$s['name']}".($s['counts'] ? '' : ' (graded, not added to the total)');
            } elseif ($old['counts'] !== $s['counts']) {
                $out[] = "Subject {$s['name']}: ".($s['counts'] ? 'mark added to the total' : 'graded, not added to the total');
            }
        }
        $keep = $this->byName($want, 'name');
        foreach ($now as $s) {
            if (isset($keep[mb_strtolower($s['name'])])) {
                continue;
            }
            $id = Subject::where('name', $s['name'])->value('id');
            $used = collect(['assessments' => 'marks', 'lesson_plans' => 'lesson plans', 'topics' => 'topics', 'nat_configs' => 'a NAT set-up'])
                ->filter(fn ($what, $table) => DB::table($table)->where('subject_id', $id)->exists());
            if ($used->isNotEmpty() || DB::table('subject_term_offering')->where('subject_id', $id)->whereNotIn('offering_id', $this->offerings()->pluck('id'))->exists()) {
                throw new InvalidArgumentException("Subject {$s['name']} has ".($used->isNotEmpty() ? $used->join(', ', ' and ') : 'classes in an earlier year').', so it stays.');
            }
            if (collect($classes)->contains(fn ($c) => in_array(mb_strtolower($s['name']), array_map('mb_strtolower', array_column($c['subjects'], 'name')), true))) {
                throw new InvalidArgumentException("Subject {$s['name']} is still in a class in the file, so it stays.");
            }
            $out[] = "Remove subject {$s['name']}";
        }

        return $out;
    }

    private function classChanges(array $now, array $want, array $subjects, array $grades): array
    {
        $out = [];
        $key = fn ($grade, $name) => mb_strtolower($grade.'/'.($name ?? ''));
        $have = [];
        foreach ($now as $c) {
            $have[$key($c['grade'], $c['name'])] = $c;
        }
        $gradeNames = array_map('mb_strtolower', array_column($grades, 'name'));
        $subjectNames = array_map('mb_strtolower', array_column($subjects, 'name'));
        $matched = [];

        foreach ($want as $c) {
            $label = $c['name'] ? "{$c['grade']} - {$c['name']}" : $c['grade'];
            if (! in_array(mb_strtolower($c['grade']), $gradeNames, true)) {
                throw new InvalidArgumentException("{$label}: there is no grade {$c['grade']}.");
            }
            foreach ($c['subjects'] as $s) {
                if (! in_array(mb_strtolower($s['name']), $subjectNames, true)) {
                    throw new InvalidArgumentException("{$label}: there is no subject {$s['name']}. Add it under \"subjects\".");
                }
            }
            $from = array_key_exists('was', $c) ? $key($c['grade'], $c['was']) : $key($c['grade'], $c['name']);
            $old = $have[$from] ?? null;
            if (array_key_exists('was', $c) && ! $old) {
                throw new InvalidArgumentException("{$label}: there is no class ".($c['was'] ?? 'without a name')." in {$c['grade']} to rename.");
            }
            if (! $old) {
                $out[] = "Add class {$label}";
                $old = ['subjects' => [], 'teachers' => [], 'subject_teachers' => []];
            } else {
                $matched[$from] = true;
                if ($old['name'] !== $c['name']) {
                    $out[] = "Rename class {$c['grade']} ".($old['name'] ?? '(no name)')." to {$label}";
                }
            }

            $before = $this->byName($old['subjects'], 'name');
            foreach ($c['subjects'] as $s) {
                $o = $before[mb_strtolower($s['name'])] ?? null;
                if (! $o) {
                    $out[] = "{$label}: add {$s['name']}";
                } elseif ($o['counts'] !== $s['counts']) {
                    $out[] = "{$label}: {$s['name']} ".match ($s['counts']) { true => 'added to the total', false => 'graded, not added to the total', null => 'as the subject says' };
                }
            }
            $after = $this->byName($c['subjects'], 'name');
            foreach ($old['subjects'] as $s) {
                if (! isset($after[mb_strtolower($s['name'])])) {
                    $id = Subject::where('name', $s['name'])->value('id');
                    $offering = $this->offering($c['grade'], $old['name'] ?? null);
                    if ($offering && DB::table('assessments')->where('offering_id', $offering->id)->where('subject_id', $id)->exists()) {
                        throw new InvalidArgumentException("{$label}: {$s['name']} has marks in this class, so it stays.");
                    }
                    $out[] = "{$label}: remove {$s['name']}";
                }
            }

            $tBefore = $this->byName($old['teachers'], 'name');
            foreach ($c['teachers'] as $t) {
                $o = $tBefore[mb_strtolower($t['name'])] ?? null;
                if (! $o) {
                    $out[] = "{$label}: teacher {$t['name']}".($t['principal'] ? ', principal' : '');
                } elseif ($o['principal'] !== $t['principal']) {
                    $out[] = "{$label}: {$t['name']} ".($t['principal'] ? 'becomes' : 'is no longer').' the principal teacher';
                }
            }
            $tAfter = $this->byName($c['teachers'], 'name');
            foreach ($old['teachers'] as $t) {
                if (! isset($tAfter[mb_strtolower($t['name'])])) {
                    $out[] = "{$label}: {$t['name']} no longer teaches the class";
                }
            }

            $oldBy = (array) $old['subject_teachers'];
            foreach (array_unique([...array_keys($oldBy), ...array_keys($c['subject_teachers'])]) as $subject) {
                $a = $oldBy[$subject] ?? [];
                $b = $c['subject_teachers'][$subject] ?? [];
                sort($a);
                sort($b);
                if ($a !== $b) {
                    $out[] = "{$label}: {$subject} taught by ".($b ? implode(', ', $b) : 'nobody named');
                }
            }
        }

        foreach ($have as $k => $c) {
            if (isset($matched[$k])) {
                continue;
            }
            $label = $c['name'] ? "{$c['grade']} - {$c['name']}" : $c['grade'];
            $offering = $this->offering($c['grade'], $c['name']);
            $pupils = $offering->enrollments()->count();
            $kept = collect(['assessments' => 'marks', 'lesson_plans' => 'lesson plans', 'attendances' => 'attendance'])
                ->filter(fn ($what, $table) => DB::table($table)->where('offering_id', $offering->id)->exists());
            if ($pupils || $kept->isNotEmpty()) {
                throw new InvalidArgumentException("{$label} has ".($pupils ? ($pupils === 1 ? '1 pupil' : "{$pupils} pupils") : $kept->join(', ', ' and ')).', so it stays.');
            }
            $lessons = DB::table('lessons')->where('offering_id', $offering->id)->count();
            $out[] = "Remove class {$label}".($lessons ? " and its {$lessons} timetable lessons" : '');
        }

        return $out;
    }

    private function termChanges(array $now, array $want): array
    {
        $out = [];
        foreach ($want as $i => $t) {
            $o = $now[$i];
            if ($o['start'] !== $t['start'] || $o['end'] !== $t['end']) {
                $out[] = "{$t['name']}: {$o['start']} to {$o['end']} becomes {$t['start']} to {$t['end']}";
            }
            if ($o['locked'] !== $t['locked']) {
                $out[] = "{$t['name']}: ".($t['locked'] ? 'closed, teachers can no longer change its marks' : 'reopened');
            }
        }

        return $out;
    }

    private function periodChanges(array $now, array $want): array
    {
        $out = [];
        $have = $this->byName($now, 'label');
        foreach ($want as $p) {
            $o = $have[mb_strtolower($p['label'])] ?? null;
            $time = fn ($x) => ($x['start'] ?? '?').' to '.($x['end'] ?? '?').($x['break'] ? ', a break' : '');
            if (! $o) {
                $out[] = "Add period {$p['label']}, ".$time($p);
            } elseif ($time($o) !== $time($p)) {
                $out[] = "{$p['label']}: ".$time($o).' becomes '.$time($p);
            }
        }
        if (array_map('mb_strtolower', array_column(array_values(array_filter($now, fn ($p) => isset($this->byName($want, 'label')[mb_strtolower($p['label'])]))), 'label'))
            !== array_map('mb_strtolower', array_column(array_values(array_filter($want, fn ($p) => isset($have[mb_strtolower($p['label'])]))), 'label'))) {
            $out[] = 'The periods in a new order: '.implode(', ', array_column($want, 'label'));
        }
        $keep = $this->byName($want, 'label');
        foreach ($now as $p) {
            if (! isset($keep[mb_strtolower($p['label'])])) {
                $id = Period::ordered($this->school->id)->where('label', $p['label'])->value('id');
                $lessons = DB::table('lessons')->where('period_id', $id)->count();
                $out[] = "Remove period {$p['label']}".($lessons ? " and its {$lessons} timetable lessons" : '');
            }
        }

        return $out;
    }

    // ---- Apply ------------------------------------------------------------------------

    public function apply(array $file, string $digest, ?string $actor = null, ?string $approval = null): OperationReceipt
    {
        $effect = $this->preview($file);
        if (! hash_equals($effect['digest'], $digest)) {
            throw new RuntimeException('The structure is not what the preview showed (digest differs). Preview again.');
        }
        $want = $this->normalise($file, json_decode(json_encode($this->export()), true));

        return DB::transaction(function () use ($want, $effect, $actor, $approval) {
            if (isset($want['grades'])) {
                $this->applyGrades($want['grades']);
            }
            if (isset($want['subjects'])) {
                $this->addSubjects($want['subjects']);
            }
            if (isset($want['classes'])) {
                $this->applyClasses($want['classes']);
            }
            if (isset($want['subjects'])) {
                $keep = array_map('mb_strtolower', array_column($want['subjects'], 'name'));
                Subject::all()->reject(fn ($s) => in_array(mb_strtolower($s->name), $keep, true))->each->delete();
            }
            if (isset($want['grades'])) {
                $keep = array_map('mb_strtolower', array_column($want['grades'], 'name'));
                Grade::all()->reject(fn ($g) => in_array(mb_strtolower($g->name), $keep, true))->each->delete();
            }
            if (isset($want['terms'])) {
                foreach ($this->terms() as $i => $term) {
                    $t = $want['terms'][$i];
                    $term->update(['start' => $t['start'], 'end' => $t['end'],
                        'locked_at' => $t['locked'] ? ($term->locked_at ?? now()) : null]);
                }
            }
            if (isset($want['periods'])) {
                $this->applyPeriods($want['periods']);
            }
            foreach ($want['modules'] ?? [] as $slug => $on) {
                Registry::setEnabled($slug, $on);
            }

            return OperationReceipt::create([
                'operation' => self::OPERATION,
                'digest' => $effect['digest'],
                'effect' => $effect,
                'actor' => $actor,
                'approval' => $approval,
            ]);
        });
    }

    private function applyGrades(array $want): void
    {
        foreach ($want as $g) {
            $grade = Grade::whereRaw('LOWER(name) = ?', [mb_strtolower($g['name'])])->first() ?? new Grade(['name' => $g['name']]);
            $grade->fill(['color' => $g['color'], 'student_login_enabled' => $g['pupil_login']])->save();
        }
    }

    private function addSubjects(array $want): void
    {
        foreach ($want as $s) {
            $subject = Subject::whereRaw('LOWER(name) = ?', [mb_strtolower($s['name'])])->first() ?? new Subject(['name' => $s['name']]);
            $subject->counts_toward_total = $s['counts'];
            $subject->save();
        }
    }

    private function applyClasses(array $want): void
    {
        $subjectIds = Subject::pluck('id', 'name')->mapWithKeys(fn ($id, $n) => [mb_strtolower($n) => $id]);
        $termIds = $this->terms()->pluck('id');
        $kept = [];

        foreach ($want as $c) {
            $grade = Grade::whereRaw('LOWER(name) = ?', [mb_strtolower($c['grade'])])->firstOrFail();
            $offering = $this->offering($c['grade'], array_key_exists('was', $c) ? $c['was'] : $c['name'])
                ?? Offering::create(['schoolyear_id' => $this->year->id, 'grade_id' => $grade->id, 'name' => $c['name']]);
            $offering->update(['name' => $c['name']]);
            $kept[] = $offering->id;

            $subjects = [];
            foreach ($c['subjects'] as $s) {
                $subjects[$subjectIds[mb_strtolower($s['name'])]] = $s['counts'];
            }
            DB::table('subject_term_offering')->where('offering_id', $offering->id)->whereNotIn('subject_id', array_keys($subjects))->delete();
            foreach ($subjects as $subjectId => $counts) {
                foreach ($termIds as $termId) {
                    DB::table('subject_term_offering')->updateOrInsert(
                        ['subject_id' => $subjectId, 'term_id' => $termId, 'offering_id' => $offering->id],
                        ['counts_toward_total' => $counts]
                    );
                }
            }

            DB::table('teacher_offering')->where('offering_id', $offering->id)->delete();
            foreach ($c['teachers'] as $t) {
                DB::table('teacher_offering')->insert(['user_id' => $this->staffId($t['name']), 'offering_id' => $offering->id, 'principal' => $t['principal']]);
            }

            DB::table('teacher_assignments')->where('offering_id', $offering->id)->whereNotNull('subject_id')->delete();
            foreach ($c['subject_teachers'] as $subject => $names) {
                foreach ($names as $n) {
                    DB::table('teacher_assignments')->insert(['user_id' => $this->staffId($n), 'offering_id' => $offering->id,
                        'subject_id' => $subjectIds[mb_strtolower($subject)], 'is_class_teacher' => false, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }

        foreach ($this->offerings()->whereNotIn('id', $kept) as $offering) {
            DB::table('teacher_offering')->where('offering_id', $offering->id)->delete();
            DB::table('teacher_assignments')->where('offering_id', $offering->id)->delete();
            $offering->delete();
        }
    }

    private function applyPeriods(array $want): void
    {
        $keep = [];
        foreach (array_values($want) as $i => $p) {
            $period = Period::ordered($this->school->id)->whereRaw('LOWER(label) = ?', [mb_strtolower($p['label'])])->first()
                ?? new Period(['school_id' => $this->school->id, 'label' => $p['label']]);
            $period->fill(['start_time' => $p['start'], 'end_time' => $p['end'], 'is_break' => $p['break'], 'display_order' => $i + 1])->save();
            $keep[] = $period->id;
        }
        Period::ordered($this->school->id)->whereNotIn('id', $keep)->get()->each->delete();
    }

    // ---- Helpers ---------------------------------------------------------------------

    private function offerings()
    {
        return Offering::where('schoolyear_id', $this->year->id)->with('grade')->get()
            ->sortBy(fn ($o) => [$o->grade_id, $o->name ?? ''])->values();
    }

    private function offering(string $grade, ?string $name): ?Offering
    {
        return $this->offerings()->first(fn ($o) => mb_strtolower($o->grade->name) === mb_strtolower($grade)
            && mb_strtolower($o->name ?? '') === mb_strtolower($name ?? ''));
    }

    private function terms()
    {
        return Term::where('schoolyear_id', $this->year->id)->orderBy('start')->get();
    }

    private function staffName(int $id): string
    {
        return $this->staffNames[$id] ?? $this->archivedNames[$id] ?? "#{$id}";
    }

    /** A staff member by "First Last" or "First Last #12"; refused when unknown or not unique. */
    private function staffId(string $name): int
    {
        if (preg_match('/#(\d+)$/', $name, $m) && (isset($this->staffNames[(int) $m[1]]) || isset($this->archivedNames[(int) $m[1]]))) {
            return (int) $m[1];
        }
        $ids = array_keys(array_filter($this->staffNames, fn ($n) => mb_strtolower(preg_replace('/ #\d+$/', '', $n)) === mb_strtolower(trim($name))));
        if (count($ids) === 1) {
            return $ids[0];
        }
        throw new InvalidArgumentException($ids
            ? "Two staff are called {$name}; write ".implode(' or ', array_map(fn ($id) => "\"{$name} #{$id}\"", $ids)).'.'
            : "No staff member called {$name}. kubo:teachers makes an account for a teacher.");
    }

    private function byName(array $rows, string $key): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[mb_strtolower($r[$key])] = $r;
        }

        return $out;
    }
}

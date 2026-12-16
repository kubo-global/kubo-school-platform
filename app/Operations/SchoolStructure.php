<?php

namespace App\Operations;

use App\Models\AssessmentType;
use App\Models\Grade;
use App\Models\GradingScale;
use App\Models\Lesson;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\Period;
use App\Models\School;
use App\Models\SchoolConfig;
use App\Models\Schoolyear;
use App\Models\StaffProfile;
use App\Models\StaffStatus;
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
 * terms, the periods of the day, the modules, the grade bands of the report's
 * grade key, the weights of the assessment types, the staff statuses, the weekly
 * timetable of every class and the expected teaching hours per weekday. The same
 * rules as Settings, for an agent or a script.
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

    public const SECTIONS = ['grades', 'subjects', 'classes', 'terms', 'periods', 'modules', 'grade_bands', 'assessment_types', 'staff_statuses', 'timetable', 'expected_hours'];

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
            'grades' => Grade::orderBy('id')->get()->map(fn ($g) => ['name' => $g->name, 'color' => $g->color, 'pupil_login' => (bool) $g->student_login_enabled, 'marks' => $g->marks_in_kubo !== false])->all(),
            'subjects' => Subject::orderBy('name')->get()->map(fn ($s) => ['name' => $s->name, 'counts' => (bool) ($s->getAttributes()['counts_toward_total'] ?? true)])->all(),
            'classes' => $classes,
            'terms' => $this->terms()->map(fn ($t) => ['name' => $t->name, 'start' => $t->start->format('Y-m-d'), 'end' => $t->end->format('Y-m-d'), 'locked' => $t->locked_at !== null])->all(),
            'periods' => Period::ordered($this->school->id)->get()->map(fn ($p) => ['label' => $p->label, 'start' => $p->start_time ? substr($p->start_time, 0, 5) : null, 'end' => $p->end_time ? substr($p->end_time, 0, 5) : null, 'break' => (bool) $p->is_break])->all(),
            'modules' => (object) $modules,
            'grade_bands' => $this->bands()->map(fn ($b) => ['label' => $b->label, 'min' => $this->number($b->min_score), 'max' => $this->number($b->max_score),
                'remark' => $b->remark === '' ? null : $b->remark, 'grades' => $b->grade_min === null ? null : [(int) $b->grade_min, (int) $b->grade_max]])->all(),
            'assessment_types' => $this->assessmentTypes()->map(fn ($t) => ['name' => $t->name, 'weight' => (int) round((float) $t->weight * 100),
                'max_score' => $t->default_max_score === null ? null : (int) $t->default_max_score])->all(),
            'timetable' => (object) $this->offerings()->mapWithKeys(fn ($o) => [$this->label($o->grade->name, $o->name) => $this->lessonsOf($o)])->all(),
            'expected_hours' => (object) $this->expectedHours(),
            'staff_statuses' => StaffStatus::orderBy('display_order')->orderBy('id')->get()->map(fn ($s) => ['label' => $s->label, 'description' => $s->description === '' ? null : $s->description])->all(),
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
        if (isset($want['timetable'])) {
            $changes = array_merge($changes, $this->timetableChanges($this->renamed($now['timetable'], $want['classes'] ?? []), $want['timetable']));
        }
        if (isset($want['expected_hours'])) {
            foreach ($want['expected_hours'] as $day => $h) {
                $was = $now['expected_hours'][$day] ?? null;
                if ($was !== $h) {
                    $words = fn ($x) => $x === null ? 'from the timetable' : "{$x} hours";
                    $changes[] = "Expected teaching hours on {$day}: ".$words($was).' becomes '.$words($h);
                }
            }
        }
        if (isset($want['grade_bands'])) {
            $changes = array_merge($changes, $this->bandChanges($now['grade_bands'], $want['grade_bands']));
        }
        if (isset($want['assessment_types'])) {
            $changes = array_merge($changes, $this->assessmentTypeChanges($now['assessment_types'], $want['assessment_types']));
        }
        if (isset($want['staff_statuses'])) {
            $changes = array_merge($changes, $this->staffStatusChanges($now['staff_statuses'], $want['staff_statuses']));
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

                return ['name' => $text($g['name'] ?? null, 'A grade'), 'color' => $color, 'pupil_login' => (bool) ($g['pupil_login'] ?? true), 'marks' => (bool) ($g['marks'] ?? true)];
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

        if (array_key_exists('grade_bands', $file)) {
            $want['grade_bands'] = $this->normaliseBands($list('grade_bands'), $text);
        }

        if (array_key_exists('timetable', $file)) {
            $want['timetable'] = $this->normaliseTimetable($file['timetable'], $want['classes'] ?? $now['classes'], $want['periods'] ?? $now['periods'], $now['timetable']);
        }

        if (array_key_exists('expected_hours', $file)) {
            if (! is_array($file['expected_hours']) || (array_is_list($file['expected_hours']) && $file['expected_hours'] !== [])) {
                throw new InvalidArgumentException('"expected_hours" is a map of weekday to hours, or null to count them from the timetable.');
            }
            $want['expected_hours'] = array_fill_keys(array_values(Lesson::DAYS), null);
            foreach ($file['expected_hours'] as $day => $h) {
                $name = $this->day((string) $day);
                if ($h !== null && ((! is_int($h) && ! is_float($h)) || $h < 0 || $h > 24)) {
                    throw new InvalidArgumentException("Expected hours on {$name} are a number from 0 to 24, or null.");
                }
                $want['expected_hours'][$name] = $h === null ? null : $this->number($h);
            }
        }

        if (array_key_exists('assessment_types', $file)) {
            $want['assessment_types'] = array_map(function ($t) use ($text) {
                $name = $text($t['name'] ?? null, 'An assessment type');
                $weight = $t['weight'] ?? null;
                if (! is_int($weight) || $weight < 0 || $weight > 100) {
                    throw new InvalidArgumentException("The weight of {$name} is a whole percentage from 0 to 100.");
                }
                $max = $t['max_score'] ?? null;
                if ($max !== null && (! is_int($max) || $max < 1 || $max > 1000)) {
                    throw new InvalidArgumentException("The highest mark of {$name} is a whole number from 1 to 1000, or null.");
                }

                return ['name' => $name, 'weight' => $weight, 'max_score' => $max];
            }, $list('assessment_types'));
            $names = fn ($rows) => collect($rows)->pluck('name')->map(fn ($n) => mb_strtolower($n))->sort()->values()->all();
            if ($names($want['assessment_types']) !== $names($now['assessment_types'])) {
                throw new InvalidArgumentException('The assessment types are '.(implode(', ', array_column($now['assessment_types'], 'name')) ?: 'none').': their weights and highest marks change here, not which types there are.');
            }
            $sum = array_sum(array_column($want['assessment_types'], 'weight'));
            if ($want['assessment_types'] && $sum !== 100) {
                throw new InvalidArgumentException("The weights add up to {$sum}%, not 100%: every term total would be wrong.");
            }
        }

        if (array_key_exists('staff_statuses', $file)) {
            $want['staff_statuses'] = array_map(function ($s) use ($text) {
                $description = $s['description'] ?? null;
                if ($description !== null && (! is_string($description) || mb_strlen(trim($description)) > 100)) {
                    throw new InvalidArgumentException('A staff status has a description of at most 100 characters, or null.');
                }
                $out = ['label' => $text($s['label'] ?? null, 'A staff status', 20), 'description' => $description === null || trim($description) === '' ? null : trim($description)];
                if (array_key_exists('was', $s)) {
                    $out['was'] = $text($s['was'], 'The old label of a staff status', 20);
                }

                return $out;
            }, $list('staff_statuses'));
            $unique(array_column($want['staff_statuses'], 'label'), 'A staff status is');
            $have = $this->byName($now['staff_statuses'], 'label');
            foreach ($want['staff_statuses'] as $st) {
                if (isset($st['was']) && ! isset($have[mb_strtolower($st['was'])])) {
                    throw new InvalidArgumentException("There is no staff status {$st['was']} to rename.");
                }
            }
        }

        return $want;
    }

    /** Grade bands checked as Settings checks them: no two that a mark could both fall in. */
    private function normaliseBands(array $rows, callable $text): array
    {
        $bands = [];
        foreach ($rows as $b) {
            $label = $text($b['label'] ?? null, 'A grade band', 20);
            foreach (['min', 'max'] as $k) {
                if (! is_int($b[$k] ?? null) && ! is_float($b[$k] ?? null) || $b[$k] < 0 || $b[$k] > 100) {
                    throw new InvalidArgumentException("Grade band {$label} needs a {$k} score from 0 to 100.");
                }
            }
            if ($b['max'] < $b['min']) {
                throw new InvalidArgumentException("Grade band {$label} has a max below its min.");
            }
            $remark = $b['remark'] ?? null;
            if ($remark !== null && (! is_string($remark) || mb_strlen(trim($remark)) > 60)) {
                throw new InvalidArgumentException("The remark of grade band {$label} is at most 60 characters, or null.");
            }
            $grades = $b['grades'] ?? null;
            if ($grades !== null && (! is_array($grades) || count($grades) !== 2 || ! is_int($grades[0] ?? null) || ! is_int($grades[1] ?? null)
                || $grades[0] < 1 || $grades[1] > 20 || $grades[0] > $grades[1])) {
                throw new InvalidArgumentException("Grade band {$label}: \"grades\" is null (every grade) or [first, last], grade numbers from 1 to 20.");
            }
            $bands[] = ['label' => $label, 'min' => $this->number($b['min']), 'max' => $this->number($b['max']),
                'remark' => $remark === null || trim($remark) === '' ? null : trim($remark), 'grades' => $grades];
        }

        foreach ($bands as $i => $a) {
            foreach (array_slice($bands, $i + 1) as $b) {
                $same = $a['grades'] === $b['grades'];
                if (! $same && $a['grades'] !== null && $b['grades'] !== null && $a['grades'][0] <= $b['grades'][1] && $b['grades'][0] <= $a['grades'][1]) {
                    throw new InvalidArgumentException("Grades {$a['grades'][0]}-{$a['grades'][1]} and {$b['grades'][0]}-{$b['grades'][1]} overlap. Grade ranges must not overlap.");
                }
                if ($same && $a['min'] <= $b['max'] && $b['min'] <= $a['max']) {
                    throw new InvalidArgumentException("Grade bands {$a['label']} ({$a['min']}-{$a['max']}) and {$b['label']} ({$b['min']}-{$b['max']}) overlap for ".$this->gradesWords($a['grades']).'.');
                }
                if ($same && mb_strtolower($a['label']) === mb_strtolower($b['label'])) {
                    throw new InvalidArgumentException("Grade band {$a['label']} is named twice for ".$this->gradesWords($a['grades']).'.');
                }
            }
        }

        return $bands;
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
            if (($old['marks'] ?? true) !== $g['marks']) {
                $out[] = "{$g['name']}: marks ".($g['marks'] ? 'entered in KUBO' : 'kept outside KUBO');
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

    /**
     * The timetable checked as the timetable screen checks it: a class's own subjects,
     * its own teachers, no lesson in a break, and a double lesson only up to the
     * next break, never over another lesson. A lesson the file leaves as it is
     * passes as it is, so the export always reads back.
     *
     * @return array<string, list<array{day: string, period: string, subject: string, teacher: ?string, length: int}>>
     */
    private function normaliseTimetable(mixed $table, array $classes, array $periods, array $current): array
    {
        $current = $this->renamed($current, $classes);
        $was = [];
        foreach ($current as $label => $lessons) {
            foreach ($lessons as $l) {
                $was[mb_strtolower("{$label}|{$l['day']}|{$l['period']}")] = $l;
            }
        }
        if (! is_array($table) || (array_is_list($table) && $table !== [])) {
            throw new InvalidArgumentException('"timetable" is a map of class ("Grade 1 A") to its lessons.');
        }
        $byLabel = [];
        foreach ($classes as $c) {
            $byLabel[mb_strtolower($this->label($c['grade'], $c['name']))] = $c;
        }
        // A class renamed with "was" in the same file may still go by its old name here.
        foreach ($classes as $c) {
            if (array_key_exists('was', $c)) {
                $byLabel[mb_strtolower($this->label($c['grade'], $c['was']))] ??= $c;
            }
        }
        $periods = array_values($periods);
        $index = [];
        foreach ($periods as $i => $p) {
            $index[mb_strtolower($p['label'])] = $i;
        }
        $dayOrder = array_flip(array_values(Lesson::DAYS));

        $out = [];
        foreach ($table as $label => $lessons) {
            $class = $byLabel[mb_strtolower(trim((string) $label))] ?? null;
            if ($class === null && array_key_exists(trim((string) $label), $current)) {
                continue; // a class this file removes: its lessons go with it
            }
            if ($class === null) {
                throw new InvalidArgumentException("The timetable names a class \"{$label}\" this school year does not have.");
            }
            $label = $this->label($class['grade'], $class['name']);
            if (! is_array($lessons) || ! array_is_list($lessons)) {
                throw new InvalidArgumentException("The timetable of {$label} is a list of lessons.");
            }
            $subjects = [];
            foreach ($class['subjects'] as $sub) {
                $subjects[mb_strtolower($sub['name'])] = $sub['name'];
            }
            $teachers = array_column($class['teachers'], 'name');
            foreach ((array) $class['subject_teachers'] as $names) {
                array_push($teachers, ...(array) $names);
            }

            $rows = [];
            $taken = [];
            foreach ($lessons as $l) {
                $day = $this->day((string) ($l['day'] ?? ''));
                $i = $index[mb_strtolower(trim((string) ($l['period'] ?? '')))] ?? null;
                if ($i === null && isset($was[mb_strtolower("{$label}|{$day}|".trim((string) ($l['period'] ?? '')))])) {
                    continue; // a period this file removes: its lessons go with it
                }
                if ($i === null) {
                    throw new InvalidArgumentException("{$label}, {$day}: no period \"".($l['period'] ?? '').'". The periods are '.implode(', ', array_column($periods, 'label')).'.');
                }
                $period = $periods[$i]['label'];
                $where = "{$label}, {$day} {$period}";
                $old = $was[mb_strtolower("{$label}|{$day}|{$period}")] ?? null;
                if ($old && mb_strtolower((string) ($l['subject'] ?? '')) === mb_strtolower($old['subject'])
                    && ($l['teacher'] ?? null) === $old['teacher'] && ($l['length'] ?? 1) === $old['length']) {
                    for ($j = $i; $j < min($i + $old['length'], count($periods)); $j++) {
                        if (isset($taken[$day][$j])) {
                            throw new InvalidArgumentException("{$where}: overlaps another lesson in {$periods[$j]['label']}.");
                        }
                        $taken[$day][$j] = true;
                    }
                    $rows[] = $old + ['_order' => $dayOrder[$day] * 1000 + $i];

                    continue;
                }
                if ($periods[$i]['break']) {
                    throw new InvalidArgumentException("{$where} is a break; it holds no lesson.");
                }
                $run = 0;
                for ($j = $i; $j < count($periods) && ! $periods[$j]['break']; $j++) {
                    $run++;
                }
                $length = $l['length'] ?? 1;
                if (! is_int($length) || $length < 1 || $length > $run) {
                    throw new InvalidArgumentException("{$where}: a lesson here lasts 1".($run > 1 ? " to {$run}" : '').' periods, up to the next break.');
                }
                for ($j = $i; $j < $i + $length; $j++) {
                    if (isset($taken[$day][$j])) {
                        throw new InvalidArgumentException("{$where}: overlaps another lesson in {$periods[$j]['label']}.");
                    }
                    $taken[$day][$j] = true;
                }
                $subject = $subjects[mb_strtolower(trim((string) ($l['subject'] ?? '')))] ?? null;
                if ($subject === null) {
                    throw new InvalidArgumentException("{$where}: \"".($l['subject'] ?? '')."\" is not a subject of {$label}. Its subjects are ".(implode(', ', $subjects) ?: 'none yet').'.');
                }
                $teacher = null;
                if (($l['teacher'] ?? null) !== null) {
                    $teacher = $this->staffName($this->staffId((string) $l['teacher']));
                    if (! in_array($teacher, $teachers, true)) {
                        throw new InvalidArgumentException("{$where}: {$teacher} does not teach {$label}. Add them to the class first.");
                    }
                }
                $rows[] = ['day' => $day, 'period' => $period, 'subject' => $subject, 'teacher' => $teacher, 'length' => $length, '_order' => $dayOrder[$day] * 1000 + $i];
            }
            usort($rows, fn ($a, $b) => $a['_order'] <=> $b['_order']);
            $out[$label] = array_map(function ($r) {
                unset($r['_order']);

                return $r;
            }, $rows);
        }

        return $out;
    }

    /** The timetable as it is, under the names classes get in this file ("was"). */
    private function renamed(array $timetable, array $classes): array
    {
        foreach ($classes as $c) {
            if (array_key_exists('was', $c)) {
                $old = $this->label($c['grade'], $c['was']);
                $new = $this->label($c['grade'], $c['name']);
                if ($old !== $new && array_key_exists($old, $timetable)) {
                    $timetable[$new] = $timetable[$old];
                    unset($timetable[$old]);
                }
            }
        }

        return $timetable;
    }

    private function timetableChanges(array $now, array $want): array
    {
        $out = [];
        $key = fn ($l) => "{$l['day']} {$l['period']}";
        $words = fn ($l) => $l['subject'].($l['teacher'] !== null ? ", {$l['teacher']}" : '').($l['length'] > 1 ? ", {$l['length']} periods" : '');
        foreach (array_unique([...array_keys($now), ...array_keys($want)]) as $label) {
            $before = [];
            foreach ($now[$label] ?? [] as $l) {
                $before[$key($l)] = $l;
            }
            $after = [];
            foreach ($want[$label] ?? [] as $l) {
                $after[$key($l)] = $l;
            }
            if (! $before && $after) {
                $out[] = "Timetable of {$label}: ".count($after).' '.(count($after) === 1 ? 'lesson' : 'lessons').' a week';

                continue;
            }
            if ($before && ! $after) {
                $out[] = "Timetable of {$label}: its ".count($before).' '.(count($before) === 1 ? 'lesson' : 'lessons').' removed';

                continue;
            }
            foreach ($after as $k => $l) {
                if (! isset($before[$k])) {
                    $out[] = "{$label}, {$k}: ".$words($l);
                } elseif ($words($before[$k]) !== $words($l)) {
                    $out[] = "{$label}, {$k}: ".$words($before[$k]).' becomes '.$words($l);
                }
            }
            foreach ($before as $k => $l) {
                if (! isset($after[$k])) {
                    $out[] = "{$label}, {$k}: no lesson any more (was ".$words($l).')';
                }
            }
        }

        return $out;
    }

    private function bandChanges(array $now, array $want): array
    {
        $out = [];
        $key = fn ($b) => json_encode($b['grades']).'|'.mb_strtolower($b['label']);
        $words = fn ($b) => "{$b['min']} to {$b['max']}".($b['remark'] !== null ? ", {$b['remark']}" : '');
        $have = [];
        foreach ($now as $b) {
            $have[$key($b)] = $b;
        }
        $kept = [];
        foreach ($want as $b) {
            $o = $have[$key($b)] ?? null;
            $name = "grade band {$b['label']} for ".$this->gradesWords($b['grades']);
            if (! $o) {
                $out[] = "Add {$name}: ".$words($b);
            } else {
                $kept[$key($b)] = true;
                if ($words($o) !== $words($b)) {
                    $out[] = ucfirst($name).': '.$words($o).' becomes '.$words($b);
                }
            }
        }
        foreach ($now as $b) {
            if (! isset($kept[$key($b)])) {
                $out[] = "Remove grade band {$b['label']} for ".$this->gradesWords($b['grades']).': '.$words($b);
            }
        }
        $order = fn ($rows) => array_values(array_filter(array_map($key, $rows), fn ($k) => isset($kept[$k])));
        if ($order($now) !== $order($want)) {
            $out[] = 'The grade bands in a new order: '.implode(', ', array_column($want, 'label'));
        }

        return $out;
    }

    private function assessmentTypeChanges(array $now, array $want): array
    {
        $out = [];
        $have = $this->byName($now, 'name');
        foreach ($want as $t) {
            $o = $have[mb_strtolower($t['name'])];
            if ($o['weight'] !== $t['weight']) {
                $out[] = "{$t['name']}: weight {$o['weight']}% becomes {$t['weight']}%";
            }
            if ($o['max_score'] !== $t['max_score']) {
                $out[] = "{$t['name']}: highest mark ".($o['max_score'] ?? 'none').' becomes '.($t['max_score'] ?? 'none');
            }
        }
        if (array_map('mb_strtolower', array_column($now, 'name')) !== array_map('mb_strtolower', array_column($want, 'name'))) {
            $out[] = 'The assessment types in a new order: '.implode(', ', array_column($want, 'name'));
        }

        return $out;
    }

    private function staffStatusChanges(array $now, array $want): array
    {
        $out = [];
        $have = $this->byName($now, 'label');
        $kept = [];
        foreach ($want as $s) {
            $from = mb_strtolower($s['was'] ?? $s['label']);
            $o = $have[$from] ?? null;
            if (! $o) {
                $out[] = "Add staff status {$s['label']}".($s['description'] !== null ? ": {$s['description']}" : '');

                continue;
            }
            $kept[$from] = true;
            if ($o['label'] !== $s['label']) {
                $out[] = "Rename staff status {$o['label']} to {$s['label']}";
            }
            if ($o['description'] !== $s['description']) {
                $out[] = "Staff status {$s['label']}: ".($s['description'] === null ? 'description cleared' : "description \"{$s['description']}\"");
            }
        }
        foreach ($now as $s) {
            if (! isset($kept[mb_strtolower($s['label'])])) {
                $n = StaffProfile::where('staff_status_id', StaffStatus::where('label', $s['label'])->value('id'))->count();
                $out[] = "Remove staff status {$s['label']}".($n ? " ({$n} on the staff list lose it)" : '');
            }
        }
        $order = fn ($rows, $k) => array_values(array_filter(array_map(fn ($r) => mb_strtolower($r[$k] ?? $r['label']), $rows), fn ($l) => isset($kept[$l])));
        if ($order($now, 'label') !== $order($want, 'was')) {
            $out[] = 'The staff statuses in a new order: '.implode(', ', array_column($want, 'label'));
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
            if (isset($want['timetable'])) {
                $this->applyTimetable($want['timetable']);
            }
            if (isset($want['expected_hours'])) {
                $map = [];
                foreach (array_values($want['expected_hours']) as $i => $h) {
                    if ($h !== null) {
                        $map[$i + 1] = $h;
                    }
                }
                SchoolConfig::updateOrCreate(['school_id' => $this->school->id, 'key' => SchoolConfig::EXPECTED_INSTRUCTIONAL_HOURS], ['value' => $map ? json_encode($map) : '']);
            }
            if (isset($want['grade_bands'])) {
                $this->applyBands($want['grade_bands']);
            }
            foreach ($want['assessment_types'] ?? [] as $i => $t) {
                $this->assessmentTypes()->first(fn ($a) => mb_strtolower($a->name) === mb_strtolower($t['name']))
                    ->update(['weight' => $t['weight'] / 100, 'default_max_score' => $t['max_score'], 'display_order' => $i + 1]);
            }
            if (isset($want['staff_statuses'])) {
                $this->applyStaffStatuses($want['staff_statuses']);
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
            $grade->fill(['color' => $g['color'], 'student_login_enabled' => $g['pupil_login'], 'marks_in_kubo' => $g['marks']])->save();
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
            Lesson::where('offering_id', $offering->id)->delete();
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
        $gone = Period::ordered($this->school->id)->whereNotIn('id', $keep)->pluck('id');
        Lesson::whereIn('period_id', $gone)->delete(); // as the preview says, not left to the database
        Period::whereIn('id', $gone)->get()->each->delete();
    }

    /** A class whose lessons change gets them whole, as the timetable screen saves them. */
    private function applyTimetable(array $want): void
    {
        $periods = Period::ordered($this->school->id)->get()->mapWithKeys(fn ($p) => [mb_strtolower($p->label) => $p->id]);
        $subjects = Subject::pluck('id', 'name')->mapWithKeys(fn ($id, $n) => [mb_strtolower($n) => $id]);
        $days = array_flip(array_map('mb_strtolower', Lesson::DAYS));
        foreach ($this->offerings() as $o) {
            $lessons = $want[$this->label($o->grade->name, $o->name)] ?? [];
            if ($lessons === $this->lessonsOf($o)) {
                continue;
            }
            Lesson::where('offering_id', $o->id)->delete();
            foreach ($lessons as $l) {
                Lesson::create(['offering_id' => $o->id, 'period_id' => $periods[mb_strtolower($l['period'])], 'day' => $days[mb_strtolower($l['day'])],
                    'length' => $l['length'], 'subject_id' => $subjects[mb_strtolower($l['subject'])],
                    'teacher_id' => $l['teacher'] === null ? null : $this->staffId($l['teacher'])]);
            }
        }
    }

    private function applyBands(array $want): void
    {
        $keep = [];
        foreach (array_values($want) as $i => $b) {
            $band = $this->bands()->first(fn ($o) => mb_strtolower($o->label) === mb_strtolower($b['label'])
                && ($o->grade_min === null ? null : [(int) $o->grade_min, (int) $o->grade_max]) === $b['grades'])
                ?? new GradingScale(['school_id' => $this->school->id, 'purpose' => null]);
            $band->fill(['label' => $b['label'], 'min_score' => $b['min'], 'max_score' => $b['max'], 'remark' => $b['remark'],
                'grade_min' => $b['grades'][0] ?? null, 'grade_max' => $b['grades'][1] ?? null, 'display_order' => $i + 1])->save();
            $keep[] = $band->id;
        }
        $this->bands()->whereNotIn('id', $keep)->each->delete();
    }

    private function applyStaffStatuses(array $want): void
    {
        $all = StaffStatus::all();
        $find = fn (string $label) => $all->first(fn ($s) => mb_strtolower($s->label) === mb_strtolower($label));
        $keep = [];
        foreach (array_values($want) as $i => $w) {
            $status = $find($w['was'] ?? $w['label']) ?? new StaffStatus(['school_id' => $this->school->id]);
            $status->fill(['label' => $w['label'], 'description' => $w['description'], 'display_order' => $i + 1])->save();
            $keep[] = $status->id;
        }
        // Staff on a removed status keep their record; the link empties, as in Settings.
        StaffStatus::whereNotIn('id', $keep)->get()->each->delete();
    }

    // ---- Helpers ---------------------------------------------------------------------

    private function label(string $grade, ?string $name): string
    {
        return trim($grade.' '.($name ?? ''));
    }

    /** "Mon", "monday" or "Monday": the weekday as Lesson::DAYS names it. */
    private function day(string $day): string
    {
        foreach (Lesson::DAYS as $name) {
            if (mb_strtolower(trim($day)) === mb_strtolower($name) || mb_strtolower(trim($day)) === mb_strtolower(substr($name, 0, 3))) {
                return $name;
            }
        }
        throw new InvalidArgumentException("No school day \"{$day}\". The days are ".implode(', ', Lesson::DAYS).'.');
    }

    /** A class's lessons as the file writes them, by day and period. */
    private function lessonsOf(Offering $o): array
    {
        $order = Period::ordered($this->school->id)->pluck('id')->flip();

        return Lesson::where('offering_id', $o->id)->with('period', 'subject')->get()
            ->filter(fn ($l) => $l->period && $l->subject && isset(Lesson::DAYS[$l->day]))
            ->sortBy(fn ($l) => $l->day * 1000 + ($order[$l->period_id] ?? 0))
            ->map(fn ($l) => ['day' => Lesson::DAYS[$l->day], 'period' => $l->period->label, 'subject' => $l->subject->name,
                'teacher' => $l->teacher_id === null ? null : $this->staffName($l->teacher_id), 'length' => max(1, (int) $l->length)])
            ->values()->all();
    }

    /** Expected teaching hours per weekday, null where the timetable counts them. */
    private function expectedHours(): array
    {
        $set = json_decode((string) ($this->school->config(SchoolConfig::EXPECTED_INSTRUCTIONAL_HOURS) ?? ''), true);
        $out = [];
        foreach (Lesson::DAYS as $i => $name) {
            $v = is_array($set) ? ($set[$i] ?? $set[(string) $i] ?? null) : null;
            $out[$name] = $v === null || $v === '' ? null : $this->number($v);
        }

        return $out;
    }

    /** The grade key's bands (not the NAT's), in their order. */
    private function bands()
    {
        return GradingScale::where('school_id', $this->school->id)->whereNull('purpose')
            ->orderBy('display_order')->orderByDesc('min_score')->get();
    }

    private function assessmentTypes()
    {
        return AssessmentType::where('school_id', $this->school->id)->orderBy('display_order')->orderBy('id')->get();
    }

    /** 80 rather than 80.0 or "80.00". */
    private function number(mixed $n): int|float
    {
        $f = round((float) $n, 2);

        return floor($f) === $f ? (int) $f : $f;
    }

    private function gradesWords(?array $grades): string
    {
        return $grades === null ? 'every grade' : "grades {$grades[0]} to {$grades[1]}";
    }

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

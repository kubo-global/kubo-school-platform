<?php

namespace App\Operations;

use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\NatConfig;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\Term;
use App\Models\User;
use App\Support\Server;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The end of a school year as one file: the new year with its terms, its classes
 * copied from the year that ends, and where the pupils of every class go.
 *
 *   export()                   a proposal for the next year, as the file would hold it
 *   preview($file)             every change in words and counts, and a digest; writes nothing
 *   apply($file, $digest, …)   exactly that preview, with a receipt
 *
 * "classes" names, for every class of the year that ends, where its pupils go: a
 * class of the new year ("Grade 2 A"), the same class again (they repeat) or
 * "leaves". "pupils" is for the exceptions, by pupil id: "repeats", "leaves" or a
 * class. Pupils are never named: the preview, its digest and the receipt carry
 * counts per class, so what leaves the server stays free of pupil data.
 *
 * The classes of the new year are the classes of the year that ends, with their
 * subjects and their (active) teachers, plus any class a move names that did not
 * exist yet. A year that exists already (made on the rollover screen) is used as
 * it is: only what it lacks is added, and a pupil already in one of its classes
 * stays there. That also makes a second apply change nothing.
 */
class SchoolRollover
{
    public const OPERATION = 'school.rollover';

    public const LEAVES = 'leaves';

    public const REPEATS = 'repeats';

    private School $school;

    private ?Collection $grades = null;

    public function __construct()
    {
        $this->school = School::first() ?? throw new RuntimeException('There is no school yet. Install KUBO first.');
    }

    // ---- The proposal ----------------------------------------------------------------

    /** A file for the next rollover: next year's dates, the classes moving up one grade, no exceptions. */
    public function export(): array
    {
        [$from, $target] = $this->years();
        $classes = $this->classes($from);

        // Grades in school order; the last grade with classes leaves the school.
        $grades = $classes->map(fn ($o) => $o->grade)->unique('id')->sortBy(fn ($g) => Grade::sortKey($g->name))->values();
        $moves = [];
        foreach ($classes as $o) {
            $at = $grades->search(fn ($g) => $g->id === $o->grade_id);
            $next = $grades->get($at + 1);
            if ($next === null) {
                $moves[$this->label($o)] = self::LEAVES;

                continue;
            }
            $section = (string) $o->name;
            $there = $classes->where('grade_id', $next->id);
            $same = $there->first(fn ($c) => mb_strtolower((string) $c->name) === mb_strtolower($section));
            // The class of the same name, else the first class of that grade (the
            // preview shows it, and "pupils" splits a class over several).
            $moves[$this->label($o)] = $this->label($same ?? $there->first());
        }

        if ($target) {
            $year = ['name' => $target->name, 'start' => $target->start->format('Y-m-d'), 'end' => $target->end->format('Y-m-d')];
            $terms = $this->terms($target)->map(fn ($t) => ['name' => $t->name, 'start' => $t->start->format('Y-m-d'), 'end' => $t->end->format('Y-m-d')])->all();
        } else {
            $year = ['name' => self::nextName($from->name), 'start' => $from->start->copy()->addYear()->format('Y-m-d'), 'end' => $from->end->copy()->addYear()->format('Y-m-d')];
            $terms = $this->terms($from)->map(fn ($t) => ['name' => $t->name, 'start' => $t->start->copy()->addYear()->format('Y-m-d'), 'end' => $t->end->copy()->addYear()->format('Y-m-d')])->all();
        }

        return [
            'from' => $from->name,
            'year' => $year,
            'terms' => $terms,
            'classes' => (object) $moves,
            'pupils' => (object) [],
        ];
    }

    /** "2025-2026" becomes "2026-2027", "2025/26" becomes "2026/27". */
    public static function nextName(string $name): string
    {
        $next = preg_replace_callback('/\b(\d{4})([\/-])(\d{2})\b(?!\d)/', fn ($m) => ($m[1] + 1).$m[2].sprintf('%02d', ($m[3] + 1) % 100), $name, -1, $short);
        if ($short) {
            return $next;
        }
        $next = preg_replace_callback('/\b\d{4}\b/', fn ($m) => (string) ($m[0] + 1), $name, -1, $long);

        return $long ? $next : "{$name} (next)";
    }

    // ---- Preview ---------------------------------------------------------------------

    /**
     * @return array{from: string, year: string, changes: list<string>, counts: array<string, int>, digest: string}
     */
    public function preview(array $file): array
    {
        $plan = $this->plan($file);
        $changes = [];
        $f = fn (string $d) => Carbon::parse($d)->format('j M Y');

        if ($plan['target'] === null) {
            $changes[] = "New school year {$plan['year']['name']}, {$f($plan['year']['start'])} to {$f($plan['year']['end'])}";
            foreach ($plan['terms'] as $t) {
                $changes[] = "  {$t['name']}: {$f($t['start'])} to {$f($t['end'])}";
            }
            if ($plan['nat']) {
                $changes[] = "  The NAT setup of {$plan['from']['name']} carries over";
            }
        } else {
            $changes[] = "The school year {$plan['year']['name']} exists already; its dates and terms stay as they are";
        }

        $copied = array_filter($plan['create'], fn ($c) => $c['copy'] !== null);
        $empty = array_filter($plan['create'], fn ($c) => $c['copy'] === null);
        if ($copied) {
            $changes[] = 'Classes for '.$plan['year']['name'].': '.count($copied).' copied from '.$plan['from']['name'].' with their subjects and teachers';
        }
        foreach ($empty as $label => $c) {
            $changes[] = "Class {$label}: new, with no subjects or teachers yet";
        }
        foreach ($plan['dropped'] as $line) {
            $changes[] = $line;
        }

        foreach ($plan['perClass'] as $label => $n) {
            if ($n['total'] === 0) {
                continue;
            }
            $parts = [];
            foreach ($n['to'] as $to => $k) {
                $parts[] = "{$k} to {$to}";
            }
            if ($n['repeat']) {
                $parts[] = "{$n['repeat']} repeat";
            }
            if ($n['leave']) {
                $parts[] = "{$n['leave']} leave the school";
            }
            if ($n['already']) {
                $parts[] = "{$n['already']} already in {$plan['year']['name']}";
            }
            $changes[] = "{$label} ({$n['total']} ".($n['total'] === 1 ? 'pupil' : 'pupils').'): '.implode(', ', $parts);
        }

        $counts = ['move' => 0, 'repeat' => 0, 'leave' => 0, 'already' => 0];
        foreach ($plan['perClass'] as $n) {
            $counts['move'] += array_sum($n['to']);
            $counts['repeat'] += $n['repeat'];
            $counts['leave'] += $n['leave'];
            $counts['already'] += $n['already'];
        }
        if ($counts['move'] + $counts['repeat'] + $counts['leave'] > 0) {
            $changes[] = "In all: {$counts['move']} move up, {$counts['repeat']} repeat, {$counts['leave']} leave the school";
        }
        // A year that exists and lacks nothing: nothing to do.
        if ($plan['target'] !== null && ! $plan['create'] && $counts['move'] + $counts['repeat'] + $counts['leave'] === 0) {
            $changes = [];
        }

        return [
            'from' => $plan['from']['name'],
            'year' => $plan['year']['name'],
            'changes' => $changes,
            'counts' => $counts,
            'digest' => hash('sha256', json_encode([self::OPERATION, Server::name(), $plan['digestable']])),
        ];
    }

    /** Everything the file asks, checked against the school as it is. */
    private function plan(array $file): array
    {
        if ($unknown = array_diff(array_keys($file), ['from', 'year', 'terms', 'classes', 'pupils'])) {
            throw new InvalidArgumentException('Not a part of the rollover: '.implode(', ', $unknown).'. The parts are from, year, terms, classes, pupils.');
        }

        // The year that ends.
        $fromName = $file['from'] ?? null;
        $from = is_string($fromName) ? Schoolyear::where('name', $fromName)->first() : null;
        if ($from === null) {
            throw new InvalidArgumentException('"from" names the school year that ends; the years are '.Schoolyear::orderBy('start')->pluck('name')->implode(', ').'.');
        }
        $classes = $this->classes($from);
        if ($classes->isEmpty()) {
            throw new InvalidArgumentException("{$from->name} has no classes to move up from.");
        }
        $sourceLabels = $classes->mapWithKeys(fn ($o) => [mb_strtolower($this->label($o)) => $o]);
        if ($sourceLabels->count() !== $classes->count()) {
            throw new InvalidArgumentException("Two classes of {$from->name} have the same name; rename one in Settings, Classes first.");
        }

        // The new year: made here, or one that exists already.
        $y = $file['year'] ?? null;
        if (! is_array($y) || ! is_string($y['name'] ?? null) || trim($y['name']) === '' || mb_strlen(trim($y['name'])) > 100) {
            throw new InvalidArgumentException('"year" needs a "name" of at most 100 characters, and a "start" and "end" for a new year.');
        }
        $yearName = trim($y['name']);
        $target = Schoolyear::where('name', $yearName)->first();
        if ($target && $target->id === $from->id) {
            throw new InvalidArgumentException("\"year\" is the new school year; {$yearName} is the year that ends.");
        }
        $date = function ($v, string $what): string {
            if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || strtotime($v) === false) {
                throw new InvalidArgumentException("{$what} must be a date like 2026-09-14.");
            }

            return $v;
        };

        if ($target) {
            if ($target->start <= $from->start) {
                throw new InvalidArgumentException("{$target->name} starts before {$from->name} does; pupils move up into a later year.");
            }
            $existing = ['name' => $target->name, 'start' => $target->start->format('Y-m-d'), 'end' => $target->end->format('Y-m-d')];
            foreach (['start', 'end'] as $k) {
                if (isset($y[$k]) && $y[$k] !== $existing[$k]) {
                    throw new InvalidArgumentException("{$target->name} exists already and {$k}s on {$existing[$k]}. Change its dates in Settings, or leave them out here.");
                }
            }
            $existingTerms = $this->terms($target)->map(fn ($t) => ['name' => $t->name, 'start' => $t->start->format('Y-m-d'), 'end' => $t->end->format('Y-m-d')])->all();
            if (array_key_exists('terms', $file) && $file['terms'] !== $existingTerms) {
                throw new InvalidArgumentException("{$target->name} exists already with its own terms. Change them in Settings, or leave \"terms\" out here.");
            }
            $year = $existing;
            $terms = $existingTerms;
        } else {
            $year = ['name' => $yearName, 'start' => $date($y['start'] ?? null, '"year" "start"'), 'end' => $date($y['end'] ?? null, '"year" "end"')];
            if ($year['end'] <= $year['start']) {
                throw new InvalidArgumentException('The new year ends before it starts.');
            }
            if ($year['start'] <= $from->start->format('Y-m-d')) {
                throw new InvalidArgumentException("The new year starts before {$from->name} does; it must start later.");
            }
            $list = $file['terms'] ?? null;
            if (! is_array($list) || ! array_is_list($list) || count($list) < 1 || count($list) > 4) {
                throw new InvalidArgumentException('"terms" is a list of one to four terms, each with a "name", "start" and "end".');
            }
            $terms = [];
            $after = null;
            foreach ($list as $i => $t) {
                $n = $i + 1;
                if (! is_string($t['name'] ?? null) || trim($t['name']) === '' || mb_strlen(trim($t['name'])) > 100) {
                    throw new InvalidArgumentException("Term {$n} needs a name of at most 100 characters.");
                }
                $t = ['name' => trim($t['name']), 'start' => $date($t['start'] ?? null, "Term {$n} \"start\""), 'end' => $date($t['end'] ?? null, "Term {$n} \"end\"")];
                if ($t['end'] < $t['start'] || $t['start'] < $year['start'] || $t['end'] > $year['end']) {
                    throw new InvalidArgumentException("{$t['name']} must lie within the year ({$year['start']} to {$year['end']}) and end after it starts.");
                }
                if ($after !== null && $t['start'] <= $after) {
                    throw new InvalidArgumentException("{$t['name']} starts before the term before it ends.");
                }
                $after = $t['end'];
                $terms[] = $t;
            }
            if (count(array_unique(array_map('mb_strtolower', array_column($terms, 'name')))) !== count($terms)) {
                throw new InvalidArgumentException('Two terms have the same name.');
            }
        }

        // Where each class goes.
        $moves = $file['classes'] ?? null;
        if (! is_array($moves) || ($moves && array_is_list($moves))) {
            throw new InvalidArgumentException('"classes" names, for every class of '.$from->name.', where its pupils go: "Grade 1 A": "Grade 2 A", or "leaves".');
        }
        $classTo = [];
        foreach ($moves as $label => $to) {
            $source = $sourceLabels[mb_strtolower(trim((string) $label))] ?? null;
            if ($source === null) {
                throw new InvalidArgumentException("{$from->name} has no class \"{$label}\". Its classes are ".$classes->map(fn ($o) => $this->label($o))->implode(', ').'.');
            }
            $classTo[$source->id] = $this->destination($to, "\"classes\" \"{$label}\"", $source);
        }
        if ($missing = $classes->reject(fn ($o) => isset($classTo[$o->id]))->map(fn ($o) => $this->label($o))->values()->all()) {
            throw new InvalidArgumentException('Say in "classes" where the pupils of '.implode(', ', $missing).' go: a class of the new year, the same class to repeat, or "leaves".');
        }

        // The pupils of the year that ends, by class.
        $rows = Enrollment::whereIn('offering_id', $classes->pluck('id'))
            ->join('users', 'users.id', '=', 'enrollments.user_id')
            ->get(['enrollments.user_id', 'enrollments.offering_id', 'users.archived']);
        $pupilIds = User::role('student')->whereIn('id', $rows->pluck('user_id'))->pluck('id')->flip();
        $rows = $rows->filter(fn ($r) => isset($pupilIds[$r->user_id]));
        // Pupils who left already (perhaps by this same file) are not moved, but may still be named.
        $left = $rows->filter(fn ($r) => $r->archived)->pluck('user_id')->flip();
        $classOf = $rows->reject(fn ($r) => $r->archived)->groupBy('user_id')->map(fn ($g) => $g->pluck('offering_id')->unique()->values()->all());

        $pupilTo = [];
        $exceptions = $file['pupils'] ?? [];
        if (! is_array($exceptions) || ($exceptions && array_is_list($exceptions))) {
            throw new InvalidArgumentException('"pupils" names exceptions by pupil id: "1043": "repeats", "1077": "leaves" or "1101": "Grade 3 B".');
        }
        foreach ($exceptions as $id => $to) {
            $id = (string) $id;
            if (ctype_digit($id) && isset($left[(int) $id])) {
                continue;
            }
            if (! ctype_digit($id) || ! isset($classOf[(int) $id])) {
                throw new InvalidArgumentException("Pupil #{$id} is not a pupil in a class of {$from->name}.");
            }
            $pupilTo[(int) $id] = $to;
        }
        $twice = $classOf->filter(fn ($c, $id) => count($c) > 1 && ! isset($pupilTo[$id]))->keys()->all();
        if ($twice) {
            throw new InvalidArgumentException('In two classes of '.$from->name.', so say in "pupils" where each goes: #'.implode(', #', $twice).'.');
        }

        $targetClasses = $target ? $this->classes($target)->mapWithKeys(fn ($o) => [mb_strtolower($this->label($o)) => $o]) : collect();
        $already = $target
            ? Enrollment::whereIn('offering_id', $targetClasses->pluck('id'))->pluck('user_id')->flip()
            : collect();

        // Each pupil's way, and the classes of the new year it needs.
        $perClass = [];
        $decisions = [];
        $needed = [];
        foreach ($classes as $o) {
            $perClass[$this->label($o)] = ['total' => 0, 'to' => [], 'repeat' => 0, 'leave' => 0, 'already' => 0];
            $needed[mb_strtolower($this->label($o))] = ['label' => $this->label($o), 'grade_id' => $o->grade_id, 'name' => (string) $o->name];
        }
        foreach ($classTo as $to) {
            if ($to['kind'] === 'class') {
                $needed[mb_strtolower($to['label'])] ??= ['label' => $to['label'], 'grade_id' => $to['grade_id'], 'name' => $to['name']];
            }
        }
        foreach ($classOf as $id => $offeringIds) {
            $source = $classes->firstWhere('id', $offeringIds[0]);
            $label = $this->label($source);
            $perClass[$label]['total']++;
            $to = isset($pupilTo[$id]) ? $this->destination($pupilTo[$id], "\"pupils\" \"{$id}\"", $source) : $classTo[$source->id];
            if (isset($already[$id])) {
                $perClass[$label]['already']++;

                continue;
            }
            if ($to['kind'] === 'leaves') {
                $perClass[$label]['leave']++;
                $decisions[$id] = self::LEAVES;

                continue;
            }
            $needed[mb_strtolower($to['label'])] ??= ['label' => $to['label'], 'grade_id' => $to['grade_id'], 'name' => $to['name']];
            if (mb_strtolower($to['label']) === mb_strtolower($label)) {
                $perClass[$label]['repeat']++;
            } else {
                $perClass[$label]['to'][$to['label']] = ($perClass[$label]['to'][$to['label']] ?? 0) + 1;
            }
            $decisions[$id] = $to['label'];
        }
        ksort($decisions);
        foreach ($perClass as &$n) {
            ksort($n['to']);
        }
        unset($n);

        // Classes the new year lacks: copied from the class of the same name, or new and empty.
        $create = [];
        $dropped = [];
        $activeStaff = User::where('archived', false)->pluck('id')->flip();
        foreach ($needed as $key => $c) {
            if (isset($targetClasses[$key])) {
                continue;
            }
            $copy = $sourceLabels[$key] ?? null;
            $create[$c['label']] = $c + ['copy' => $copy?->id];
            if ($copy) {
                $gone = DB::table('teacher_offering')->where('offering_id', $copy->id)->pluck('user_id')
                    ->merge(DB::table('teacher_assignments')->where('offering_id', $copy->id)->pluck('user_id'))
                    ->unique()->reject(fn ($uid) => isset($activeStaff[$uid]));
                foreach ($gone as $uid) {
                    $u = User::find($uid);
                    $dropped[] = 'Class '.$c['label'].': '.trim("{$u?->first_name} {$u?->last_name}")." #{$uid} is archived and is not carried over";
                }
            }
        }
        $gradeNames = $this->grades()->pluck('name', 'id');
        uasort($create, fn ($a, $b) => strcmp($this->sortKey($gradeNames[$a['grade_id']] ?? '', $a['name']), $this->sortKey($gradeNames[$b['grade_id']] ?? '', $b['name'])));

        $nat = $target === null && NatConfig::for($this->school, $from) !== null;

        return [
            'from' => ['id' => $from->id, 'name' => $from->name],
            'target' => $target,
            'year' => $year,
            'terms' => $terms,
            'create' => $create,
            'dropped' => $dropped,
            'decisions' => $decisions,
            'perClass' => $perClass,
            'nat' => $nat,
            'digestable' => [$from->id, $target?->id, $year, $terms, $create, $decisions, $perClass, $nat],
        ];
    }

    /** "leaves", "repeats" (the pupil's own class) or a class of the new year, as a destination. */
    private function destination(mixed $to, string $where, Offering $source): array
    {
        if (! is_string($to) || trim($to) === '') {
            throw new InvalidArgumentException("{$where} must be a class, \"repeats\" or \"leaves\".");
        }
        $to = trim($to);
        if (mb_strtolower($to) === self::LEAVES) {
            return ['kind' => 'leaves'];
        }
        if (mb_strtolower($to) === self::REPEATS) {
            $to = $this->label($source);
        }
        // The longest grade name the label starts with, then the class within the grade.
        $grade = $this->grades()
            ->filter(fn ($g) => mb_strtolower($to) === mb_strtolower($g->name) || str_starts_with(mb_strtolower($to), mb_strtolower($g->name).' '))
            ->sortByDesc(fn ($g) => mb_strlen($g->name))->first();
        if ($grade === null) {
            throw new InvalidArgumentException("{$where}: no grade in \"{$to}\". The grades are ".$this->grades()->pluck('name')->implode(', ').'.');
        }
        $name = trim(mb_substr($to, mb_strlen($grade->name)));

        return ['kind' => 'class', 'label' => trim("{$grade->name} {$name}"), 'grade_id' => $grade->id, 'name' => $name];
    }

    // ---- Apply -----------------------------------------------------------------------

    public function apply(array $file, string $digest, ?string $actor = null, ?string $approval = null): OperationReceipt
    {
        $effect = $this->preview($file);
        if (! hash_equals($effect['digest'], $digest)) {
            throw new RuntimeException('The school is not what the preview showed (digest differs). Preview again.');
        }
        $plan = $this->plan($file);

        return DB::transaction(function () use ($plan, $effect, $actor, $approval) {
            $year = $plan['target'];
            if ($year === null) {
                $year = Schoolyear::create(['name' => $plan['year']['name'], 'start' => $plan['year']['start'], 'end' => $plan['year']['end'], 'school_id' => $this->school->id]);
                foreach ($plan['terms'] as $t) {
                    Term::create(['name' => $t['name'], 'start' => $t['start'], 'end' => $t['end'], 'schoolyear_id' => $year->id]);
                }
                if ($plan['nat']) {
                    NatConfig::for($this->school, Schoolyear::find($plan['from']['id']))?->copyTo($year);
                }
            }

            $termIds = Term::where('schoolyear_id', $year->id)->pluck('id');
            $activeStaff = User::where('archived', false)->pluck('id')->flip();
            foreach ($plan['create'] as $c) {
                $offering = Offering::create(['schoolyear_id' => $year->id, 'grade_id' => $c['grade_id'], 'name' => $c['name'] === '' ? null : $c['name'], 'activated' => true]);
                if ($c['copy'] !== null) {
                    $this->copyClass($c['copy'], $offering, $termIds, $activeStaff);
                }
            }

            $byLabel = $this->classes($year)->mapWithKeys(fn ($o) => [mb_strtolower($this->label($o)) => $o->id]);
            foreach ($plan['decisions'] as $id => $to) {
                if ($to === self::LEAVES) {
                    $pupil = User::findOrFail($id);
                    $pupil->archived = true;
                    $pupil->save();
                } else {
                    Enrollment::firstOrCreate(['user_id' => $id, 'offering_id' => $byLabel[mb_strtolower($to)]]);
                }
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

    /** A class's subjects (for every term of the new year) and its active teachers. */
    private function copyClass(int $fromId, Offering $to, Collection $termIds, Collection $activeStaff): void
    {
        $subjects = DB::table('subject_term_offering')->where('offering_id', $fromId)
            ->select('subject_id', DB::raw('MAX(counts_toward_total) as counts'))->groupBy('subject_id')->get();
        foreach ($subjects as $s) {
            foreach ($termIds as $termId) {
                DB::table('subject_term_offering')->insert(['subject_id' => $s->subject_id, 'term_id' => $termId, 'offering_id' => $to->id, 'counts_toward_total' => $s->counts]);
            }
        }
        foreach (DB::table('teacher_offering')->where('offering_id', $fromId)->get() as $t) {
            if (isset($activeStaff[$t->user_id])) {
                DB::table('teacher_offering')->insert(['user_id' => $t->user_id, 'offering_id' => $to->id, 'principal' => $t->principal]);
            }
        }
        foreach (DB::table('teacher_assignments')->where('offering_id', $fromId)->get() as $t) {
            if (isset($activeStaff[$t->user_id])) {
                DB::table('teacher_assignments')->insert(['user_id' => $t->user_id, 'offering_id' => $to->id, 'subject_id' => $t->subject_id,
                    'is_class_teacher' => $t->is_class_teacher, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    // ---- Helpers ---------------------------------------------------------------------

    /**
     * The year that ends and the next one, if it exists. The latest year, unless it
     * has not started yet or has no pupils while the year before has: then it is the
     * next one, made on the rollover screen, and the year before ends.
     *
     * @return array{0: Schoolyear, 1: ?Schoolyear}
     */
    private function years(): array
    {
        $years = Schoolyear::orderByDesc('start')->get();
        $latest = $years->first() ?? throw new RuntimeException('There is no school year yet.');
        $previous = $years->get(1);
        if ($previous && $this->hasPupils($previous) && ($latest->start->isFuture() || ! $this->hasPupils($latest))) {
            return [$previous, $latest];
        }

        return [$latest, null];
    }

    private function hasPupils(Schoolyear $year): bool
    {
        return Enrollment::whereIn('offering_id', Offering::where('schoolyear_id', $year->id)->pluck('id'))->exists();
    }

    /** The classes of a year, in school order. */
    private function classes(Schoolyear $year): Collection
    {
        return Offering::where('schoolyear_id', $year->id)->with('grade')->get()
            ->sortBy(fn ($o) => $this->sortKey($o->grade?->name ?? '', (string) $o->name))->values();
    }

    private function terms(Schoolyear $year): Collection
    {
        return Term::where('schoolyear_id', $year->id)->orderBy('start')->get();
    }

    private function label(Offering $o): string
    {
        return trim(($o->grade?->name ?? 'Unknown').' '.($o->name ?? ''));
    }

    private function sortKey(string $grade, string $name): string
    {
        return Grade::sortKey($grade).'|'.mb_strtolower($name);
    }

    /** The grades, in school order. */
    private function grades(): Collection
    {
        return $this->grades ??= Grade::all()->sortBy(fn ($g) => Grade::sortKey($g->name))->values();
    }
}

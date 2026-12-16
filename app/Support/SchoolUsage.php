<?php

namespace App\Support;

use App\Domain\Reporting\Services\ReportReadiness;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\Attendance;
use App\Models\HealthReport;
use App\Models\IncidentReport;
use App\Models\LessonPlan;
use App\Models\MedicalNote;
use App\Models\Offering;
use App\Models\ReportRemark;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\Term;
use App\Models\WoundCareVisit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How much a school uses KUBO, read from when its records were saved: marks,
 * registers, lesson plans, remarks and health records, week by week and per
 * class. Counts and class names only, never a pupil. KUBO keeps no record of
 * sign-ins, and a score does not say who saved it, so this is activity in the
 * records and not visits by people.
 */
class SchoolUsage
{
    /** The rows of the week table, in the order they are shown. */
    public const ROWS = [
        'marks' => 'marks entered',
        'absent' => 'absent marked',
        'changed' => 'marks changed',
        'assessments' => 'assessments made',
        'registers' => 'registers taken',
        'lesson_plans' => 'lesson plans',
        'remarks' => 'remarks written',
        'health' => 'health records',
    ];

    public function __construct(private ReportReadiness $readiness) {}

    /**
     * @return array{school: ?string, year: ?string, term: ?string, from: string, to: string,
     *               weeks: list<array<string, mixed>>, classes: list<array<string, mixed>>,
     *               quiet: list<string>, marks_outside: list<string>, last_entry: ?string}
     */
    public function measure(int $weeks = 4, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();
        $from = $now->copy()->startOfWeek(Carbon::MONDAY)->subWeeks($weeks - 1);
        $starts = collect(range(0, $weeks - 1))->map(fn ($i) => $from->copy()->addWeeks($i)->toDateString());
        $week = fn ($at) => $at === null || Carbon::parse($at)->lt($from) ? null : Carbon::parse($at)->startOfWeek(Carbon::MONDAY)->toDateString();

        $table = $starts->mapWithKeys(fn ($s) => [$s => array_fill_keys(array_keys(self::ROWS), 0)])->all();
        $add = function (?string $w, string $row, int $n = 1) use (&$table) {
            if ($w !== null && isset($table[$w])) {
                $table[$w][$row] += $n;
            }
        };

        $year = Schoolyear::orderBy('id', 'desc')->first();
        $classes = $year ? Offering::inSchoolyear($year->id)->with('grade')->get()
            ->sortBy(fn ($o) => $o->displayName(), SORT_NATURAL)->values() : collect();
        $term = $year ? $this->term($year, $now) : null;
        $perClass = $classes->mapWithKeys(fn ($o) => [$o->id => ['marks' => 0, 'registers' => 0, 'lesson_plans' => 0]])->all();
        $count = function (?int $offeringId, string $key) use (&$perClass) {
            if ($offeringId !== null && isset($perClass[$offeringId])) {
                $perClass[$offeringId][$key]++;
            }
        };

        // Scores: entered in the week they were made; changed when saved again later.
        $classOf = Assessment::pluck('offering_id', 'id');
        AssessmentScore::where(fn ($q) => $q->where('created_at', '>=', $from)->orWhere('updated_at', '>=', $from))
            ->select(['assessment_id', 'score', 'absent', 'created_at', 'updated_at'])
            ->cursor()->each(function ($s) use ($week, $add, $count, $classOf) {
                $made = $week($s->created_at);
                if ($made !== null) {
                    $add($made, $s->score !== null ? 'marks' : 'absent');
                    if ($s->score !== null) {
                        $count($classOf[$s->assessment_id] ?? null, 'marks');
                    }
                }
                if ($s->created_at && $s->updated_at && $s->updated_at->gt($s->created_at->copy()->addMinute())) {
                    $add($week($s->updated_at), 'changed');
                }
            });

        foreach (Assessment::where('created_at', '>=', $from)->pluck('created_at') as $at) {
            $add($week($at), 'assessments');
        }

        // A register is one class on one day, counted in the week of that day.
        Attendance::where('type', 'student')->where('date', '>=', $from->toDateString())
            ->select(['offering_id', 'date'])->get()
            ->unique(fn ($a) => $a->offering_id.'|'.Carbon::parse($a->date)->toDateString())
            ->each(function ($a) use ($week, $add, $count) {
                $add($week($a->date), 'registers');
                $count($a->offering_id, 'registers');
            });

        LessonPlan::where('created_at', '>=', $from)->select(['offering_id', 'created_at'])->get()
            ->each(function ($p) use ($week, $add, $count) {
                $add($week($p->created_at), 'lesson_plans');
                $count($p->offering_id, 'lesson_plans');
            });

        ReportRemark::where('updated_at', '>=', $from)
            ->where(fn ($q) => $q->whereNotNull('conduct')->orWhereNotNull('general_remarks'))
            ->pluck('updated_at')->each(fn ($at) => $add($week($at), 'remarks'));

        foreach ([HealthReport::class, IncidentReport::class, MedicalNote::class, WoundCareVisit::class] as $model) {
            $model::where('created_at', '>=', $from)->pluck('created_at')->each(fn ($at) => $add($week($at), 'health'));
        }

        $ids = $classes->pluck('id');
        $lastMark = AssessmentScore::join('assessments', 'assessments.id', '=', 'assessment_scores.assessment_id')
            ->whereIn('assessments.offering_id', $ids)
            ->groupBy('assessments.offering_id')
            ->selectRaw('assessments.offering_id as o, max(assessment_scores.created_at) as at')
            ->pluck('at', 'o');
        $lastRegister = Attendance::where('type', 'student')->whereIn('offering_id', $ids)
            ->groupBy('offering_id')->selectRaw('offering_id as o, max(date) as at')->pluck('at', 'o');
        $school = School::first();

        $rows = $classes->map(function (Offering $o) use ($perClass, $lastMark, $lastRegister, $term) {
            $marks = $o->grade?->marks_in_kubo !== false;

            return [
                'class' => $o->displayName(),
                'marks_in_kubo' => $marks,
                'pupils' => $o->enrollments()->whereHas('student', fn ($q) => $q->where('archived', false))->count(),
                'marks' => $perClass[$o->id]['marks'],
                'last_mark' => $this->day($lastMark[$o->id] ?? null),
                'registers' => $perClass[$o->id]['registers'],
                'last_register' => $this->day($lastRegister[$o->id] ?? null),
                'lesson_plans' => $perClass[$o->id]['lesson_plans'],
                'empty_marks' => $term && $marks ? $this->readiness->emptyCells($o, $term)->sum(fn ($a) => count($a['user_ids'])) : null,
            ];
        })->values();

        $last = collect([
            AssessmentScore::max('created_at'),
            Attendance::max('created_at'),
            LessonPlan::max('created_at'),
            ReportRemark::max('updated_at'),
        ])->filter()->map(fn ($at) => Carbon::parse($at))->sort()->last();

        return [
            'school' => $school?->name,
            'year' => $year?->name,
            'term' => $term?->name,
            'from' => $from->toDateString(),
            'to' => $now->toDateString(),
            'weeks' => collect($table)->map(fn ($counts, $start) => ['from' => $start] + $counts)->values()->all(),
            'classes' => $rows->all(),
            // A grade graded outside KUBO is named apart, not as a class gone quiet.
            'quiet' => $rows->filter(fn ($r) => $r['marks_in_kubo'] && $r['marks'] + $r['registers'] + $r['lesson_plans'] === 0)->pluck('class')->values()->all(),
            'marks_outside' => $rows->reject(fn ($r) => $r['marks_in_kubo'])->pluck('class')->values()->all(),
            'last_entry' => $last?->toDateString(),
        ];
    }

    /** The term staff are working in, as the report screen picks it. */
    private function term(Schoolyear $year, Carbon $now): ?Term
    {
        $terms = $year->terms()->orderBy('start')->get();

        return $terms->first(fn ($t) => $t->start <= $now && $t->end >= $now)
            ?? $terms->reverse()->first(fn ($t) => $t->start <= $now)
            ?? $terms->first();
    }

    private function day(mixed $at): ?string
    {
        return $at ? Carbon::parse($at)->toDateString() : null;
    }
}

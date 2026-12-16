<?php

namespace App\Domain\Reporting\Services;

use App\Domain\Reporting\Repositories\ClassTermReportRepository;
use App\Domain\Reporting\Repositories\NewTermReportRepository;
use App\Http\Controllers\NewInterfaceControllers\AttendanceController;
use App\Models\Enrollment;
use App\Models\Offering;
use App\Models\School;
use App\Models\SchoolConfig;
use App\Models\Term;
use Barryvdh\DomPDF\Facade\Pdf as PDF;

/**
 * The printed reports: term cards (A5, in the school's own layout), term sheets
 * (A4, a class's term marks on one page, to copy into pre-printed report books)
 * and report books (A4 landscape, the year per pupil). One place builds them, so the
 * download on screen and kubo:reports give the same file.
 *
 * Each builder returns [the PDF, its file name, how many pupils it holds].
 */
class ReportFiles
{
    private function resolveSchool(): School
    {
        return School::first();
    }

    /**
     * The one-page term-card template for this school. Per-school report format:
     * schools keep their own layout (e.g. Albreda's WAEC card, The Swallow's
     * auto-filled card). Default preserved.
     */
    private function termCardView(): string
    {
        return match ($this->resolveSchool()?->config(\App\Models\SchoolConfig::TERM_CARD_LAYOUT)) {
            'albreda' => 'print.termReport-albreda',
            'swallow' => 'print.termReport-swallow',
            default => 'print.termReport',
        };
    }

    /** Whether this school's card prints the typed conduct and general remark. */
    public function cardsCarryRemarks(): bool
    {
        return in_array($this->termCardView(), self::CARDS_WITH_POSITION, true);
    }

    /** Cards that print the pupil's position and the class size. */
    private const CARDS_WITH_POSITION = ['print.termReport-swallow', 'print.termReport-albreda'];

    /**
     * The extras some cards render (CARDS_WITH_POSITION): position, class size,
     * and the typed conduct/general remark per pupil (keyed by student id),
     * computed once for the class so a single card and a class bundle share the
     * work. Kept out of NewTermReportRepository so that stays a pure marks-only
     * computation.
     *
     * @return array{positions:\Illuminate\Support\Collection,classSize:int,remarks:\Illuminate\Support\Collection}
     */
    public function cardExtras(?Offering $offering, Term $term, School $school): array
    {
        if (! $offering) {
            return ['positions' => collect(), 'classSize' => 0, 'remarks' => collect()];
        }

        $ranked = (new PositionService())->rankedReports($offering, $term, $school)->keyBy('student_id');

        $enrollmentByUser = Enrollment::where('offering_id', $offering->id)->pluck('id', 'user_id');
        $saved = \App\Models\ReportRemark::where('term_id', $term->id)
            ->whereIn('enrollment_id', $enrollmentByUser->values())
            ->get()->keyBy('enrollment_id');
        $remarks = $enrollmentByUser->mapWithKeys(fn ($enrollmentId, $userId) => [$userId => [
            'conduct' => $saved[$enrollmentId]->conduct ?? null,
            'general' => $saved[$enrollmentId]->general_remarks ?? null,
        ]]);

        return ['positions' => $ranked, 'classSize' => $ranked->count(), 'remarks' => $remarks];
    }

    /** One pupil's term card. */
    public function pupilTermCard(Enrollment $enrollment, Term $term): array
    {
        $school = $this->resolveSchool();
        $termReport = new NewTermReportRepository($enrollment, $term, $school);
        $reports = (new ReportGeneratorService())->generateStudentReportPdf($termReport);

        $view = $this->termCardView();
        $extra = in_array($view, self::CARDS_WITH_POSITION, true)
            ? $this->cardExtras($enrollment->offering, $term, $school)
            : [];

        $pdf = PDF::loadView($view, ['reports' => $reports] + $extra)->setPaper('a5');

        return [$pdf, $reports[0]['student']->first_name . ' ' . $reports[0]['student']->last_name . '-results.pdf', 1];
    }

    /**
     * Every card of one class for a term. By class, not by grade: a grade with
     * several classes (1A to 1F) has one bundle per class. Pupils who did not
     * sit are left out.
     */
    public function classTermCards(Offering $offering, Term $term): array
    {
        $school = $this->resolveSchool();
        $classTermReport = new ClassTermReportRepository($offering->enrollments, $term, $school);

        $reports = (new ReportGeneratorService())->generateClassReportPdf($classTermReport)
            ->filter(fn ($r) => $r['sat'] ?? true)->values();   // skip did-not-sit pupils

        $view = $this->termCardView();
        $extra = in_array($view, self::CARDS_WITH_POSITION, true)
            ? $this->cardExtras($offering, $term, $school)
            : [];

        $pdf = PDF::loadView($view, ['reports' => $reports] + $extra)->setPaper('a5');

        return [$pdf, $offering->displayName() . '-results.pdf', $reports->count()];
    }

    /**
     * A class's term on one sheet: each pupil's term mark per subject, total,
     * average and position, ranked, in the layout of the result sheet. The same
     * marks as the By term view and the cards; schools with pre-printed report
     * books copy from it. Pupils without marks are not ranked, as on the cards.
     */
    public function classTermSheet(Offering $offering, Term $term): array
    {
        $offering->load('grade', 'schoolyear', 'principal');
        $school = $this->resolveSchool();
        $analysis = app(ResultAnalysis::class);
        $display = $analysis->subjects($offering, $term);
        $counting = $display->filter(fn ($s) => $s->countsTowardTotalResolved())->values();

        $rows = (new PositionService())->rankedReports($offering, $term, $school)->map(function ($r) use ($counting) {
            $results = $r['report']['results']['subjectResults'] ?? [];
            $marks = [];
            foreach ($counting as $s) {
                $sr = $results[$s->name] ?? null;
                $marks[$s->id] = ($sr['hasScores'] ?? false) ? $sr['subjectTotal'] : null;
            }

            return [
                'student' => $r['student'], 'marks' => $marks, 'total' => (float) $r['total'],
                'average' => (int) round((float) $r['average']), 'position' => $r['position'],
                'positionLabel' => $this->ordinal((int) $r['position']),
            ];
        })->values()->all();

        // Public schools mark out of 100 with a fail below 40; The Swallow reads its sheets without one.
        $passMark = $school?->config(SchoolConfig::SCOREBOOK_PERIOD_MODE, 'months') === 'tests' ? null : 40;

        $pdf = PDF::loadView('print.term-result-sheet', [
            'offering' => $offering, 'school' => $school, 'term' => $term,
            'periodTitle' => 'Term mark',
            'teacher' => $offering->principal->first(),
            'subjects' => $counting,
            'displaySubjects' => $display,
            'rows' => $rows,
            'passMark' => $passMark,
            'failBelow' => [],
        ])->setPaper('a4', self::sheetOrientation($display->count()));

        return [$pdf, 'Term sheet '.$offering->displayName().' '.$term->name.'.pdf', count($rows)];
    }

    /**
     * A result sheet with many subjects does not fit a portrait page: Total, Ave
     * and Pos fell off its right edge. Past eight subjects it turns to landscape.
     */
    public static function sheetOrientation(int $subjects): string
    {
        return $subjects > 8 ? 'landscape' : 'portrait';
    }

    private function ordinal(int $n): string
    {
        if (in_array($n % 100, [11, 12, 13], true)) {
            return $n.'th';
        }

        return $n.(['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');
    }

    /** One pupil's report book. */
    public function pupilReportBook($enrollmentId, bool $empty): array
    {
        [$enrollment, $data] = $this->reportBookPayload($enrollmentId, $empty);
        $pdf = PDF::loadView('print.reportBook', $data)->setPaper('a4', 'landscape');
        $name = trim($enrollment->student->first_name.' '.$enrollment->student->last_name);

        return [$pdf, $name.($data['empty'] ? ' - blank report book' : ' - report book').'.pdf', 1];
    }

    /**
     * Report books for a whole class in one PDF (one pupil per page). Reuses the
     * single computation per term (positions + per-subject totals) across pupils.
     */
    public function classReportBooks(Offering $offering, bool $empty): array
    {
        $offering->load('grade', 'schoolyear', 'principal');
        $school = $this->resolveSchool();
        $ctx = $this->reportBookContext($offering, $school, $empty);

        $students = $offering->enrollments()
            ->join('users', 'enrollments.user_id', '=', 'users.id')
            ->where('users.archived', false)
            ->orderBy('users.last_name')->orderBy('users.first_name')
            ->select('enrollments.*')->with('student')->get()
            ->map(fn ($e) => $e->student)->filter()->values();

        $books = $students->map(fn ($student) => $this->assembleBook($student, $offering, $ctx, $empty));

        $pdf = PDF::loadView('print.reportBookBatch', [
            'books' => $books, 'gradeKey' => $ctx['gradeKey'], 'school' => $school, 'logo' => $ctx['logo'], 'empty' => $empty,
        ])->setPaper('a4', 'landscape');

        return [$pdf, $offering->displayName().($empty ? ' - blank report books' : ' - report books').'.pdf', $books->count()];
    }

    /** Shared data assembly for the report book, used by both the PDF and the on-screen view. */
    public function reportBookPayload($enrollmentId, bool $empty): array
    {
        $enrollment = Enrollment::with(['offering.grade', 'offering.schoolyear', 'offering.principal', 'student'])
            ->findOrFail($enrollmentId);
        $offering = $enrollment->offering;
        $school = $this->resolveSchool();

        $ctx = $this->reportBookContext($offering, $school, $empty);
        $book = $this->assembleBook($enrollment->student, $offering, $ctx, $empty);

        return [$enrollment, $book + [
            'gradeKey' => $ctx['gradeKey'], 'school' => $school, 'logo' => $ctx['logo'], 'empty' => $empty,
        ]];
    }

    /**
     * Shared per-class context for the report book: the year's terms, the union of
     * subjects, the logo, and (unless empty) each term's ranked reports keyed by
     * pupil, so positions and subject cells are computed once per term.
     */
    private function reportBookContext(Offering $offering, School $school, bool $empty): array
    {
        $terms = $offering->schoolyear?->terms()->orderBy('start')->get() ?? collect();

        $subjects = collect();
        foreach ($terms as $term) {
            $subjects = $subjects->merge($offering->subjects($term->id)->get());
        }
        $subjects = $subjects->unique('id')->values();

        $perTerm = [];
        if (! $empty) {
            $positions = new PositionService();
            foreach ($terms as $term) {
                $perTerm[$term->id] = $positions->rankedReports($offering, $term, $school)->keyBy('student_id');
            }
        }

        return [
            'terms'      => $terms,
            'subjects'   => $subjects,
            'perTerm'    => $perTerm,
            'attendance' => $empty ? collect() : AttendanceController::yearTotals($offering->id),
            'gradeKey'   => \App\Models\GradingScale::keyFor($school, (int) preg_replace('/\D/', '', $offering->grade->name ?? '')),
            'logo'       => ($school?->logo_path && file_exists(public_path($school->logo_path))) ? public_path($school->logo_path) : null,
        ];
    }

    /** Month rows shown under each term, matching the schools' paper booklet. */
    private const TERM_MONTHS = [
        ['Oct', 'Nov'],
        ['Jan', 'Feb'],
        ['Apr', 'May', 'June'],
    ];

    /**
     * Build one pupil's report-book rows: each term contributes its month rows
     * (blank, filled by hand) and an Exam row carrying KUBO's term result.
     */
    private function assembleBook($student, Offering $offering, array $ctx, bool $empty): array
    {
        $rows = [];
        foreach ($ctx['terms']->values() as $i => $term) {
            foreach (self::TERM_MONTHS[$i] ?? ['Month'] as $month) {
                $rows[] = ['label' => $month, 'exam' => false, 'cells' => [], 'total' => null, 'position' => null];
            }

            $cells = [];
            $total = $position = null;
            if (! $empty && ($entry = $ctx['perTerm'][$term->id][$student->id] ?? null)) {
                $results = $entry['report']['results'];
                foreach ($ctx['subjects'] as $s) {
                    $sr = $results['subjectResults'][$s->name] ?? null;
                    $cells[$s->id] = ($sr && $sr['subjectTotal'] !== null) ? round($sr['subjectTotal']) : null;
                }
                $total = $results['total'];
                $position = $entry['position'];
            }
            $rows[] = ['label' => 'Exam', 'exam' => true, 'cells' => $cells, 'total' => $total, 'position' => $position];
        }

        $att = $ctx['attendance'][$student->id] ?? null;

        return [
            'student'     => $student,
            'offering'    => $offering,
            'schoolyear'  => $offering->schoolyear,
            'subjects'    => $ctx['subjects'],
            'rows'        => $rows,
            'teacher'     => $offering->principal->first(),
            'timePresent' => $att ? (int) $att->present : null,
            'timeAbsent'  => $att ? (int) $att->absent : null,
        ];
    }
}
